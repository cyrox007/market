<?php

namespace App\Filament\Resources\SupportConversations\Pages;

use App\Filament\Resources\SupportConversations\SupportConversationResource;
use App\Models\SupportConversation;
use App\Services\SupportChat\Conversations;
use App\Services\SupportChat\SpamClassifier;
use App\Services\SupportChat\ModerationRouting;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;

final class ViewConversation extends ViewRecord
{
    protected static string $resource = SupportConversationResource::class;
    protected string $view = 'filament.support.conversation';
    public string $body = '';
    public string $datasetPurpose = '';
    public string $datasetSafety = '';
    public string $datasetReason = '';
    #[Locked] public int $datasetRevision = 0;
    #[Locked] public int $datasetMessage = 0;
    #[Locked] public string $nonce = '';
    #[Locked] public ?int $before = null;
    public function mount(int|string $record): void
    {
        parent::mount($record);
        $this->nonce = (string) Str::uuid();
        $this->reloadDataset();
    }
    private function current(): SupportConversation
    {
        $row = SupportConversation::findOrFail($this->getRecord()->getKey());
        Gate::authorize('view', $row);
        return $row;
    }
    public function contactDetails(): array
    {
        $row = $this->current();
        if ($row->owner_id !== null) {
            $owner = $row->owner()->first(['id','name','email','email_verified_at','phone']);
            if ($owner) return ['type'=>'Покупатель','name'=>$owner->name,'email'=>$owner->email,
                'email_verified'=>$owner->email_verified_at !== null,'phone'=>$owner->phone,'account_id'=>$owner->id];
        }
        $guest = $row->guest_contact ?? [];
        return ['type'=>$row->customerType(),'name'=>implode(' ', array_filter([$guest['last_name'] ?? null, $guest['first_name'] ?? null, $guest['patronymic'] ?? null])),
            'email'=>$guest['email'] ?? null,'email_verified'=>false,'phone'=>null,'account_id'=>null];
    }
    public function queueContext(): array
    {
        $row=$this->current();
        return ['active'=>$row->queueName(),'tabs'=>SupportConversationResource::queueTabs(),'counts'=>SupportConversationResource::queueCounts(),
            'rows'=>SupportConversationResource::getEloquentQuery()->queue($row->queueName())
                ->with(['owner:id,name','lastCustomerMessage:id,body'])->latest('last_message_at')->latest('id')->limit(20)->get()];
    }
    public function riskReasons(): array
    {
        $row=$this->current();
        if ($row->moderation_reason_codes) { return array_map(fn($reason)=>\App\Models\SupportMessage::reasonLabel($reason),$row->moderation_reason_codes); }
        $messages=$row->messages()->where('author','customer')->latest('id')->limit(20)->get(['risk_reasons']);
        return $messages->flatMap(fn ($message)=>$message->risk_reasons ?? [])->unique()->map(fn($reason)=>\App\Models\SupportMessage::reasonLabel($reason))->values()->all();
    }
    public function behaviorObservation(): ?array
    {
        if (! config('support_chat.behavior_shadow_enabled', false)) { return null; }
        return app(\App\Services\SupportChat\BehaviorObservation::class)->moderatorSummary($this->current(), auth()->user());
    }
    public function datasetSummary(): ?array
    {
        $dataset = app(\App\Services\SupportChat\TrainingDataset::class);
        return $dataset->enabled() ? $dataset->summary($this->current(), auth()->user()) : null;
    }

    public function reloadDataset(): void
    {
        $this->latest(); // Reopen the current thread before binding a new annotation context.
        if ($sample = $this->datasetSummary()) {
            $this->datasetPurpose = $sample['purpose'];
            $this->datasetSafety = $sample['safety'];
            $this->datasetReason = $sample['reason'];
            $this->datasetRevision = $sample['revision'];
            $this->datasetMessage = $sample['message'];
        }
    }

    public function saveDataset(): void
    {
        if ($this->before) {
            $this->addError('dataset', 'Обновите метки и последние сообщения.');
            return;
        }
        app(\App\Services\SupportChat\TrainingDataset::class)->label($this->current()->id, auth()->user(),
            $this->datasetPurpose, $this->datasetSafety, $this->datasetReason, $this->datasetRevision, $this->datasetMessage);
        $this->reloadDataset();
    }

    public function moderationHistory(): array
    {
        $row = $this->current();
        $showDataset = $this->datasetSummary() !== null;
        return $row->moderationActions()->when(! $showDataset, fn ($query) => $query->where('action', '!=', 'dataset_label'))
            ->latest('id')->limit(25)->get()->all();
    }
    public function reviewDeadline(): ?\Illuminate\Support\Carbon
    {
        return $this->current()->review_started_at?->copy()->addMinutes(app(ModerationRouting::class)->reviewDeadlineMinutes());
    }
    public function requestReview(): void { app(ModerationRouting::class)->requestReview($this->current()->id,auth()->user()); $this->refreshMessages(); }
    public function messages(): array
    {
        return $this->current()->messages()->when($this->before, fn ($q) => $q->where('id', '<', $this->before))->latest('id')->limit(50)->get()->reverse()->values()->all();
    }
    public function refreshMessages(): void
    {
        $row = $this->current();
        $this->record = $row;
        if (!$this->before && !$row->isRestricted()) app(Conversations::class)->markManagerRead($row->id, auth()->user(), (int) $row->last_customer_id);
    }
    public function more(): void {
        $current = $this->messages();
        if (!$current) return;
        $next = (int) $current[0]->id;
        if ($this->current()->messages()->where('id', '<', $next)->exists()) $this->before = $next;
    }
    public function latest(): void { $this->before = null; $this->refreshMessages(); }
    public function reply(): void
    {
        $this->validate(['body' => 'required|string|min:1|max:2000']);
        $text = trim($this->body);
        if (!$text) { $this->addError('body', 'Введите сообщение.'); return; }
        app(Conversations::class)->managerMessage($this->current()->id, auth()->user(), $text, $this->nonce);
        $this->body = ''; $this->nonce = (string) Str::uuid(); $this->latest();
    }
    public function take(): void { app(Conversations::class)->managerState($this->current()->id, auth()->user(), 'in_progress'); $this->refreshMessages(); }
    public function close(): void { app(Conversations::class)->managerState($this->current()->id, auth()->user(), 'closed'); $this->refreshMessages(); }
    public function spam(): void { app(SpamClassifier::class)->label($this->current()->id, auth()->user(), true); $this->refreshMessages(); }
    public function notSpam(): void { app(SpamClassifier::class)->label($this->current()->id, auth()->user(), false); $this->refreshMessages(); }
    public function canWork(): bool
    {
        $row = $this->current();
        if (! Gate::allows('update', $row) || ! in_array($row->state, ['new','in_progress'], true)) { return false; }
        if ($row->assigned_to === null || (int) $row->assigned_to === (int) auth()->id()) { return true; }
        $assigned = \App\Models\User::find($row->assigned_to);
        return ! $assigned || Gate::forUser($assigned)->denies('update', $row);
    }
    public function getTitle(): string { return 'Обращение №'.$this->getRecord()->getKey(); }
    protected function getHeaderActions(): array { return []; }
}
