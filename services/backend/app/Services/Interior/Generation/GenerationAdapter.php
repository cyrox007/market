<?php

namespace App\Services\Interior\Generation;

/** Provider-agnostic candidate contract; accepted task != generated result. */
interface GenerationAdapter
{
    /** @return array{state:string,task_id?:string,request_id?:string} */
    public function submit(string $attemptId, GenerationImage $room, GenerationImage $product): array;

    public function poll(string $taskId): GenerationPoll;
}
