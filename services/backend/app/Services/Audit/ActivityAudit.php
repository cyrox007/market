<?php

namespace App\Services\Audit;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class ActivityAudit
{
    public function enabled(): bool { return (bool) config('activity_audit.enabled'); }

    public function context(?User $actor = null): array
    {
        if ($actor === null && AuditExecutionContext::current() !== null) { return AuditExecutionContext::current(); }
        $request = app()->bound('request') ? request() : null;
        $source = 'system';
        if ($request instanceof Request && $request->route()) {
            $source = match (true) {
                $request->is('api/v1/integration/*') => 'integration',
                $request->is('api/v1/payment/*/callback') => 'bank',
                $request->is('office', 'office/*', 'livewire/*') => 'admin',
                default => 'storefront',
            };
            $actor ??= in_array($source, ['bank','integration'], true) ? null : ($request->user() ?? $request->user('web'));
            $requestId = $request->attributes->get('activity_audit_request_id');
            if (! $requestId) {
                $requestId = (string) Str::uuid();
                $request->attributes->set('activity_audit_request_id', $requestId);
            }
            $tag = null;
            if ($request->hasSession()) {
                $nonce = $request->session()->get('activity_audit_nonce');
                if (! is_string($nonce)) {
                    $nonce = bin2hex(random_bytes(32));
                    $request->session()->put('activity_audit_nonce', $nonce);
                }
                $tag = hash_hmac('sha256', $nonce, (string) config('app.key'));
            }
        } else {
            if ($actor && $actor->isStaff()) { $source = 'admin'; }
            $requestId = null;
            $tag = null;
        }
        return [
            'actor_type' => $actor ? ($source === 'admin' && $actor->isStaff() ? 'admin' : 'user') : (in_array($source, ['integration','bank','system'], true) ? $source : 'guest'),
            'source' => $source,
            'actor_id' => $actor?->id,
            'session_tag' => $tag,
            'request_id' => $requestId,
        ];
    }


    /**
     * Открытие уже авторизованной страницы или формы Filament.
     * Не вызывается из heartbeat, повторного render/hydrate и фоновых задач.
     */
    public function staffRecordOpened(\Illuminate\Database\Eloquent\Model $record, bool $edit = false): void
    {
        if (! $this->enabled()) { return; }
        try {
            $subject = match (true) {
                $record instanceof \App\Models\Order\Order => 'order',
                $record instanceof \App\Models\Product\Product => 'product',
                default => null,
            };
            $actor = auth('web')->user();
            $panel = \Filament\Facades\Filament::getPanel('admin_sv');
            if ($subject === null || ! $record->exists || ! $actor instanceof User
                || ! $actor->canAccessPanel($panel)
                || ! \Illuminate\Support\Facades\Gate::forUser($actor)->allows($edit ? 'update' : 'view', $record)) {
                return;
            }

            // Событие вызывается только из серверной точки входа редактора/карточки.
            // Используем прежний безопасный контекст, включая псевдоним сессии.
            $context = $this->context($actor);
            $context['actor_type'] = 'admin';
            $context['source'] = 'admin';
            $this->bestEffort($subject === 'order' ? 'order' : 'admin',
                $subject.($edit ? '.edit_opened' : '.view'), $subject, (int) $record->getKey(), context: $context);
        } catch (\Throwable $e) {
            Log::warning('activity_audit_staff_open_failed', ['exception_type' => $e::class]);
        }
    }


    /** Изменения связанных таблиц, у которых нет события Eloquent Product::updated. */
    public function staffProductAggregateChanged(\App\Models\Product\Product $product, array $fields): void
    {
        if (! $this->enabled() || $fields === []) {
            return;
        }
        try {
            $actor = auth('web')->user();
            $panel = \Filament\Facades\Filament::getPanel('admin_sv');
            if (! $actor instanceof User || ! $actor->canAccessPanel($panel)
                || ! \Illuminate\Support\Facades\Gate::forUser($actor)->allows('update', $product)) {
                return;
            }
            $context = $this->context($actor);
            $context['actor_type'] = 'admin';
            $context['source'] = 'admin';
            $this->bestEffort('admin', 'product.aggregate_updated', 'product', (int) $product->getKey(),
                details: ['fields' => $fields], context: $context);
        } catch (\Throwable $error) {
            Log::warning('activity_audit_product_aggregate_failed', ['exception_type' => $error::class]);
        }
    }

