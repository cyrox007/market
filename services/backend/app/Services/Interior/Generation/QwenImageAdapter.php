<?php

namespace App\Services\Interior\Generation;

use InvalidArgumentException;
use Throwable;

/** Qwen async protocol; actual provider acceptance remains a separately approved pilot. */
final class QwenImageAdapter implements GenerationAdapter
{
    private const REGIONS = ['ap-southeast-1', 'us-east-1', 'cn-beijing', 'cn-hongkong', 'eu-central-1', 'ap-northeast-1'];

    private const MODELS = ['qwen-image-2.1-pro', 'qwen-image-2.1-turbo'];

    private const PROMPT = 'Image 1 is the existing room, image 2 is the exact furniture reference. Place that one item naturally in the room. Keep its silhouette, proportions, materials, upholstery, color and visible construction; preserve room layout and framing. Adjust lighting and shadows consistently. Do not invent alternative furniture or duplicate the item. The result is a visual approximation, not a measured floor plan.';

    private readonly string $origin;

    private readonly string $providerScope;

    public function __construct(private readonly ImageProviderTransport $transport, private readonly SubmissionLedger $ledger,
        string $workspace, string $region, private readonly string $model, string $credentialProfile)
    {
        $this->providerScope = self::scope($workspace, $region, $this->model, $credentialProfile);
        $this->origin = 'https://'.$workspace.'.'.$region.'.maas.aliyuncs.com';
    }

    public static function scope(string $workspace, string $region, string $model, string $credentialProfile): string
    {
        if (! preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/D', $workspace) || ! in_array($region, self::REGIONS, true) || ! in_array($model, self::MODELS, true) || ! preg_match('/^[a-z0-9._-]{1,64}$/D', $credentialProfile)) {
            throw new InvalidArgumentException('Unsupported configured provider workspace, region or model.');
        }

        return hash('sha256', json_encode(['https://'.$workspace.'.'.$region.'.maas.aliyuncs.com', $model, $credentialProfile], JSON_THROW_ON_ERROR));
    }

    public function submit(string $attemptId, GenerationImage $room, GenerationImage $product): array
    {
        if (! self::validId($attemptId)) {
            throw new InvalidArgumentException('Invalid attempt ID.');
        }
        $fingerprint = hash('sha256', json_encode([$this->providerScope, self::PROMPT, $room->sha256, $product->sha256], JSON_THROW_ON_ERROR));
        // Claim is intentionally BEFORE POST. On timeout, crash or malformed response, never resubmit this attempt.
        if (! $this->ledger->claim($attemptId, $fingerprint, $this->providerScope)) {
            return $this->ledger->result($attemptId, $fingerprint) ?? ['state' => 'unknown'];
        }
        $result = ['state' => 'unknown'];
        try {
            $size = $room->width > $room->height ? '1024*768' : ($room->height > $room->width ? '768*1024' : '1024*1024');
            $response = $this->transport->request('POST', $this->origin.'/api/v1/services/aigc/image-generation/generation', [
                'Content-Type' => 'application/json', 'X-DashScope-Async' => 'enable',
            ], [
                'model' => $this->model, 'input' => ['messages' => [['role' => 'user', 'content' => [
                    ['image' => $room->dataUrl()], ['image' => $product->dataUrl()], ['text' => self::PROMPT],
                ]]]], 'parameters' => ['n' => 1, 'size' => $size, 'prompt_extend' => false],
            ]);
            $task = $response['body']['output']['task_id'] ?? null;
            $state = $response['body']['output']['task_status'] ?? null;
            if ($response['status'] >= 200 && $response['status'] < 300 && self::validId($task) && in_array($state, ['PENDING', 'RUNNING', 'SUCCEEDED', 'FAILED', 'CANCELED', 'UNKNOWN'], true)) {
                $result = ['state' => 'accepted', 'task_id' => $task];
                $request = $response['body']['request_id'] ?? null;
                if (self::validId($request)) {
                    $result['request_id'] = $request;
                }
            }
        } catch (Throwable) { /* request might have been billed before transport failed; remain UNKNOWN */
        }
        // If recording fails, the durable claim must still prevent a second POST. Never hide a ledger failure by retrying.
        $this->ledger->finish($attemptId, $result);

        return $result;
    }

    public function poll(string $taskId): GenerationPoll
    {
        if (! self::validId($taskId)) {
            throw new InvalidArgumentException('Invalid provider task ID.');
        }
        if (! $this->ledger->hasAcceptedTask($taskId, $this->providerScope)) {
            return new GenerationPoll('unknown');
        }
        try {
            $response = $this->transport->request('GET', $this->origin.'/api/v1/tasks/'.rawurlencode($taskId), []);
            $output = $response['body']['output'] ?? [];
            if ($response['status'] !== 200 || ($output['task_id'] ?? null) !== $taskId) {
                return new GenerationPoll('unknown');
            }
            $state = match ($output['task_status'] ?? null) {
                'PENDING' => 'pending','RUNNING' => 'running','FAILED' => 'failed','CANCELED' => 'cancelled','SUCCEEDED' => 'succeeded',default => 'unknown'
            };
            if ($state !== 'succeeded') {
                return new GenerationPoll($state);
            }
            $locator = $output['choices'][0]['message']['content'][0]['image'] ?? null;
            $parts = is_string($locator) && strlen($locator) <= 8192 && filter_var($locator, FILTER_VALIDATE_URL) && ! preg_match('/[\x00-\x20\x7f]/', $locator) ? parse_url($locator) : false;
            // No download is performed here. A future result downloader requires its own approved host allowlist and byte bounds.
            if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && $parts['port'] !== 443)) {
                return new GenerationPoll('unknown');
            }

            return new GenerationPoll('succeeded', $locator);
        } catch (Throwable) {
            return new GenerationPoll('unknown');
        }
    }

    private static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', $id) === 1;
    }
}
