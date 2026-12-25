<?php

namespace App\Services\Mail;

use App\Models\Mail\MailEvent;
use App\Models\Mail\MailEventLog;
use App\Models\Mail\MailEventTemplate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use App\Services\StaffNotifications\RetryableDeliveryFailure;
use App\Services\StaffNotifications\PermanentDeliveryFailure;
use App\Services\StaffNotifications\StaffMailActivation;
use App\Services\StaffNotifications\SuppressedDelivery;
use Symfony\Component\Mailer\Transport\SendmailTransport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;

class MailEventService
{
    /**
     * Send mail based on event code.
     *
     * @param string $eventCode Код события (например, 'order.created')
     * @param string $recipientEmail Email получателя
     * @param array<string, mixed> $variables Переменные для подстановки в шаблон
     * @param MailEventTemplate|null $template Конкретный шаблон (если не указан, используется default)
     * @return bool Успешно ли отправлено письмо
     */
    public function send(string $eventCode, string $recipientEmail, array $variables = [], ?MailEventTemplate $template = null): bool
    {
        return app(MailDeliveryPolicy::class)->deliver($eventCode, $recipientEmail,
            fn () => $this->sendAllowed($eventCode, $recipientEmail, $variables, $template));
    }

    protected function sendAllowed(string $eventCode, string $recipientEmail, array $variables, ?MailEventTemplate $template): bool
    {
        try {
            // Находим событие
            $event = MailEvent::findByCode($eventCode);
            if (!$event || !$event->is_active) {
                Log::warning("Mail event not found or inactive: {$eventCode}");
                return false;
            }

            // Получаем шаблон
            if (!$template) {
                $template = $event->getActiveTemplate();
            }

            if (!$template || !$template->is_active) {
                Log::warning("Mail template not found or inactive for event: {$eventCode}");
                return false;
            }

            // Заменяем переменные в шаблоне
            $replaced = $template->replaceVariables($variables, html: true);
            $subject = $replaced['subject'];
            $body = $replaced['body'];
            if ($event->category === 'promotion') {
                $url = \Illuminate\Support\Facades\URL::signedRoute('newsletter.unsubscribe', ['email' => strtolower(trim($recipientEmail))]);
                $body .= '<p><a href="'.e($url).'">Отписаться от акций и скидок</a></p>';
            }

            // Создаем лог перед отправкой
            $log = MailEventLog::create([
                'mail_event_id' => $event->id,
                'mail_event_template_id' => $template->id,
                'recipient_email' => $recipientEmail,
                'subject' => $subject,
                'body' => $body,
                'status' => 'pending',
                'variables' => $variables,
            ]);

            // Отправляем письмо
            try {
                $this->sendRendered($recipientEmail, $subject, $body);

                // Помечаем как отправленное
                $log->markAsSent();

                return true;
            } catch (\Exception $e) {
                // Помечаем как неудачное
                $log->markAsFailed($e->getMessage());
                Log::error("Failed to send mail for event {$eventCode}: " . $e->getMessage());
                throw new MailDeliveryException("Mail transport failed for {$eventCode}", 0, $e);
            }
        } catch (\Exception $e) {
            if ($e instanceof MailDeliveryException) {
                throw $e;
            }
            Log::error("Error in MailEventService::send for event {$eventCode}: " . $e->getMessage(), [
                'exception' => $e,
            ]);
            return false;
        }
    }

    /**
     * Send mail using Mailable class with event template.
     *
     * @param string $eventCode Код события
     * @param string $recipientEmail Email получателя
     * @param \Illuminate\Mail\Mailable $mailable Mailable класс
     * @param array<string, mixed> $variables Переменные для подстановки
     * @return bool Успешно ли отправлено письмо
     */
    public function sendMailable(string $eventCode, string $recipientEmail, $mailable, array $variables = []): bool
    {
        return app(MailDeliveryPolicy::class)->deliver($eventCode, $recipientEmail,
            fn () => $this->sendMailableAllowed($eventCode, $recipientEmail, $mailable, $variables));
    }

