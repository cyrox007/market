<?php

namespace App\Services\SupportChat;

use App\Jobs\EvaluateSyntheticSupportExperiment;
use App\Models\SupportClassifierState;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

/** F05 registry is independent of F01 legacy (id 1) and F03 split policy (id 2). */
final class SyntheticExperimentRegistry
{
    private const ID = 3;
    public const TRAIN = 'train support_experiments';
    public const SWITCH = 'switch support_experiments';
    private const MAX_HISTORY = 40;
    private const PENDING_SECONDS = 120;

    public function __construct(private readonly SyntheticExperimentEvaluator $evaluator) {}

    public static function enabled(): bool
    {
        return app()->environment(['local','testing']) && config('support_chat.synthetic_experiment_enabled', false) === true;
    }

    public function permitted(?User $actor, string $permission): bool
    {
        if (! self::enabled()) { return false; }
        $actor = $actor?->fresh();
        return $actor && $actor->isStaff() && $actor->can('viewAny service_tools') && $actor->can($permission);
    }

    private function authorize(?User $actor, string $permission): void { abort_unless($this->permitted($actor, $permission), 403); }
    private function reject(string $message): never { throw ValidationException::withMessages(['experiment'=>$message]); }
    private function initial(): array { return ['active'=>null,'previous'=>null,'pending'=>null,'versions'=>[],'history'=>[]]; }

    private function locked(): SupportClassifierState
    {
        SupportClassifierState::query()->insertOrIgnore(['id'=>self::ID,'statistics'=>json_encode($this->initial(),JSON_THROW_ON_ERROR),'version'=>0,'created_at'=>now(),'updated_at'=>now()]);
        return SupportClassifierState::query()->lockForUpdate()->findOrFail(self::ID);
    }

    private function save(SupportClassifierState $row, array $state, string $action, int $actor): void
    {
        $state['history'] = array_slice([...$state['history'], ['action'=>$action,'actor_id'=>$actor,'at'=>now()->toIso8601String()]], -self::MAX_HISTORY);
        $row->update(['statistics'=>$state,'version'=>(int)$row->version+1]);
    }

    public function summary(?User $actor): ?array
    {
        if (! $this->permitted($actor,self::TRAIN) && ! $this->permitted($actor,self::SWITCH)) { return null; }
        $row = SupportClassifierState::find(self::ID);
        $state = $row?->statistics ?? $this->initial();
        $usable = false;
        if ($state['active'] !== null) {
            try { $usable = hash_equals($state['versions'][$state['active']]['fingerprint'], $this->evaluator->fingerprint($state['active'])); }
            catch (\Throwable) { /* no usable model, no change to the live chat */ }
        }
        return ['revision'=>(int)($row?->version ?? 0),'active'=>$state['active'],'previous'=>$state['previous'],
            'usable'=>$usable,'pending'=>$state['pending'] !== null && $state['pending']['expires']>now()->timestamp,
            'versions'=>$state['versions'],'history'=>$state['history']];
    }

    public function request(User $actor, string $candidate, int $revision): void
    {
        $this->authorize($actor,self::TRAIN);
        if (! in_array($candidate,SyntheticExperimentEvaluator::CANDIDATES,true)) { $this->reject('Недопустимый эксперимент.'); }
        DB::transaction(function () use ($actor,$candidate,$revision): void {
            $row = $this->locked(); $state=$row->statistics;
            $this->authorize($actor,self::TRAIN);
            if ((int)$row->version!==$revision || ($state['pending']!==null && $state['pending']['expires']>now()->timestamp)) { $this->reject('Обновите состояние эксперимента.'); }
            // Same database transaction: either both state and one queued job exist or neither does.
            if ((config('queue.connections.database.connection') ?? config('database.default')) !== config('database.default')
                || config('queue.connections.database.driver') !== 'database'
                || Queue::connection('database')->size('support-experiment') !== 0) { $this->reject('Лабораторная очередь недоступна или занята.'); }
            $nonce=$revision+1;
            $state['pending']=['nonce'=>$nonce,'actor'=>$actor->id,'candidate'=>$candidate,'expires'=>now()->timestamp+self::PENDING_SECONDS,'claimed'=>false];
            $this->save($row,$state,'requested',$actor->id);
            Bus::dispatch((new EvaluateSyntheticSupportExperiment($nonce))->onConnection('database')->onQueue('support-experiment')->beforeCommit());
        });
    }

    public function process(int $nonce): void
    {
        if (! self::enabled()) { return; }
        $pending = DB::transaction(function () use ($nonce): ?array {
            $row=$this->locked(); $state=$row->statistics; $pending=$state['pending'];
            if ($pending === null || $pending['nonce']!==$nonce || $pending['claimed']) { return null; }
            $state['pending']['claimed']=true;
            $this->save($row,$state,'running',$pending['actor']);
            return $pending;
        });
        if ($pending===null) { return; }
        $report=null;
        if ($pending['expires']>now()->timestamp && $this->permitted(User::find($pending['actor']),self::TRAIN)) {
            try { $report=$this->evaluator->evaluate($pending['candidate']); }
            catch (\Throwable) { /* sealed failure: no process output or stack trace */ }
        }
        $this->finish($nonce,$report);
    }

    private function finish(int $nonce, ?array $report): void
    {
        DB::transaction(function () use ($nonce,$report): void {
            $row=$this->locked(); $state=$row->statistics; $pending=$state['pending'];
            if ($pending===null || $pending['nonce']!==$nonce) { return; }
            $candidate=$pending['candidate'];
            $success=$report!==null && $pending['expires']>now()->timestamp && $this->permitted(User::find($pending['actor']),self::TRAIN);
            if ($success) {
                // Immutable sealed version; repeated reproducibility run leaves previous metrics unchanged.
                if (isset($state['versions'][$candidate])) { $success=hash_equals($state['versions'][$candidate]['fingerprint'],$report['fingerprint']); }
                else { $state['versions'][$candidate]=$report; }
            }
            $state['pending']=null;
            $this->save($row,$state,$success?'evaluated':'failed',$pending['actor']);
        });
    }

    public function switch(User $actor, ?string $candidate, int $revision, bool $rollback=false): void
    {
        $this->authorize($actor,self::SWITCH);
        DB::transaction(function () use ($actor,$candidate,$revision,$rollback): void {
            $row=$this->locked(); $state=$row->statistics;
            $this->authorize($actor,self::SWITCH);
            if ((int)$row->version!==$revision) { $this->reject('Состояние изменилось. Обновите страницу.'); }
            $target=$rollback?$state['previous']:$candidate;
            if ($target!==null) {
                if (! in_array($target,SyntheticExperimentEvaluator::CANDIDATES,true) || ! isset($state['versions'][$target])) { $this->reject('Версия не прошла проверку.'); }
                try { $valid=hash_equals($state['versions'][$target]['fingerprint'],$this->evaluator->fingerprint($target)); }
                catch (\Throwable) { $valid=false; }
                if (!$valid) { $this->reject('Артефакт недоступен или несовместим.'); }
            }
            if ($target===$state['active']) { return; }
            $state['previous']=$state['active']; $state['active']=$target;
            $this->save($row,$state,$rollback?'rollback':'switch',$actor->id);
        });
    }
}
