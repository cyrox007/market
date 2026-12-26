<?php

namespace App\Services\SupportChat;

use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Models\SupportModerationAction;
use App\Models\User;
use App\Services\StaffNotifications\StaffNotifications;
use App\Services\StaffNotifications\SupportMessageEvent;
use App\Services\StaffNotifications\SupportNewEvent;
use App\Services\StaffNotifications\SupportReviewEvent;
use App\Services\StaffNotifications\SupportReviewOverdueEvent;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Маршрут обработки независим от состояния переписки. Все переходы под блокировкой обращения. */
final class ModerationRouting
{
    public function __construct(private StaffNotifications $staff) {}

    /** @param array{score:int,reasons:array} $risk */
    public function customerMessage(SupportConversation $row, SupportMessage $message, array $risk, bool $isNew): void
    {
        $current = $row->moderation_state ?? SupportConversation::MODERATION_NORMAL;
        if ($current === SupportConversation::MODERATION_REVIEW) { return; }
        // Не считать жалобу или упоминание мошенничества подтверждением нарушения.
        if ($risk['score'] >= 45) {
            $this->enterReview($row, null,$risk['reasons']);
            return;
        }
        if ($current === SupportConversation::MODERATION_NORMAL && ($risk['score'] >= 20 || in_array('classifier_unavailable',$risk['reasons'],true))) {
            $row->update(['moderation_state'=>SupportConversation::MODERATION_WARNING,'review_required'=>true,'moderation_reason_codes'=>$risk['reasons']]);
            $this->audit($row, null, 'warning',0,$risk['reasons']);
        }
        $this->event($row, $isNew ? SupportNewEvent::CODE : SupportMessageEvent::CODE, (string)$message->id);
    }

    public function requestReview(int $id, User $actor): void
    {
        DB::transaction(function () use ($id,$actor): void {
            $row = SupportConversation::query()->lockForUpdate()->findOrFail($id);
            Gate::forUser($actor->fresh())->authorize('moderate',$row);
            if ($row->purged_at || $row->state === 'closed' || $row->moderation_state === SupportConversation::MODERATION_QUARANTINE) {
                throw ValidationException::withMessages(['state'=>'Недоступный переход в проверку.']);
            }
            $this->enterReview($row,$actor,['manual_review']);
        },3);
    }

    private function enterReview(SupportConversation $row, ?User $actor,array $reasons): void
    {
        if ($row->moderation_state === SupportConversation::MODERATION_REVIEW) { return; }
        $row->update(['moderation_state'=>SupportConversation::MODERATION_REVIEW,'review_required'=>true,
            'moderation_generation'=>(int)$row->moderation_generation+1,'moderation_reason_codes'=>$reasons,'review_started_at'=>now(),'review_escalated_at'=>null]);
        $this->audit($row,$actor,'review',0,$reasons);
        $this->event($row,SupportReviewEvent::CODE,$this->cycle($row));
    }

    /** Вызывается только после сохранения уполномоченной метки SpamClassifier в той же транзакции. */
    public function applyLabel(SupportConversation $row, User $actor, bool $spam, int $labelVersion, bool $newLabel, CarbonInterface $decisionAt): void
    {
        if ($row->purged_at) {
            if ($newLabel) { $this->audit($row,$actor,$spam?'spam':'not_spam',$labelVersion); }
            return;
        }
        if ($spam && $row->moderation_state !== SupportConversation::MODERATION_QUARANTINE) {
            $generation = (int)$row->moderation_generation + ($row->moderation_state === SupportConversation::MODERATION_REVIEW ? 0 : 1);
            $reasons=array_values(array_unique([...($row->moderation_reason_codes ?? []),'manual_spam']));
            $row->update(['moderation_state'=>SupportConversation::MODERATION_QUARANTINE,'moderation_generation'=>$generation,
                'review_required'=>false,'moderation_reason_codes'=>$reasons,'spam_at'=>$decisionAt,'review_started_at'=>null,'review_escalated_at'=>null]);
            $this->audit($row,$actor,'spam',$labelVersion,$reasons);
            return;
        }
        if (! $spam && $row->moderation_state !== SupportConversation::MODERATION_NORMAL) {
            $restricted = $row->isRestricted();
            $previousReasons=$row->moderation_reason_codes;
            $row->update(['moderation_state'=>SupportConversation::MODERATION_NORMAL,'review_required'=>false,
                'spam_at'=>null,'moderation_reason_codes'=>null,'review_started_at'=>null,'review_escalated_at'=>null,'previous_state'=>null]);
            $this->audit($row,$actor,'not_spam',$labelVersion,$previousReasons ?? []);
            // Закрытый диалог остается закрытым. Перенос в обычную очередь — один факт.
            if ($restricted && in_array($row->state,['new','in_progress'],true)) {
                $this->event($row,SupportNewEvent::CODE,'restored-'.$this->cycle($row));
            }
            return;
        }
        if ($newLabel) { $this->audit($row,$actor,$spam?'spam':'not_spam',$labelVersion); }
    }

    public function reviewDeadlineMinutes(): int { return max(1,min(1440,(int) config('support_chat.review_sla_minutes',20))); }

    /** Единичное повторяемое служебное уведомление при просрочке текущего цикла. */
    public function escalateOverdue(int $limit = 100): int
    {
        $cutoff = now()->subMinutes($this->reviewDeadlineMinutes());
        $ids=SupportConversation::query()->queue('review')->whereNull('review_escalated_at')->where('review_started_at','<=',$cutoff)
            ->orderBy('review_started_at')->orderBy('id')->limit(max(1,min(200,$limit)))->pluck('id');
        $count=0;
        foreach ($ids as $id) {
            $count += DB::transaction(function () use ($id,$cutoff): int {
                $row=SupportConversation::query()->lockForUpdate()->find($id);
                if (! $row || $row->moderation_state !== SupportConversation::MODERATION_REVIEW || $row->purged_at || $row->review_escalated_at || ! $row->review_started_at || $row->review_started_at->gt($cutoff)) { return 0; }
                $row->update(['review_escalated_at'=>now()]);
                $this->audit($row,null,'review_overdue');
                $this->event($row,SupportReviewOverdueEvent::CODE,$this->cycle($row));
                return 1;
            },3);
        }
        return $count;
    }

    private function cycle(SupportConversation $row): string { return $row->id.'-'.$row->moderation_generation; }

    private function event(SupportConversation $row,string $type,string $subject): void
    {
        $event=$this->staff->register($type,$subject,['conversation_id'=>(int)$row->id,'generation'=>(int)$row->moderation_generation]);
        $this->staff->dispatchAfterCommit((int)$event->id);
    }

    private function audit(SupportConversation $row,?User $actor,string $action,int $version=0,array $reasons=[]): void
    {
        SupportModerationAction::create(['conversation_id'=>$row->id,'actor_id'=>$actor?->id,'action'=>$action,'label_version'=>$version,'reason_codes'=>$reasons ?: null]);
    }
}
