<?php

namespace App\Services\StaffNotifications;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order\Order;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

final class NewOrderEvent implements BatchAuthorizesStaffNotifications, LinksStaffNotificationTarget
{
    public const CODE = 'order.created';

    private ?Order $recipientOrder = null;

    public function code(): string
    {
        return self::CODE;
    }

    public function definition(): array
    {
        return [
            'title' => 'Новый заказ',
            'description' => 'Служебное уведомление о новом покупательском заказе.',
            'category' => 'Заказы',
            'channels' => [],
            'inbox' => true,
            'action' => 'Открыть заказ',
        ];
    }

    public function payload(array $input): array
    {
        $id = $input['order_id'] ?? null;
        if (! is_int($id) || $id <= 0) {
            throw new InvalidArgumentException('Некорректный идентификатор заказа.');
        }

        return ['order_id' => $id];
    }

    public function recipients(array $payload): iterable
    {
        $this->recipientOrder = $this->order($payload);
        if (! $this->recipientOrder) {
            return;
        }

        try {
            // Отсекаем покупателей по существующему условию доступа к панели.
            // Конкретные полномочия проверяет политика, а не название роли.
            yield from User::query()->whereHas('roles', fn ($query) =>
                $query->whereIn('name', User::STAFF_ROLES)->where('guard_name', 'web'))
                ->with(['permissions', 'roles.permissions'])->lazyById(200);
        } finally {
            $this->recipientOrder = null;
        }
    }

    public function allows(User $user, array $payload): bool
    {
        $order = $this->recipientOrder;
        if (! $order || $order->getKey() !== ($payload['order_id'] ?? null)) {
            $order = $this->order($payload);
        }

        return $order !== null && $this->allowsOrder($user, $order);
    }

    public function allowedEventIds(User $user, Collection $events): array
    {
        $ids = $events->map(fn ($event) => $event->payload['order_id'] ?? null)
            ->filter(fn ($id) => is_int($id) && $id > 0)->unique()->values();
        $orders = Order::query()->whereKey($ids->all())->get()->keyBy('id');

        return $events->filter(function ($event) use ($orders, $user): bool {
            $order = $orders->get($event->payload['order_id'] ?? null);

            return $order !== null && $this->allowsOrder($user, $order);
        })->keys()->all();
    }

    public function message(array $payload): array
    {
        $order = $this->order($payload);

        return [
            'title' => $order ? 'Новый заказ №'.$order->number : 'Новый заказ',
            'body' => 'Поступил новый покупательский заказ.',
        ];
    }

    public function target(array $payload): ?StaffNotificationTarget
    {
        $id = $payload['order_id'] ?? null;

        return is_int($id) && $id > 0
            ? new StaffNotificationTarget(OrderResource::class, $id, 'view', ['staff_notification' => 1])
            : null;
    }

    private function order(array $payload): ?Order
    {
        $id = $payload['order_id'] ?? null;

        return is_int($id) && $id > 0 ? Order::query()->find($id) : null;
    }

    private function allowsOrder(User $user, Order $order): bool
    {
        $gate = Gate::forUser($user);

        return $gate->allows('view', $order) && $gate->allows('update', $order);
    }
}
