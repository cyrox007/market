<?php
namespace App\Filament\Resources\SupportConversations\Pages;
use App\Filament\Resources\SupportConversations\SupportConversationResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
final class ListConversations extends ListRecords {
    protected static string $resource = SupportConversationResource::class;
    public function getTabs(): array
    {
        $tabs=[]; $counts=SupportConversationResource::queueCounts();
        foreach(SupportConversationResource::queueTabs() as $key=>$label) {
            $tabs[$key]=Tab::make($label)->badge($counts[$key])->modifyQueryUsing(fn ($query) => $query->queue($key));
        }
        return $tabs;
    }
    public function getDefaultActiveTab(): string|int|null { return 'inbox'; }
    public function getTitle(): string { return 'Обращения покупателей'; }
}
