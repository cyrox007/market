<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Account\RegistrationDrafts;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;
use SensitiveParameter;
use Throwable;

final class SendRegistrationCode implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 25;
    public int $backoff = 10;

    // Even before Laravel encrypts the job, its serialized properties contain
    // neither the bearer ID nor the code in plaintext.
    public readonly string $encryptedPayload;

    public function __construct(
        #[SensitiveParameter] string $id,
        string $version,
        #[SensitiveParameter] string $code,
    ) {
        $this->onConnection('redis')->onQueue('registration-mail');
        $this->encryptedPayload = Crypt::encryptString(json_encode([
            'id' => $id,
            'version' => $version,
            'code' => $code,
        ], JSON_THROW_ON_ERROR));
    }

    public function handle(RegistrationDrafts $drafts): void
    {
        try {
            $payload = json_decode(Crypt::decryptString($this->encryptedPayload), true, 512, JSON_THROW_ON_ERROR);
            $drafts->sendCurrentCode($payload['id'], $payload['version'], $payload['code']);
        } catch (Throwable) {
            // Do not persist a mail transport exception that could contain
            // message content or a recipient in failed_jobs or worker logs.
            throw new RuntimeException('Registration code delivery failed.');
        }
    }
}
