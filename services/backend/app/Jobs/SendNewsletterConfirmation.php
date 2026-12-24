<?php

namespace App\Jobs;

use App\Models\Newsletter\NewsletterSubscriber;
use App\Models\User;
use App\Services\Mail\MailEventService;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\URL;

final class SendNewsletterConfirmation implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;
    public int $tries = 1;
    public int $timeout = 30;
    public function __construct(public readonly int $subscriberId, public readonly string $nonce) {}
    public function handle(MailEventService $mail): void
    {
        $subscriber = NewsletterSubscriber::find($this->subscriberId);
        if (! $subscriber || $subscriber->is_active || $subscriber->confirmation_id !== $this->nonce
            || ! $subscriber->confirmation_expires_at?->isFuture() || User::where('email', $subscriber->email)->exists()) { return; }
        $url = URL::temporarySignedRoute('newsletter.confirm', $subscriber->confirmation_expires_at, ['id' => $this->nonce]);
        try { $mail->sendNewsletterConfirmation($subscriber->email, $url); }
        catch (\Throwable) { throw new \RuntimeException('Не удалось отправить подтверждение подписки.'); }
    }
}
