<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class SupportReplyMail extends Mailable
{
    public function __construct(private bool $guest, private string $body) {}

    public function envelope(): Envelope { return new Envelope(subject: $this->subject ?? 'Менеджер ответил на обращение'); }

    public function content(): Content
    {
        $base = rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/');
        $url = in_array(parse_url($base, PHP_URL_SCHEME), ['http', 'https'], true) ? $base.'/support' : null;
        return new Content(view: 'mail.support-reply', text: 'mail.support-reply-text', with: [
            'customBody' => $this->body, 'supportUrl' => $url, 'guest' => $this->guest,
        ]);
    }
}