    protected function sendMailableAllowed(string $eventCode, string $recipientEmail, $mailable, array $variables): bool
    {
        if (method_exists($mailable, 'requiresConfidentialTransport') && $mailable->requiresConfidentialTransport()
            && $this->usesLogTransport((string) ($mailable->mailer ?? config('mail.default')))) {
            Log::warning('Confidential order email was not sent: configure a non-logging mail transport.', ['event' => $eventCode]);
            return false;
        }
        try {
            // Находим событие
            $event = MailEvent::findByCode($eventCode);
            if (!$event || !$event->is_active) {
                Log::warning("Mail event not found or inactive: {$eventCode}");
                return false;
            }

            // Получаем шаблон
            $template = $event->getActiveTemplate();
            if (!$template || !$template->is_active) {
                Log::warning("Mail template not found or inactive for event: {$eventCode}");
                return false;
            }

            // Заменяем переменные в шаблоне
            $replaced = $template->replaceVariables($variables, html: true);
            $subject = $replaced['subject'];
            $body = $replaced['body'];
            if ($event->category === 'promotion') {
                $url = \Illuminate\Support\Facades\URL::signedRoute('newsletter.unsubscribe', ['email' => strtolower(trim($recipientEmail))]);
                $body .= '<p><a href="'.e($url).'">Отписаться от акций и скидок</a></p>';
            }

            // Устанавливаем subject и body в mailable
            $mailable->subject($subject);
            if (method_exists($mailable, 'setBody')) {
                $mailable->setBody($body);
            }

            // Создаем лог перед отправкой
            $log = MailEventLog::create([
                'mail_event_id' => $event->id,
                'mail_event_template_id' => $template->id,
                'recipient_email' => $recipientEmail,
                'subject' => $subject,
                'body' => $body,
                'status' => 'pending',
                'variables' => $variables,
            ]);

            // Отправляем письмо
            try {
                Mail::to($recipientEmail)->send($mailable);

                // Помечаем как отправленное
                $log->markAsSent();

                return true;
            } catch (\Exception $e) {
                // Помечаем как неудачное
                $log->markAsFailed($e->getMessage());
                Log::error("Failed to send mailable for event {$eventCode}: " . $e->getMessage());
                throw new MailDeliveryException("Mail transport failed for {$eventCode}", 0, $e);
            }
        } catch (\Exception $e) {
            if ($e instanceof MailDeliveryException) {
                throw $e;
            }
            Log::error("Error in MailEventService::sendMailable for event {$eventCode}: " . $e->getMessage(), [
                'exception' => $e,
            ]);
            return false;
        }
    }

    /**
     * A registration challenge is confidential and pre-account. Reuse the
     * existing template and transport, but never persist recipient, body,
     * variables or transport diagnostics in the event log.
     */
    public function sendRegistrationCode(
        #[\SensitiveParameter] string $recipientEmail,
        #[\SensitiveParameter] string $code,
    ): bool {
        if (preg_match('/\A[0-9]{4}\z/', $code) !== 1
            || $this->usesLogTransport((string) config('mail.default'))) {
            return false;
        }

        $event = MailEvent::findByCode('user.registration_code');
        if (! $event || $event->category !== 'transactional') {
            return false;
        }

        $template = $event->getActiveTemplate();
        if (! $template) {
            return false;
        }

        // Append the secret after template rendering; it is deliberately not
        // a template variable, so it cannot be substituted into links/subject.
        $rendered = $template->replaceVariables([], html: true);
        $body = $rendered['body'].'<p>Код подтверждения почты: <strong>'.e($code).'</strong></p>';

        try {
            $this->sendRendered($recipientEmail, $rendered['subject'], $body);
        } catch (\Throwable) {
            // Do not preserve the original exception or message content.
            throw new MailDeliveryException('Registration code transport failed.');
        }

        return true;
    }


