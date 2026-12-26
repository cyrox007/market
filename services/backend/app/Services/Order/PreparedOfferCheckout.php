<?php

namespace App\Services\Order;

use App\Models\Pricing\PrivatePriceLink;
use App\Models\Product\Product;
use App\Models\Shipping\ShippingLocation;
use App\Services\Inventory\WarehouseStockResolver;
use App\Services\Pricing\PrivateOfferAccess;
use App\Services\Product\CartFulfillment;
use App\Services\Product\ProductColors;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A manager's immutable-for-the-buyer selection, not another cart or price engine. */
class PreparedOfferCheckout
{
    public const MAX_ROWS = 30; // Existing direct order physical row limit.
    private const MAX_TOTAL_CENTS = 9999999999; // orders/order_items DECIMAL(10,2)

    public function withoutCartReservations(callable $callback): mixed
    {
        $attributes = request()->attributes;
        $key = 'cart_reservation_owner';
        $had = $attributes->has($key); $previous = $attributes->get($key);
        $attributes->set($key, null); // Do not consume/release the ordinary basket's reservations.
        try { return $callback(); }
        finally { if ($had) $attributes->set($key, $previous); else $attributes->remove($key); }
    }

    /** Normalize manager input before mutating the parent or any child rows. */
    public function managerRows(array $rows): array
    {
        $data = Validator::make(['offer_items' => array_values($rows)], [
            'offer_items' => 'required|array|min:1|max:'.self::MAX_ROWS,
            'offer_items.*.product_id' => 'required|integer|distinct|exists:products,id',
            'offer_items.*.quantity' => 'required|integer|min:1|max:1000',
            'offer_items.*.price' => 'required|numeric|decimal:0,2|min:0.01|max:99999999.99',
        ])->validate()['offer_items'];
        $result = [];
        foreach ($data as $position => $row) {
            $product = $this->sku((int)$row['product_id'], false);
            $this->selection($product, (int)$row['quantity']);
            $result[] = ['product_id'=>(int)$row['product_id'], 'quantity'=>(int)$row['quantity'], 'price'=>number_format((float)$row['price'], 2, '.', ''), 'position'=>$position];
        }
        $this->assertBounds($result, false);
        return $result;
    }

    public function syncManagerRows(PrivatePriceLink $offer, array $rows): void
    {
        // Caller holds the parent lock in the same transaction. Keep stable line IDs
        // for unchanged SKUs; never temporarily expose a partially written composition.
        $offer->items()->whereNotIn('product_id', array_column($rows, 'product_id'))->delete();
        $offer->items()->whereNull('product_id')->delete();
        foreach ($rows as $row) $offer->items()->updateOrCreate(['product_id'=>$row['product_id']], $row);
    }

    private function sku(int $id, bool $lock): Product
    {
        $product = Product::query()->with('parentProduct')->find($id);
        if ($lock && $product) {
            $parentId = $product->parent_product_id;
            $parent = $parentId ? Product::query()->lockForUpdate()->find($parentId) : null;
            $product = Product::query()->lockForUpdate()->find($id);
            if ($product && (int)$product->parent_product_id !== (int)$parentId) throw ValidationException::withMessages(['offer_items'=>'Состав товара изменился. Обновите предложение.']);
            if ($product) $product->setRelation('parentProduct', $parent);
        }
        if (!$product || $product->getRawOriginal('state') !== Product::ACTIVE || $product->isVariable()
            || ($product->parent_product_id && $product->parentProduct?->getRawOriginal('state') !== Product::ACTIVE)) {
            throw ValidationException::withMessages(['offer_items' => 'Выберите действующий конкретный товар или вариант.']);
        }
        return $product;
    }

    private function selection(Product $product, int $quantity, bool $lockWhenTransaction = true): ?array
    {
        $composition = app(CartFulfillment::class)->composition($product, $quantity, $lockWhenTransaction);
        if ($composition === null && $product->isSoldOnlyInBundle()) {
            throw ValidationException::withMessages(['offer_items' => 'Один из товаров продаётся только в комплекте.']);
        }
        return $composition;
    }

    private function assertBounds(array $rows, bool $lock): void
    {
        $cents = 0; $physical = 0;
        foreach ($rows as $row) {
            $quantity = (int)$row['quantity'];
            $unit = (int)round((float)$row['price']*100);
            if ($quantity < 1 || $quantity > 1000 || $unit < 1 || $unit > self::MAX_TOTAL_CENTS) {
                throw ValidationException::withMessages(['offer_items'=>'Некорректная цена или количество позиции.']);
            }
            $cents += $unit*$quantity;
            $physical += count($this->selection($this->sku((int)$row['product_id'], $lock), $quantity)['items'] ?? [1]);
        }
        if ($rows === [] || count($rows)>self::MAX_ROWS || $physical>self::MAX_ROWS || $cents>self::MAX_TOTAL_CENTS) {
            throw ValidationException::withMessages(['offer_items'=>'Предложение превышает допустимую сумму или число товарных строк.']);
        }
    }

