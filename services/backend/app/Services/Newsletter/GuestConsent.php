<?php

namespace App\Services\Newsletter;

use App\Jobs\SendNewsletterConfirmation;
use App\Models\Newsletter\NewsletterSubscriber;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class GuestConsent
{
    /** Регистрация согласия не является согласием до подтверждения почты. */
    public function request(string $email, string $source): void
    {
        $email = mb_strtolower(trim($email));
        if (! in_array($source, ['checkout', 'newsletter_form'], true) || ! filter_var($email, FILTER_VALIDATE_EMAIL)) { return; }
        DB::transaction(function () use ($email, $source): void {
            if (User::where('email', $email)->exists()) { return; }
            // Не запускаем saved observer аккаунта на непроверенном адресе.
            NewsletterSubscriber::query()->insertOrIgnore(['email' => $email, 'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);
            $subscriber = NewsletterSubscriber::query()->where('email', $email)->lockForUpdate()->firstOrFail();
            if ($subscriber->is_active || ($subscriber->confirmation_id && $subscriber->consent_requested_at?->gt(now()->subMinutes(30)))) { return; }
            $nonce = (string) Str::uuid();
            NewsletterSubscriber::query()->whereKey($subscriber->id)->update(['consent_source' => $source, 'consent_requested_at' => now(),
                'confirmation_id' => $nonce, 'confirmation_expires_at' => now()->addDay(), 'consent_confirmed_at' => null]);
            DB::afterCommit(function () use ($subscriber, $nonce): void {
                try { SendNewsletterConfirmation::dispatch((int) $subscriber->id, $nonce); }
                catch (\Throwable $failure) { logger()->warning('Не удалось поставить подтверждение подписки в очередь', ['subscriber_id' => $subscriber->id, 'failure_type' => $failure::class]); }
            });
        });
    }

    /** Не храним бесконечно неподтверждённый новый контакт. */
    public function pruneExpired(): int
    {
        $ids = NewsletterSubscriber::query()->where('is_active', false)->whereNotNull('consent_source')
            ->whereNull('consent_confirmed_at')->where('confirmation_expires_at', '<', now()->subDays(7))
            ->whereNotIn('email', User::query()->select('email'))->orderBy('id')->limit(100)->pluck('id');
        return NewsletterSubscriber::query()->whereKey($ids->all())->where('is_active', false)->whereNull('consent_confirmed_at')
            ->where('confirmation_expires_at', '<', now()->subDays(7))->whereNotIn('email', User::query()->select('email'))->delete();
    }

    public function confirm(string $nonce): bool
    {
        return DB::transaction(function () use ($nonce): bool {
            $subscriber = NewsletterSubscriber::query()->where('confirmation_id', $nonce)->lockForUpdate()->first();
            if (! $subscriber || ! $subscriber->confirmation_expires_at?->isFuture()) { return false; }
            if (User::where('email', $subscriber->email)->exists()) {
                NewsletterSubscriber::query()->whereKey($subscriber->id)->update(['confirmation_id' => null, 'confirmation_expires_at' => null]);
                return false;
            }
            NewsletterSubscriber::query()->whereKey($subscriber->id)->update(['is_active' => true, 'consent_confirmed_at' => now(), 'confirmation_id' => null, 'confirmation_expires_at' => null]);
            return true;
        });
    }
}
