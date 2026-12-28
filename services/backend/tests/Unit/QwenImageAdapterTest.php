<?php

namespace Tests\Unit;

use App\Services\Interior\Generation\GenerationImage;
use App\Services\Interior\Generation\ImageProviderTransport;
use App\Services\Interior\Generation\QwenImageAdapter;
use App\Services\Interior\Generation\SubmissionLedger;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class QwenImageAdapterTest extends TestCase
{
    private const ATTEMPT = '00000000-0000-4000-8000-000000000001';

    private const TASK = '00000000-0000-4000-8000-000000000002';

    public function test_async_payload_is_exact_and_duplicate_paid_submission_is_not_replayed(): void
    {
        $transport = new RecordingImageTransport([['status' => 200, 'body' => ['output' => ['task_status' => 'PENDING', 'task_id' => self::TASK]]]]);
        $ledger = new TestSubmissionLedger;
        $adapter = new QwenImageAdapter($transport, $ledger, 'fixture-workspace', 'ap-southeast-1', 'qwen-image-2.1-pro', 'fixture-profile');
        $room = $this->image(400, 300);
        $product = $this->image(320, 400);
        $result = $adapter->submit(self::ATTEMPT, $room, $product);
        self::assertSame(['state' => 'accepted', 'task_id' => self::TASK], $result);
        self::assertSame($result, $adapter->submit(self::ATTEMPT, $room, $product));
        self::assertSame(['state' => 'unknown'], $adapter->submit(self::ATTEMPT, $product, $room));
        self::assertCount(1, $transport->requests);
        [$method,$url,$headers,$body] = $transport->requests[0];
        self::assertSame('POST', $method);
        self::assertSame('https://fixture-workspace.ap-southeast-1.maas.aliyuncs.com/api/v1/services/aigc/image-generation/generation', $url);
        self::assertSame('enable', $headers['X-DashScope-Async']);
        self::assertArrayNotHasKey('Authorization', $headers);
        self::assertSame('qwen-image-2.1-pro', $body['model']);
        self::assertSame(1, $body['parameters']['n']);
        self::assertSame('1024*768', $body['parameters']['size']);
        self::assertSame($room->dataUrl(), $body['input']['messages'][0]['content'][0]['image']);
        self::assertSame($product->dataUrl(), $body['input']['messages'][0]['content'][1]['image']);
        self::assertStringContainsString('exact furniture', $body['input']['messages'][0]['content'][2]['text']);
    }

    public function test_timeout_malformed_response_and_crash_after_post_never_resubmit(): void
    {
        $room = $this->image();
        $product = $this->image(300, 400);
        foreach ([new RuntimeException('synthetic timeout'), ['status' => 503, 'body' => []], ['status' => 200, 'body' => ['output' => ['task_status' => 'PENDING']]]] as $response) {
            $transport = new RecordingImageTransport([$response]);
            $ledger = new TestSubmissionLedger;
            $adapter = new QwenImageAdapter($transport, $ledger, 'test', 'eu-central-1', 'qwen-image-2.1-turbo', 'fixture-profile');
            self::assertSame(['state' => 'unknown'], $adapter->submit(self::ATTEMPT, $room, $product));
            self::assertSame(['state' => 'unknown'], $adapter->submit(self::ATTEMPT, $room, $product));
            self::assertCount(1, $transport->requests);
        }
        $transport = new RecordingImageTransport([['status' => 200, 'body' => ['output' => ['task_status' => 'PENDING', 'task_id' => self::TASK]]]]);
        $ledger = new TestSubmissionLedger;
        $ledger->failFinish = true;
        $adapter = new QwenImageAdapter($transport, $ledger, 'test', 'ap-southeast-1', 'qwen-image-2.1-pro', 'fixture-profile');
        try {
            $adapter->submit(self::ATTEMPT, $room, $product);
            self::fail('Ledger failure hidden');
        } catch (RuntimeException $e) {
            self::assertSame('synthetic ledger failure', $e->getMessage());
        }
        self::assertSame(['state' => 'unknown'], $adapter->submit(self::ATTEMPT, $room, $product));
        self::assertCount(1, $transport->requests);
    }

    public function test_poll_is_read_only_task_bound_and_never_fetches_result_url(): void
    {
        $locator = 'https://synthetic-result.example.test/photo.png?signature=synthetic';
        $reply = fn ($state, $extra = []) => ['status' => 200, 'body' => ['output' => ['task_id' => self::TASK, 'task_status' => $state] + $extra]];
        $transport = new RecordingImageTransport([['status' => 200, 'body' => ['output' => ['task_status' => 'PENDING', 'task_id' => self::TASK]]], $reply('RUNNING'), $reply('SUCCEEDED', ['choices' => [['message' => ['content' => [['image' => $locator]]]]]]), $reply('FAILED'), $reply('CANCELED'), $reply('SUCCEEDED', ['choices' => [['message' => ['content' => [['image' => 'http://example.test/untrusted']]]]]]), ['status' => 200, 'body' => ['output' => ['task_id' => self::ATTEMPT, 'task_status' => 'RUNNING']]]]);
        $ledger = new TestSubmissionLedger;
        $adapter = new QwenImageAdapter($transport, $ledger, 'test', 'ap-southeast-1', 'qwen-image-2.1-pro', 'fixture-profile');
        self::assertSame('unknown', $adapter->poll(self::TASK)->state);
        self::assertCount(0, $transport->requests);
        self::assertSame('accepted', $adapter->submit(self::ATTEMPT, $this->image(), $this->image())['state']);
        $otherProfile = new QwenImageAdapter($transport, $ledger, 'test', 'ap-southeast-1', 'qwen-image-2.1-pro', 'other-profile');
        self::assertSame('unknown', $otherProfile->poll(self::TASK)->state);
        self::assertCount(1, $transport->requests);
        self::assertSame('running', $adapter->poll(self::TASK)->state);
        $done = $adapter->poll(self::TASK);
        self::assertSame('succeeded', $done->state);
        self::assertSame($locator, $done->resultLocator());
        self::assertStringNotContainsString('signature', json_encode($done));
        self::assertSame('failed', $adapter->poll(self::TASK)->state);
        self::assertSame('cancelled', $adapter->poll(self::TASK)->state);
        self::assertSame('unknown', $adapter->poll(self::TASK)->state);
        self::assertSame('unknown', $adapter->poll(self::TASK)->state);
        foreach (array_slice($transport->requests, 1) as [$method,$url]) {
            self::assertSame('GET', $method);
            self::assertSame('https://test.ap-southeast-1.maas.aliyuncs.com/api/v1/tasks/'.self::TASK, $url);
        }
    }

    public function test_arbitrary_endpoint_model_and_image_url_are_rejected_before_transport(): void
    {
        $transport = new RecordingImageTransport([]);
        foreach ([['bad.example/test', 'ap-southeast-1', 'qwen-image-2.1-pro'], ['test', 'https://example.test', 'qwen-image-2.1-pro'], ['test', 'ap-southeast-1', 'unapproved-model']] as [$workspace,$region,$model]) {
            try {
                new QwenImageAdapter($transport, new TestSubmissionLedger, $workspace, $region, $model, 'fixture-profile');
                self::fail('Unapproved provider parameters accepted');
            } catch (\InvalidArgumentException) {
                self::assertCount(0, $transport->requests);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        new GenerationImage('https://example.test/photo.png');
    }

    private function image(int $width = 320, int $height = 300): GenerationImage
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagejpeg($image);

        return new GenerationImage(ob_get_clean());
    }
}
final class RecordingImageTransport implements ImageProviderTransport
{
    public array $requests = [];

    public function __construct(private array $responses) {}

    public function request(string $method, string $endpoint, array $headers, ?array $body = null): array
    {
        $this->requests[] = [$method, $endpoint, $headers, $body];
        $value = array_shift($this->responses);
        if ($value instanceof \Throwable) {
            throw $value;
        }if (! is_array($value)) {
            throw new RuntimeException('Unexpected synthetic call');
        }

        return $value;
    }
}
final class TestSubmissionLedger implements SubmissionLedger
{
    private array $claims = [];

    private array $scopes = [];

    private array $results = [];

    public bool $failFinish = false;

    public function claim(string $attemptId, string $fingerprint, string $providerScope): bool
    {
        if (isset($this->claims[$attemptId])) {
            return false;
        }$this->claims[$attemptId] = $fingerprint;
        $this->scopes[$attemptId] = $providerScope;

        return true;
    }

    public function finish(string $attemptId, array $result): void
    {
        if ($this->failFinish) {
            throw new RuntimeException('synthetic ledger failure');
        }$this->results[$attemptId] = $result;
    }

    public function result(string $attemptId, string $fingerprint): ?array
    {
        return ($this->claims[$attemptId] ?? null) === $fingerprint ? ($this->results[$attemptId] ?? null) : null;
    }

    public function hasAcceptedTask(string $taskId, string $providerScope): bool
    {
        foreach ($this->results as $attemptId => $result) {
            if (($this->scopes[$attemptId] ?? null) === $providerScope && ($result['state'] ?? null) === 'accepted' && ($result['task_id'] ?? null) === $taskId) {
                return true;
            }
        }

        return false;
    }
}
