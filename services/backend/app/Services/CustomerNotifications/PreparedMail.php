<?php

namespace App\Services\CustomerNotifications;

use Illuminate\Mail\Mailable;

/** Только в памяти worker, никогда в сериализованной очереди или журнале. */
final readonly class PreparedMail
{
    public function __construct(
        public int $eventId,
        public string $code,
        #[\SensitiveParameter] public string $recipient,
        public string $mailer,
        public Mailable $mailable,
    ) {}
}
