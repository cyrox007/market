<?php

namespace Tests\Feature\Api;

use App\Models\CustomerNotificationEvent;
use App\Models\Order\Order;
use App\Models\User;
use App\Services\CustomerNotifications\OrderFacts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CustomerNotificationTest extends TestCase
{
    public function test_private_history_cursor_and_read_state(): void
    {
        Http::preventStrayRequests();
        $this->getJson('/api/v1/notifications')->assertUnauthorized();
        $user = User::factory()->create();
        $other = User::factory()->create();
        $order = Order::factory()->create(['user_id' => $user->id, 'contact_email' => 'user@example.test']);
        $otherOrder = Order::factory()->create(['user_id' => $other->id, 'contact_email' => 'other@example.test']);
        [$first, $second, $hidden] = DB::transaction(function () use ($order, $otherOrder): array {
            $facts = app(OrderFacts::class);
            $first = $facts->created($order);
            $order->status = 'accepted';
            $second = $facts->transition($order, 1, 'manager_processing');
            return [$first, $second, $facts->created($otherOrder)];
        });
        $this->withToken($user->createToken('test')->plainTextToken);
        $response = $this->getJson('/api/v1/notifications?limit=1')->assertOk()->assertJsonPath('data.0.id', (string) $second->id)->assertJsonPath('meta.has_more', true);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $cursor = $response->json('meta.next_cursor');
        $this->getJson('/api/v1/notifications?limit=1&cursor='.urlencode($cursor))->assertOk()->assertJsonPath('data.0.id', (string) $first->id)->assertJsonPath('meta.has_more', false);
        $this->getJson('/api/v1/notifications?unread_only=1&cursor='.urlencode($cursor))->assertUnprocessable();
        $this->getJson('/api/v1/notifications?limit=51')->assertUnprocessable();
        $this->getJson('/api/v1/notifications?cursor=x')->assertUnprocessable();
        $this->getJson('/api/v1/notifications/summary')->assertOk()->assertExactJson(['unread_count' => 2]);
        $this->putJson('/api/v1/notifications/'.$hidden->id.'/read', ['read' => true])->assertNotFound();
        $this->putJson('/api/v1/notifications/'.$second->id.'/read', ['read' => '1'])->assertUnprocessable();
        $marked = $this->putJson('/api/v1/notifications/'.$second->id.'/read', ['read' => true])->assertOk()->assertJsonPath('unread_count', 1)->json('read_at');
        $this->travel(2)->seconds();
        $this->putJson('/api/v1/notifications/'.$second->id.'/read', ['read' => true])->assertOk()->assertJsonPath('read_at', $marked);
        $this->getJson('/api/v1/notifications?unread_only=1')->assertJsonCount(1, 'data');
        $this->putJson('/api/v1/notifications/'.$second->id.'/read', ['read' => false])->assertOk()->assertJsonPath('read_at', null)->assertJsonPath('unread_count', 2);
        $this->withToken($other->createToken('test')->plainTextToken);
        $this->getJson('/api/v1/notifications?cursor='.urlencode($cursor))->assertUnprocessable();
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', (string) $hidden->id);
    }
}
