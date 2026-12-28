<?php

namespace App\Services\CustomerNotifications;

/** Общая отправка одного подготовленного покупательского письма. */
class SendPreparedCustomerMail
{
    public function send(PreparedMail $prepared): void
    {
        // Отдельный экземпляр штатного MailManager: не менять транспорт прежних сообщений.
        $manager = clone app('mail.manager');
        $manager->forgetMailers();
        $mailer = $manager->mailer($prepared->mailer);
        $transport = new CustomerMailTransport($mailer->getSymfonyTransport(), $prepared->recipient);
        $mailer->setSymfonyTransport($transport);
        // Любое исключение после начала send считаем неопределённым. Не логируем тело/адрес/trace.
        try {
            if ($mailer->to($prepared->recipient)->send($prepared->mailable) === null) {
                throw new SuppressedMail('Отправка была отменена.');
            }
        } catch (\Throwable $failure) {
            if (! $transport->accepted()) { throw $failure; }
            // Сбой listener после принятия SMTP не является поводом повторить письмо.
        }
    }
}
