<?php

namespace App\Services\Interior\Generation;

/** A future durable implementation MUST atomically claim once before any billable POST. Not wired in AI-03. */
interface SubmissionLedger
{
    public function claim(string $attemptId, string $fingerprint, string $providerScope): bool;

    /** @param array{state:string,task_id?:string,request_id?:string} $result */
    public function finish(string $attemptId, array $result): void;

    /** Return only exact fingerprint's saved outcome, or null if uncertain/in flight; never claim it again. */
    public function result(string $attemptId, string $fingerprint): ?array;

    /** Poll only a durably accepted task from the same provider workspace/credential profile. */
    public function hasAcceptedTask(string $taskId, string $providerScope): bool;
}
