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
if (($argv[1]??null)==='--singleton-worker') {
    $settings=ContactSettings::getInstance();
    checkLegal((int)$settings->id===1,'Worker did not resolve singleton ID 1');
    echo "LEGAL_SINGLETON_WORKER_PASS\n";
    exit(0);
}
checkLegal(count($argv)===1,'Unexpected fixture arguments');
checkLegal(ContactSettings::count()===0,'Fresh, empty contact settings required');
DB::table('contact_settings')->insert(['id'=>42,'company_name'=>'SYNTHETIC-SEQUENCE','created_at'=>now(),'updated_at'=>now()]);
DB::table('contact_settings')->where('id',42)->delete();
// Two independent processes race to create the missing singleton after AUTO_INCREMENT advanced.
$workers=[];
for ($i=0;$i<2;$i++) {
    $worker=new \Symfony\Component\Process\Process([PHP_BINARY,__FILE__,'--singleton-worker']);
    $worker->setTimeout(12); $worker->start(); $workers[]=$worker;
}
foreach ($workers as $worker) {
    checkLegal($worker->wait()===0&&str_contains($worker->getOutput(),'LEGAL_SINGLETON_WORKER_PASS'),'Concurrent singleton worker failed');
}
checkLegal(ContactSettings::count()===1&&ContactSettings::find(1)!==null,'Multiple or wrong singleton rows created');
echo "LEGAL_SETTINGS_SINGLETON_CONCURRENCY_PASS\n";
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

// Real document migration rollback and reapply: a legacy-only synthetic record
// survives, with no fabricated approval date/version. No public activation.
$documents=require database_path('migrations/2026_12_25_120000_extend_site_document_revisions.php');
checkLegal(DB::table('legal_document_acceptances')->count()===0&&DB::table('site_documents')->whereNotNull('published_at')->count()===0,'Fresh legal evidence tables required');
$documents->down();
checkLegal(!Schema::hasTable('legal_document_acceptances')&&!Schema::hasColumn('site_documents','revision'),'Document schema did not rollback');
$category=DB::table('document_categories')->insertGetId(['title'=>'SYNTHETIC-CI-CATEGORY','created_at'=>now(),'updated_at'=>now()]);
$document=DB::table('site_documents')->insertGetId(['document_category_id'=>$category,'title'=>'SYNTHETIC-CI-LEGACY','is_published'=>true,'created_at'=>now(),'updated_at'=>now()]);
$documents->up();
$legacyDocument=DB::table('site_documents')->where('id',$document)->first();
checkLegal($legacyDocument->title==='SYNTHETIC-CI-LEGACY'&&(bool)$legacyDocument->is_published&&(bool)$legacyDocument->sealed,'Legacy publication changed');
checkLegal($legacyDocument->current_key==='document:'.$document&&$legacyDocument->revision===null&&$legacyDocument->published_at===null,'Fabricated legal version or date');
$documents->down(); $documents->up();
checkLegal(DB::table('site_documents')->where('id',$document)->value('title')==='SYNTHETIC-CI-LEGACY','Second rollback did not preserve legacy row');
DB::table('site_documents')->where('id',$document)->delete();
DB::table('document_categories')->where('id',$category)->delete();
echo "LEGAL_DOCUMENTS_MYSQL_MIGRATION_PASS\n";
