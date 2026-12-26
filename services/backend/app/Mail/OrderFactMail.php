<?php

namespace App\Mail;

use App\Models\Order\Order;
use App\Services\Order\GuestOrderAccess;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Письмо о уже состоявшемся факте. Ссылка гостя вычисляется только при подготовке тела. */
final class OrderFactMail extends Mailable
{
    public function __construct(private Order $order, private string $title, private string $body, private ?string $customBody = null) {}

    public function envelope(): Envelope { return new Envelope(subject: $this->subject ?? $this->title); }

    public function content(): Content
    {
        $url = null;
        if ($this->order->guest_checkout || $this->order->user_id === null) {
            $url = app(GuestOrderAccess::class)->emailUrl($this->order);
        } else {
            $base = rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/');
            if (in_array(parse_url($base, PHP_URL_SCHEME), ['http', 'https'], true)) { $url = $base.'/orders/'.$this->order->id; }
        }
        return new Content(view: 'mail.template-html', text: 'mail.template-text', with: [
            'customBody' => $this->customBody, 'fallbackBody' => $this->body, 'orderFactUrl' => $url,
        ]);
    }

    public function setBody(string $body): self { $this->customBody = $body; return $this; }
}