    /**
     * Служебное письмо уже находится внутри доставки N01. Не создавать
     * вторую очередь или MailEventLog (тот хранит адрес, тело и SMTP-ошибки).
     */
    public function sendStaffNotification(
        string $eventCode,
        #[\SensitiveParameter] string $recipientEmail,
        array $variables,
        string $url,
        string $deliveryKey,
    ): void {
        $activationId = StaffMailActivation::current();
        if ($activationId === null) {
            throw new SuppressedDelivery('Системный почтовый канал отключён.');
        }

        try {
            $event = MailEvent::findByCode($eventCode);
            $template = $event?->category === 'transactional' ? $event->getActiveTemplate() : null;
            if (! $template) {
                throw new PermanentDeliveryFailure('Служебный шаблон недоступен.');
            }
            $rendered = $template->replaceVariables($variables, html: true);
            // Ссылку добавляет сервер, а не редактируемый шаблон. Видимый URL
            // сохраняет возможность открыть заказ и в текстовом клиенте.
            $body = $rendered['body'].'<p>Открыть заказ: '.e($url).'</p>';
            // Отдельный экземпляр штатного MailManager: не менять сохранённый
            // транспорт покупательских писем, не допускать failover/log.
            $manager = clone app('mail.manager');
            $manager->forgetMailers();
            $mailer = $manager->mailer((string) config('staff_notifications.mailer', 'smtp'));
            $transport = $mailer->getSymfonyTransport();
            if (! $transport instanceof SmtpTransport && ! $transport instanceof SendmailTransport) {
                throw new PermanentDeliveryFailure('Служебный канал требует прямой SMTP или sendmail.');
            }
            $staffTransport = new StaffSmtpTransport($transport, $recipientEmail, $activationId);
            $mailer->setSymfonyTransport($staffTransport);
        } catch (\Illuminate\Database\QueryException) {
            // Временный сбой обращения к шаблону до передачи безопасно повторить.
            throw new RetryableDeliveryFailure('Не удалось прочитать служебный шаблон.');
        } catch (\Throwable) {
            // Ошибка конфигурации/шаблона/подготовки требует исправления,
            // а не автоматического повторения одного и того же письма.
            throw new PermanentDeliveryFailure('Не удалось подготовить служебное письмо.');
        }

        // Повторная проверка непосредственно перед входом в Laravel Mailer;
        // подготовка шаблона и транспорта не должна пережить смену активации.
        if (! StaffMailActivation::allowsId($activationId)) {
            throw new SuppressedDelivery('Системная активация почтового канала изменилась.');
        }

        try {
            $sent = $mailer->send(['html' => 'mail.staff-template-html', 'text' => 'mail.template-text'],
                ['customBody' => $body, 'staffActionUrl' => $url], function ($message) use ($recipientEmail, $rendered, $deliveryKey): void {
                    $message->to($recipientEmail)->subject($rendered['subject']);
                    $message->getSymfonyMessage()->getHeaders()->addIdHeader(
                        'Message-ID', 'staff-'.hash('sha256', $deliveryKey).'@staff-notifications.invalid'
                    );
                });
            if ($sent === null) {
                throw new PermanentDeliveryFailure('Отправка служебного письма отменена.');
            }
        } catch (\Throwable $failure) {
            // Например, Laravel listener после SMTP/250 может завершиться
            // ошибкой. Транспорт уже принял письмо: не повторять его.
            if ($staffTransport->accepted()) {
                return;
            }
            if ($staffTransport->confirmedNotSent()) {
                if ($failure instanceof SuppressedDelivery) {
                    throw $failure;
                }
                if ($failure instanceof RetryableDeliveryFailure) {
                    throw new RetryableDeliveryFailure('SMTP подтвердил непринятие служебного письма.');
                }
                throw new PermanentDeliveryFailure('Служебное письмо не передано SMTP.');
            }
            // Без original exception: текст/trace SMTP может содержать адрес,
            // тело и секреты. После начала передачи исход может быть неизвестен.
            throw new MailDeliveryException('Результат SMTP-передачи неизвестен.');
        }
    }

    /** Подтверждение согласия не хранит секретную ссылку, адрес или тело в журнале. */
    public function sendNewsletterConfirmation(#[\SensitiveParameter] string $email, #[\SensitiveParameter] string $url): void
    {
        $mailer = (string) config('mail.default');
        if ($this->usesLogTransport($mailer)) { return; }
        $this->sendRendered($email, 'Подтвердите подписку на акции и предложения', '<p>Если вы хотите получать акции и предложения, откройте ссылку и подтвердите подписку.</p><p><a href="'.e($url).'">Подтвердить подписку</a></p><p>Если вы не подавали заявку, ничего не делайте.</p>');
    }

    private function sendRendered(
        #[\SensitiveParameter] string $recipientEmail,
        string $subject,
        #[\SensitiveParameter] string $body,
    ): void {
        Mail::send(['html' => 'mail.template-html', 'text' => 'mail.template-text'], ['customBody' => $body], function ($message) use ($recipientEmail, $subject) {
            $message->to($recipientEmail)->subject($subject);
        });
    }

    private function usesLogTransport(string $mailer, array $visited = []): bool
    {
        if (in_array($mailer, $visited, true)) {
            return true;
        }
        $visited[] = $mailer;
        $config = config('mail.mailers.'.$mailer, []);
        if (($config['transport'] ?? $mailer) === 'log') {
            return true;
        }
        foreach ($config['mailers'] ?? [] as $child) {
            if ($this->usesLogTransport((string) $child, $visited)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Get available variables for event.
     *
     * @param string $eventCode Код события
     * @return array<string> Список доступных переменных
     */
    public function getAvailableVariables(string $eventCode): array
    {
        $event = MailEvent::findByCode($eventCode);
        if (!$event) {
            return [];
        }

        $template = $event->getActiveTemplate();
        if (!$template || !$template->variables) {
            return [];
        }

        return $template->variables;
    }
}
