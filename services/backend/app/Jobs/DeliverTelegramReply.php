<?php
namespace App\Jobs;

use App\Services\Telegram\ReplyDelivery;
use App\Services\Telegram\TelegramTransport;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class DeliverTelegramReply implements ShouldQueue, ShouldBeUnique
{
    use Queueable;
    public int $tries = 1;
    public int $timeout = 20;
    public int $uniqueFor = 60;
    public function __construct(public readonly int $replyId) {}
    public function uniqueId(): string { return (string) $this->replyId; }
    public function handle(ReplyDelivery $delivery, TelegramTransport $transport): void
    {
        try {
            $delivery->process($this->replyId, $transport);
        } catch (\Throwable $failure) {
            // Durable intent remains for the bounded recovery path; never log exception payloads.
            logger()->warning('telegram_reply_processing_failed', ['type' => $failure::class]);
        }
    }
}