    /** The only purchaser input is the pre-authorized offer ID. Manager rows and SKU selection are read from DB. */
    public function quote(int $id, ?ShippingLocation $region, bool $lock = false): array
    {
        // Standalone prepare/quote/pickup take a short consistent manager snapshot.
        // Order checkout already owns its precheck transaction and revalidates with
        // an explicit locking/current read immediately before creating the order.
        if (DB::transactionLevel()===0) return DB::transaction(fn()=>$this->quote($id,$region,true));
        $access=app(PrivateOfferAccess::class);
        $offer=$access->prepared($id, $lock);
        $rows=$offer->items()->when($lock, fn($q)=>$q->lockForUpdate())->limit(self::MAX_ROWS+1)->get();
        if ($rows->isEmpty() || $rows->count()>self::MAX_ROWS || $rows->contains(fn($row)=>!$row->product_id)) {
            throw ValidationException::withMessages(['offer_items'=>'Предложение больше недоступно.']);
        }
        $physical=collect(); $priced=[]; $public=[]; $runningCents=0;
        foreach ($rows->sortBy('product_id') as $row) {
            $quantity=(int)$row->quantity;
            $sku=$this->sku((int)$row->product_id, $lock);
            $composition=$this->selection($sku, $quantity, $lock);
            $items=app(DirectCheckout::class)->items($composition['items'] ?? [['product_id'=>$sku->id, 'quantity'=>$quantity]]);
            if ($lock) foreach ($items as $item) $item->buyable=$this->sku((int)$item->product_id,true);
            $unit=(int)round((float)$row->price*100);
            if ($quantity<1 || $quantity>1000 || $unit<1 || $unit>self::MAX_TOTAL_CENTS) throw ValidationException::withMessages(['offer_items'=>'Предложение недоступно.']);
            $runningCents += $unit*$quantity;
            if ($physical->count()+$items->count()>self::MAX_ROWS || $runningCents>self::MAX_TOTAL_CENTS) throw ValidationException::withMessages(['offer_items'=>'Предложение превышает допустимые пределы.']);
            $grant=new PrivatePriceLink();
            $grant->forceFill(['id'=>$offer->id,'product_id'=>$sku->id,'price'=>$row->price]);
            $linePrices=$access->withPreparedLine($grant, fn()=>app(CartFulfillment::class)->pricedItems($items,$region,$composition));
            $total=app(CheckoutPriceIdentity::class)->subtotal($linePrices);
            if ((int)round($total*100)!==$unit*$quantity) throw new \LogicException('Prepared offer price mismatch');
            foreach($linePrices as &$line){
                $line['pricing_snapshot']['prepared_offer_line_id']=(int)$row->id;
                if ($composition!==null) $line['pricing_snapshot']['bundle']=[
                    'bundle_id'=>$composition['bundle_id'],'primary_sku_id'=>$composition['primary_sku_id'],
                    'bundle_quantity'=>$composition['bundle_quantity'],'cart_item_id'=>(int)$row->id,
                ];
            }
            unset($line);
            if($composition!==null) foreach($items as $item) $item->configuration=[
                'bundle_composition'=>$composition,'bundle_cart_item_id'=>(int)$row->id,
            ];
            $physical=$physical->concat($items);
            array_push($priced,...$linePrices);
            $public[]=['id'=>(int)$row->id,'product_id'=>(int)$sku->id,'sku'=>$sku->sku,'name'=>$sku->name,
                'quantity'=>$quantity,'unit_price'=>$unit/100,'total'=>$total,
                'image'=>$sku->thumbnail_url??$sku->main_image_url??null, 'colors'=>app(ProductColors::class)->rows($sku),
                'variation_attributes'=>$sku->getVariationAttributesForApi(), 'bundle_components'=>$composition['components']??[]];
        }
        $identity=app(CheckoutPriceIdentity::class); $subtotal=$identity->subtotal($priced);
        if ($physical->count()>self::MAX_ROWS || (int)round($subtotal*100)>self::MAX_TOTAL_CENTS) {
            throw ValidationException::withMessages(['offer_items'=>'Предложение превышает допустимые пределы.']);
        }
        // Coarse availability by physical SKU including quantities shared by multiple kits.
        // The real destination and locked warehouse stock are still checked by existing checkout.
        foreach ($physical->groupBy('product_id') as $group) {
            $product=$group->first()->buyable;
            $stock=app(WarehouseStockResolver::class);
            if (($stock->resolveForProduct($product,null)??0)<$group->sum('quantity') && !$stock->availableToOrder($product,null)) {
                throw ValidationException::withMessages(['offer_items'=>'Одна из позиций предложения больше недоступна в указанном количестве.']);
            }
        }
        abort_unless($offer->activeNow(),404);
        $positions=$rows->pluck('position','id');
        usort($public,fn($a,$b)=>$positions[$a['id']]<=>$positions[$b['id']]);
        return ['physical'=>$physical, 'priced'=>$priced, 'public'=>[
            'mode'=>'prepared_offer_checkout','offer_id'=>$id,'items'=>$physical->map(fn($item)=>['product_id'=>(int)$item->product_id,'quantity'=>(int)$item->quantity])->values()->all(),
            'offer_items'=>$public,'subtotal'=>$subtotal,'pricing_signature'=>$identity->signature($priced),
        ]];
    }
}
