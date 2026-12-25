<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomerNotificationEvent;
use App\Models\Order\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CustomerNotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $input = $request->validate(['limit' => 'sometimes|integer|min:1|max:50', 'unread_only' => 'sometimes|in:0,1', 'cursor' => 'sometimes|string|max:2048']);
        $owner = (int) $request->user()->id;
        $limit = (int) ($input['limit'] ?? 20);
        $unread = (bool) ($input['unread_only'] ?? false);
        $query = CustomerNotificationEvent::visibleTo($owner)->when($unread, fn ($q) => $q->whereNull('read_at'));
        if (isset($input['cursor'])) {
            try {
                $cursor = json_decode(Crypt::decryptString($input['cursor']), true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($cursor) || ($cursor['owner'] ?? null) !== $owner || ($cursor['unread'] ?? null) !== $unread
                    || ! is_string($cursor['id'] ?? null) || ! preg_match('/\A[1-9][0-9]{0,19}\z/', $cursor['id'])) {
                    throw new \UnexpectedValueException;
                }
            } catch (\Throwable) {
                throw ValidationException::withMessages(['cursor' => 'Некорректная позиция списка.']);
            }
            $query->where('id', '<', $cursor['id']);
        }
        $rows = $query->orderByDesc('id')->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $next = $hasMore ? Crypt::encryptString(json_encode(['owner' => $owner, 'unread' => $unread, 'id' => (string) $rows->last()->id], JSON_THROW_ON_ERROR)) : null;
        return $this->privateJson(['data' => $rows->map(fn (CustomerNotificationEvent $row) => $this->serialize($row))->values(),
            'meta' => ['next_cursor' => $next, 'has_more' => $hasMore]]);
    }

    public function summary(Request $request): JsonResponse
    {
        return $this->privateJson(['unread_count' => $this->unreadCount((int) $request->user()->id)]);
    }

    public function read(Request $request, string $id): JsonResponse
    {
        $input = $request->validate(['read' => ['required', function ($attribute, $value, $fail): void {
            if (! is_bool($value)) { $fail('Требуется логическое значение.'); }
        }]]);
        $owner = (int) $request->user()->id;
        $result = DB::transaction(function () use ($owner, $id, $input): array {
            $snapshot = CustomerNotificationEvent::visibleTo($owner)->findOrFail($id);
            if ($snapshot->order_id) {
                Order::query()->whereKey($snapshot->order_id)->where('user_id', $owner)->lockForUpdate()->firstOrFail();
            } elseif ($snapshot->support_conversation_id) {
                \App\Models\SupportConversation::query()->customer($owner, null)->where('moderation_state', '!=', \App\Models\SupportConversation::MODERATION_QUARANTINE)->whereKey($snapshot->support_conversation_id)->lockForUpdate()->firstOrFail();
            }
            $row = CustomerNotificationEvent::visibleTo($owner)->lockForUpdate()->findOrFail($id);
            $next = $input['read'] ? ($row->read_at ?? now()) : null;
            $row->read_at = $next;
            if ($row->isDirty()) { $row->save(); }
            return ['id' => (string) $row->id, 'read_at' => $row->read_at?->utc()->toIso8601ZuluString(), 'unread_count' => $this->unreadCount($owner)];
        });
        return $this->privateJson($result);
    }

    private function unreadCount(int $owner): int
    {
        return CustomerNotificationEvent::visibleTo($owner)->whereNull('read_at')->count();
    }

    private function serialize(CustomerNotificationEvent $row): array
    {
        return ['id' => (string) $row->id, 'type' => $row->type, 'schema_version' => (int) $row->schema_version,
            'title' => $row->title, 'body' => $row->body,
            'occurred_at' => $row->occurred_at->utc()->toIso8601ZuluString(), 'created_at' => $row->created_at->utc()->toIso8601ZuluString(),
            'read_at' => $row->read_at?->utc()->toIso8601ZuluString(),
            'target' => $row->order_id ? ['type' => 'order', 'id' => (string) $row->order_id, 'web_path' => '/orders/'.$row->order_id]
                : ($row->support_conversation_id ? ['type' => 'support_conversation', 'id' => (string) $row->support_conversation_id, 'web_path' => '/support?conversation='.$row->support_conversation_id] : null)];
    }

    private function privateJson(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store')->header('Vary', 'Cookie, Authorization');
    }
}
