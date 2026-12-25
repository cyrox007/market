<?php
// This fixture intentionally performs DDL only on a fresh isolated CI database.
require __DIR__.'/../../vendor/autoload.php';
$app=require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\Settings\ContactSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function checkLegal(bool $ok,string $label): void { if (!$ok) { throw new RuntimeException($label); } }
$connection=DB::connection();
checkLegal(getenv('CI')==='true'&&app()->environment('testing')&&$connection->getDriverName()==='mysql'
    &&$connection->getConfig('host')==='127.0.0.1'&&in_array($connection->getDatabaseName(),['activity_audit_ci','legal_settings_ci'],true)
    &&(string)DB::selectOne('SELECT DATABASE() AS db')->db===$connection->getDatabaseName(), 'Isolated CI database required');
checkLegal(ContactSettings::count()===0,'Fresh, empty contact settings required');
$row=ContactSettings::getInstance();
$row->update(['company_name'=>'SYNTHETIC-CI','address'=>'SYNTHETIC-ADDRESS','phones'=>[],
    'emails'=>['legacy@example.test'],'working_hours'=>[['day'=>'FIXTURE','hours'=>'10–17']]]);
$legacy=$row->fresh()->only(['company_name','address','phones','emails','working_hours']);
$migration=require database_path('migrations/2026_12_25_110000_extend_contact_settings_organization.php');
$migration->down();
checkLegal(!Schema::hasColumn('contact_settings','organization_full_name'),'Rollback did not remove new column');
checkLegal($row->fresh()->only(array_keys($legacy))===$legacy,'Rollback modified legacy contact data');
$migration->up();
checkLegal($row->fresh()->only(array_keys($legacy))===$legacy,'Migration overwrite of legacy data');
checkLegal($row->fresh()->organization_full_name===ContactSettings::PUBLISHED_SELLER['organization_full_name'],'Approved snapshot was not populated');
checkLegal($row->fresh()->organization_postal_address===null,'Unknown address populated');
// Only the synthetic row created above is removed; the schema stays current for additional CI tests.
$row->delete();
echo "LEGAL_SETTINGS_MYSQL_MIGRATION_PASS\n";
