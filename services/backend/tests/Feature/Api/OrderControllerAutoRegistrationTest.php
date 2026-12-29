<?php

namespace Tests\Feature\Api;

use App\Models\Payment\PaymentMethod;
use App\Models\Product\Product;
use App\Models\Settings\PublicAuthSettings;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Tests\Concerns\WarehouseInventoryFixtures;
use Tests\TestCase;

class OrderControllerAutoRegistrationTest extends TestCase
{
    use WarehouseInventoryFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureWarehouseInventoryFixtures();

        PaymentMethod::query()->firstOrCreate(
            ['code' => 'card'],
            ['name' => 'Оплата картой', 'is_active' => true, 'is_enabled' => true, 'gateway' => 'manual'],
        );
    }

    public function test_guest_order_creates_no_account_even_when_registration_is_enabled(): void
    {
        PublicAuthSettings::current()->update(['registration_enabled' => true, 'login_enabled' => true]);

        $response = $this->checkout('guest@example.com')->assertCreated();
        $id = $response->json('order.id');
        $token = $response->json('guest_order_token');

        $this->assertIsString($token);
        $this->assertFalse(Auth::check());
        $this->assertDatabaseMissing('users', ['email' => 'guest@example.com']);
        $this->assertDatabaseHas('orders', [
            'id' => $id,
            'user_id' => null,
            'guest_checkout' => true,
            'contact_email' => 'guest@example.com',
        ]);
        $this->getJson("/api/v1/order-access/$id", ['X-Order-Token' => $token])->assertOk();
    }

    public function test_guest_order_does_not_bind_to_an_existing_account_by_email(): void
    {
        $user = User::factory()->create(['phone' => '+79991234567']);

        $response = $this->checkout($user->email)->assertCreated();

        $this->assertFalse(Auth::check());
        $this->assertSame(1, User::count());
        $this->assertDatabaseHas('orders', [
            'id' => $response->json('order.id'),
            'user_id' => null,
            'guest_checkout' => true,
            'contact_email' => $user->email,
        ]);
    }

    public function test_signed_in_customer_order_stays_linked_to_their_account(): void
    {
        $user = User::factory()->create();
        $response = $this->checkout($user->email, $user)->assertCreated();

        $this->assertSame(1, User::count());
        $this->assertDatabaseHas('orders', [
            'id' => $response->json('order.id'),
            'user_id' => $user->id,
            'guest_checkout' => false,
        ]);
    }

    public function test_unregistered_and_signed_in_checkout_reject_invalid_contact_names(): void
    {
        $this->checkout('invalid@example.test', null, 'Иван/12😀')->assertUnprocessable()->assertJsonValidationErrors('contact_name');
        $user = User::factory()->create();
        $this->checkout($user->email, $user, "Иван\tПетров")->assertUnprocessable()->assertJsonValidationErrors('contact_name');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseMissing('users', ['email' => 'invalid@example.test']);
    }

    public function test_checkout_accepts_unicode_punctuation_and_single_name(): void
    {
        $response = $this->checkout('valid@example.test', null, 'Дюпон-Смирнова Anne-Marie O’Connor')->assertCreated();
        $this->assertDatabaseHas('orders', ['id' => $response->json('order.id'), 'contact_name' => 'Дюпон-Смирнова Anne-Marie O’Connor']);
        $response = $this->checkout('single@example.test', null, 'Мария')->assertCreated();
        $this->assertDatabaseHas('orders', ['id' => $response->json('order.id'), 'contact_name' => 'Мария']);
    }

    private function checkout(string $email, ?User $user = null, string $name = 'Иванов Иван'): \Illuminate\Testing\TestResponse
    {
        $product = Product::factory()->create(['state' => 'active', 'price' => 1000, 'stock' => 10, 'backorder' => false]);
        if ($user !== null) {
            $this->actingAs($user);
        }
        $this->postJson('/api/v1/cart', ['product_id' => $product->id, 'quantity' => 1])->assertCreated();
        if ($user !== null) {
            $this->actingAs($user);
        }

        return $this->postJson('/api/v1/orders', [
            'contact_name' => $name,
            'contact_phone' => '+79991234567',
            'contact_email' => $email,
            'payment_method' => 'card',
            'delivery_type' => 'pickup',
            'pickup_directory_external_id' => 'region48',
            'warehouse_id' => $this->inventoryWarehouse->id,
        ]);
    }
}