    // No request bodies, arbitrary metadata, raw IPs, secrets or exception messages.
    // Only bounded, enumerated fields are accepted by this service.
    public function record(string $category, string $event, ?string $subject = null, ?int $id = null,
        string $result = 'success', array $details = [], ?array $context = null, ?string $eventId = null, ?string $occurredAt = null): void
    {
        if (! $this->enabled()) { return; }
        if (! array_key_exists($category, config('activity_audit.retention_days'))
            || ! preg_match('/^[a-z][a-z0-9_.]{0,99}$/D', $event)
            || ! in_array($result, ['success', 'denied', 'error'], true)) {
            throw new \InvalidArgumentException('Invalid audit event');
        }
        $safe = [];
        foreach ($details as $key => $value) {
            if (in_array($key, ['http_status', 'product_id', 'quantity', 'order_id', 'payment_id', 'refund_id', 'changed_count', 'added_count', 'removed_count', 'selected_count', 'product_count', 'category_count'], true)
                && (is_int($value) || (is_string($value) && ctype_digit($value)))) {
                $safe[$key] = (int) $value;
            }
            if (in_array($key, ['product_ids','target_ids'], true) && is_array($value)) {
                $safe[$key] = array_values(array_slice(array_unique(array_filter($value, fn ($v) => is_int($v) && $v > 0)), 0, 100));
            }
            if ($key === 'fields' && is_array($value)) {
                $allowedFields = ['name','is_active','is_enabled','is_coming_soon','status','payment_method','delivery_type','total','price','sale_price','amount_paid','onec_price_locked','allow_preorder','email','phone','password','address_id','contact_email','contact_phone','contact_name','comment','configuration','roles'];
                // Только канонические имена разделов агрегата, без значений и персональных данных.
                if ($event === 'product.aggregate_updated' && $subject === 'product') {
                    $allowedFields = ['offer_attributes', 'variant_attributes', 'variation_axes', 'categories',
                        'color_rows', 'warehouse_stocks', 'images_gallery', 'bundle_groups', 'bundle_components',
                        'bundle_price', 'bundle_mode', 'variants', 'variant_labels'];
                }
                $safe[$key] = array_values(array_slice(array_intersect($value, $allowedFields), 0, 30));
            }
            if ($key === 'changes' && is_array($value)) {
                $names = $value['name'] ?? null;
                if ($event === 'product.updated' && $subject === 'product'
                    && is_array($names) && array_is_list($names) && count($names) === 2
                    && collect($names)->every(fn ($name) => $name === null || is_string($name))) {
                    $safe['changes']['name'] = array_map(
                        fn (?string $name) => $name === null ? null : mb_substr($name, 0, 255),
                        $names
                    );
                }
                foreach (['is_active','is_enabled','is_coming_soon','allow_preorder','total','price','sale_price','amount_paid','onec_price_locked'] as $field) {
                    $pair = $value[$field] ?? null;
                    if (is_array($pair) && count($pair) === 2 && array_is_list($pair)
                        && collect($pair)->every(fn ($v) => $v === null || is_bool($v) || is_int($v) || is_float($v)
                            || (is_string($v) && strlen($v) <= 24 && is_numeric($v)))) {
                        $safe['changes'][$field] = $pair;
                    }
                }
            }
            if (in_array($key, ['previous_refund_status','new_refund_status'], true) && is_string($value)
                && in_array($value, ['pending','in_progress','completed','failed'], true)) { $safe[$key] = $value; }
            if (in_array($key, ['previous_payment_status','new_payment_status'], true) && is_string($value)
                && in_array($value, ['pending','paid','declined','cancelled','refunded','partially_refunded','timeout','authorized','failed'], true)) { $safe[$key] = $value; }
            if (in_array($key, ['previous_status','new_status'], true) && is_string($value)
                && in_array($value, array_column(\App\Models\Order\OrderStatus::cases(), 'value'), true)) {
                $safe[$key] = $value;
            }
        }
        if (in_array($event, ['staff_notifications.recover_started', 'staff_notifications.recover_completed'], true)
            && $category === 'admin') {
            foreach (['limit', 'events', 'deliveries', 'events_selected', 'deliveries_selected',
                'dispatch_initiated', 'dispatch_errors', 'skipped', 'quarantined', 'deferred'] as $key) {
                if (is_int($details[$key] ?? null) && $details[$key] >= 0 && $details[$key] <= 500) {
                    $safe[$key] = $details[$key];
                }
            }
        }
        if ($event === 'staff_notifications.recover_completed' && $category === 'admin') {
            if (in_array($details['status'] ?? null, ['completed', 'partial', 'error'], true)) {
                $safe['status'] = $details['status'];
            }
            if (in_array($details['reason_code'] ?? null, ['queue_dispatch_failed', 'queue_driver_unavailable'], true)) {
                $safe['reason_code'] = $details['reason_code'];
            }
        }
        if ($event === 'staff_notifications.reopen_delivery' && $subject === 'staff_notification_delivery' && $category === 'admin') {
            foreach (['confirmed_not_sent', 'worker_stopped'] as $key) {
                if (is_bool($details[$key] ?? null)) {
                    $safe[$key] = $details[$key];
                }
            }
            $reason = $details['previous_reason_code'] ?? null;
            if (is_string($reason) && \App\Services\StaffNotifications\StaffNotificationReason::tryFrom($reason)) {
                $safe['previous_reason_code'] = $reason;
            }
        }
        if ($event === 'audit.settings_changed') {
            foreach (config('activity_audit.retention_days') as $categoryKey => $defaultDays) {
                $days = $details['retention_days'][$categoryKey] ?? null;
                if (is_int($days) && $days >= 7 && $days <= 1095) { $safe['retention_days'][$categoryKey] = $days; }
            }
            if (is_bool($details['behavior_enabled'] ?? null)) { $safe['behavior_enabled'] = $details['behavior_enabled']; }
        }
        $eventId ??= (string) Str::uuid();
        try {
            DB::table('activity_audit_events')->insert(array_merge($context ?? $this->context(), [
            'event_id' => $eventId, 'category' => $category, 'event_type' => $event,
            'subject_type' => $subject, 'subject_id' => $id, 'result' => $result,
            'details' => json_encode($safe, JSON_THROW_ON_ERROR), 'created_at' => $occurredAt ?? now()->format('Y-m-d H:i:s.u'),
            ]));
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            if (! DB::table('activity_audit_events')->where('event_id', $eventId)->exists()) { throw $e; }
        }
    }

    public function bestEffort(string $category, string $event, ?string $subject = null, ?int $id = null,
        string $result = 'success', array $details = [], ?array $context = null): void
    {
        try { $this->record($category, $event, $subject, $id, $result, $details, $context); }
        catch (\Throwable $e) { Log::warning('activity_audit_write_failed', ['category' => $category, 'event' => $event, 'exception_type' => $e::class]); }
    }

    public static function canView(?User $user): bool
    {
        // No reliance on global Gate::before, nor on customer/admin session alone.
        return $user !== null && ($user->hasRole('super_admin')
            || ($user->hasRole('admin') && $user->checkPermissionTo('viewAny activity_audit', 'web')));
    }

    public static function canExport(?User $user): bool
    {
        return self::canView($user) && ($user->hasRole('super_admin') || $user->checkPermissionTo('export activity_audit', 'web'));
    }
}
