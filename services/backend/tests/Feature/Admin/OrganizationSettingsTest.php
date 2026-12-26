<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\ContactSettingsPage;
use App\Models\Settings\ContactSettings;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class OrganizationSettingsTest extends TestCase
{
    private function actor(string $role): User
    {
        $user=User::factory()->create(); $user->assignRole(Role::findOrCreate($role,'web'));
        return $user;
    }

    public function test_admin_metadata_and_public_allowlist_do_not_change_legacy_contacts(): void
    {
        Http::preventStrayRequests();
        $settings=ContactSettings::getInstance();
        $settings->update(['phones'=>[['phone'=>'+79000000001','internal_note'=>'PRIVATE-FIXTURE'],['phone'=>'+79000000002']],
            'emails'=>[['email'=>'general@example.test'],['email'=>'claims@example.test']],
            'company_name'=>'STORE-FIXTURE','address'=>'SHOWROOM-FIXTURE']);
        $this->actingAs($this->actor('admin')); Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $page=Livewire::test(ContactSettingsPage::class)->assertSee('Банковские реквизиты')
            ->set('data.phones',[(string)Str::uuid()=>['phone'=>'+79000000001','purpose'=>'orders'],(string)Str::uuid()=>['phone'=>'+79000000002','is_primary'=>true]])
            ->set('data.emails',[(string)Str::uuid()=>['email'=>'general@example.test','is_primary'=>true],(string)Str::uuid()=>['email'=>'claims@example.test','purpose'=>'claims']])
            ->call('save')->assertHasNoFormErrors();
        $settings->refresh();
        $this->assertSame('PRIVATE-FIXTURE',$settings->phones[0]['internal_note']);
        $this->assertSame('+79000000002',$settings->primaryContact('phones'));
        $this->assertSame('+79000000001',$settings->contactForPurpose('phones','orders'));
        $this->assertSame('general@example.test',$settings->primaryContact('emails'));
        $this->assertSame('claims@example.test',$settings->contactForPurpose('emails','claims'));
        $this->getJson('/api/v1/contact')->assertOk()->assertHeader('Cache-Control','no-store, private')
            ->assertJsonPath('contact.primary_phone_e164','+79000000002')
            ->assertJsonPath('contact.primary_email','general@example.test')
            ->assertJsonPath('contact.company_name','STORE-FIXTURE')
            ->assertJsonPath('contact.address','SHOWROOM-FIXTURE')
            ->assertJsonMissingPath('contact.phones.0.internal_note')
            ->assertJsonMissingPath('contact.organization.bank_account')
            ->assertJsonMissingPath('contact.organization_bank_account');
        $this->actingAs($this->actor('manager'));
        $manager=Livewire::test(ContactSettingsPage::class)->assertDontSee('Банковские реквизиты');
        $manager->set('data.organization_full_name','UNAUTHORIZED-FIXTURE')->set('data.phones',[
            (string)Str::uuid()=>['phone'=>'+79000000001','purpose'=>'claims','is_primary'=>true],
            (string)Str::uuid()=>['phone'=>'+79000000002'],
        ])->call('save')->assertHasNoFormErrors();
        $settings->refresh();
        $this->assertSame(ContactSettings::PUBLISHED_SELLER['organization_full_name'],$settings->organization_full_name);
        $this->assertSame('orders',$settings->phones[0]['purpose']);
        $this->assertSame('+79000000002',$settings->primaryContact('phones'));
    }

    public function test_singleton_id_is_fixed_even_after_sequence_has_advanced(): void
    {
        Http::preventStrayRequests();
        // MySQL AUTO_INCREMENT does not roll back. SQLite also advances the
        // sequence after an explicit high ID in this synthetic test transaction.
        \Illuminate\Support\Facades\DB::table('contact_settings')->insert(['id'=>42,'company_name'=>'SYNTHETIC-SEQUENCE','created_at'=>now(),'updated_at'=>now()]);
        \Illuminate\Support\Facades\DB::table('contact_settings')->where('id',42)->delete();
        $settings=ContactSettings::getInstance();
        $this->assertSame(1,$settings->id);
        $settings->update(['phones'=>[],'emails'=>['sequence@example.test']]);
        $this->assertSame(1,ContactSettings::getInstance()->id);
        $this->assertSame(1,ContactSettings::count());
        $this->getJson('/api/v1/contact')->assertOk()->assertJsonPath('contact.phones_configured',true)->assertJsonPath('contact.primary_email','sequence@example.test');
    }

    public function test_noncanonical_rows_require_operator_reconciliation_without_data_loss(): void
    {
        Http::preventStrayRequests();
        \Illuminate\Support\Facades\DB::table('contact_settings')->insert(['id'=>42,'company_name'=>'UNRECONCILED-FIXTURE','created_at'=>now(),'updated_at'=>now()]);
        $this->getJson('/api/v1/contact')->assertStatus(503)->assertJsonPath('code','contact_settings_reconciliation_required')
            ->assertJsonMissingPath('contact');
        $this->assertNull(ContactSettings::find(1));
        $this->assertSame('UNRECONCILED-FIXTURE',ContactSettings::find(42)->company_name);
        $this->assertSame(1,ContactSettings::count());
        $this->actingAs($this->actor('admin')); Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        Livewire::test(ContactSettingsPage::class)->assertStatus(409);
        $category=\App\Models\Page\DocumentCategory::query()->create(['title'=>'SYNTHETIC-CATEGORY','is_published'=>true]);
        $draft=$category->documents()->create(['title'=>'SYNTHETIC-DRAFT','document_kind'=>'offer','body'=>'Учебный текст']);
        try {
            app(\App\Services\Documents\DocumentRevisions::class)->publish($draft,auth()->user());
            $this->fail('Publication with unresolved seller settings was permitted');
        } catch (\Illuminate\Validation\ValidationException) {}
        $this->assertFalse($draft->fresh()->sealed);
        $this->assertFalse($draft->fresh()->is_published);
        // If a canonical row is explicitly present, other rows are ignored, never rewritten.
        \Illuminate\Support\Facades\DB::table('contact_settings')->insert(['id'=>1,'company_name'=>'CANONICAL-FIXTURE','created_at'=>now(),'updated_at'=>now()]);
        $this->getJson('/api/v1/contact')->assertOk()->assertJsonPath('contact.company_name','CANONICAL-FIXTURE');
        $this->assertSame('UNRECONCILED-FIXTURE',ContactSettings::find(42)->company_name);
    }

    public function test_invalid_primary_and_stale_saves_are_rejected(): void
    {
        Http::preventStrayRequests(); $settings=ContactSettings::getInstance();
        $this->actingAs($this->actor('admin')); Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $page=Livewire::test(ContactSettingsPage::class)->set('data.phones',[
            (string)Str::uuid()=>['phone'=>'+79000000001','is_primary'=>true],(string)Str::uuid()=>['phone'=>'+79000000002','is_primary'=>true],
        ])->call('save')->assertHasFormErrors(['phones']);
        $this->assertNull($settings->fresh()->phones);
        $page=Livewire::test(ContactSettingsPage::class)->set('data.organization_inn','1234567890')->call('save')->assertHasFormErrors(['organization_inn']);
        $this->assertSame(ContactSettings::PUBLISHED_SELLER['organization_inn'],$settings->fresh()->organization_inn);
        $one=Livewire::test(ContactSettingsPage::class); $two=Livewire::test(ContactSettingsPage::class);
        $one->set('data.company_name','FIRST-FIXTURE')->call('save')->assertHasNoFormErrors();
        $two->set('data.company_name','STALE-FIXTURE')->call('save')->assertHasErrors(['data']);
        $this->assertSame('FIRST-FIXTURE',$settings->fresh()->company_name);
    }

    public function test_migration_preserves_existing_lists_and_unconfigured_is_distinct_from_empty(): void
    {
        Http::preventStrayRequests();
        $settings=ContactSettings::getInstance();
        $settings->update(['phones'=>[], 'emails'=>['legacy@example.test'], 'working_hours'=>[['day'=>'FIXTURE','hours'=>'10–17']], 'company_name'=>'LEGACY-FIXTURE']);
        $migration=require database_path('migrations/2026_12_25_110000_extend_contact_settings_organization.php');
        // MySQL DDL implicitly commits; the isolated LegalSettingsMysqlMigration fixture
        // performs actual rollback/reapply outside this test transaction on both MySQL profiles.
        if (\Illuminate\Support\Facades\DB::connection()->getDriverName()!=='mysql') { $migration->down(); $migration->up(); }
        $settings->refresh();
        $this->assertSame([], $settings->phones);
        $this->assertSame(['legacy@example.test'],$settings->emails);
        $this->assertSame([['day'=>'FIXTURE','hours'=>'10–17']],$settings->working_hours);
        $this->assertSame('LEGACY-FIXTURE',$settings->company_name);
        $this->assertNull($settings->organization_factual_address);
        $this->assertNull($settings->organization_postal_address);
        $this->getJson('/api/v1/contact')->assertOk()->assertJsonPath('contact.phones_configured',true)->assertJsonPath('contact.primary_phone',null)
            ->assertJsonPath('contact.primary_email','legacy@example.test');
        $settings->update(['phones'=>null,'emails'=>[]]);
        $this->getJson('/api/v1/contact')->assertOk()->assertJsonPath('contact.phones_configured',false)->assertJsonPath('contact.emails_configured',true)
            ->assertJsonPath('contact.primary_email',null);
    }
}
