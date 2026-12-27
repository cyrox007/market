<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\CancellationRequests\CancellationRequestResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\PrivatePriceLinks\PrivatePriceLinkResource;
use App\Filament\Resources\RefundTasks\RefundTaskResource;
use App\Filament\Resources\SupportConversations\SupportConversationResource;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class OrderNavigationIconsTest extends TestCase
{
    public function test_order_menu_renders_distinct_icons_without_placeholder_dots(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $this->withoutVite();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $manager = User::factory()->create();
        $manager->assignRole(Role::findOrCreate('manager', 'web'));
        foreach (['viewAny orders', 'view orders', 'viewAny support_conversations', 'view support_conversations', 'update private_price_links'] as $permission) {
            $manager->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($manager, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));

        $html = $this->get(OrderResource::getUrl('index', panel: 'admin_sv'))->assertOk()->getContent();
        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $doc->loadHTML('<?xml encoding="UTF-8">'.$html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($doc);
        // Only actual top-level links, not group headers, nested-group borders or badges.
        $siblings = $xpath->query("//ul[contains(concat(' ',normalize-space(@class),' '),' fi-sidebar-group-items ')]/li[contains(concat(' ',normalize-space(@class),' '),' fi-sidebar-item ')]/a");
        $missing = [];
        foreach ($siblings as $anchor) {
            $fallback = $xpath->query("./*[contains(concat(' ',normalize-space(@class),' '),' fi-sidebar-item-grouped-border ')]", $anchor);
            $svg = $xpath->query("./*[local-name()='svg' and contains(concat(' ',normalize-space(@class),' '),' fi-sidebar-item-icon ')]", $anchor);
            if ($fallback->length && !$svg->length) {
                $missing[] = trim($xpath->query("./span[contains(concat(' ',normalize-space(@class),' '),' fi-sidebar-item-label ')]", $anchor)->item(0)?->textContent ?? '');
            }
        }
        $this->assertSame([], $missing, 'Неожиданные заглушки на видимых пунктах меню менеджера');
        foreach ([
            SupportConversationResource::class => Heroicon::OutlinedChatBubbleLeftRight,
            CancellationRequestResource::class => Heroicon::OutlinedDocumentMinus,
            RefundTaskResource::class => Heroicon::OutlinedArrowUturnLeft,
            PrivatePriceLinkResource::class => Heroicon::OutlinedLink,
        ] as $resource => $icon) {
            $label = $resource::getNavigationLabel();
            $items = $xpath->query("//li[contains(concat(' ',normalize-space(@class),' '),' fi-sidebar-item ')][a/span[normalize-space(.)='$label']]");
            $this->assertSame(1, $items->length, $label);
            $item = $items->item(0);
            $this->assertSame(1, $xpath->query("./a/*[local-name()='svg' and contains(concat(' ',normalize-space(@class),' '),' fi-sidebar-item-icon ')]", $item)->length, $label);
            $this->assertSame(0, $xpath->query("./a/*[contains(concat(' ',normalize-space(@class),' '),' fi-sidebar-item-grouped-border ')]", $item)->length, $label);
            $this->assertSame($resource::getUrl('index', panel: 'admin_sv'), $xpath->query('./a', $item)->item(0)->getAttribute('href'));
            $this->assertSame($icon, $resource::getNavigationIcon());
            $this->assertSame($resource === PrivatePriceLinkResource::class ? 'Продажи' : 'Заказы', $resource::getNavigationGroup());
        }
    }
}
