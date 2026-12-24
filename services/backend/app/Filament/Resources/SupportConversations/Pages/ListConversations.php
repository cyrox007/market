<?php
namespace App\Filament\Resources\SupportConversations\Pages;
use App\Filament\Resources\SupportConversations\SupportConversationResource;
use Filament\Resources\Pages\ListRecords;
final class ListConversations extends ListRecords {
    protected static string $resource = SupportConversationResource::class;
    public function getTitle(): string { return 'Обращения покупателей'; }
}
