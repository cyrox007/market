<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = DB::connection();
if (getenv('N06_R02_LOCK_PROFILE') !== '1' || !$app->environment('testing')
    || $db->getDriverName() !== 'mysql' || $db->getDatabaseName() !== 'activity_audit_ci'
    || $db->getConfig('host') !== '127.0.0.1' || DB::table('cache_locks')->exists()) {
    throw new RuntimeException('N06-R02: требуется отдельная пустая MySQL CI cache_locks.');
}
$migration = require database_path('migrations/2026_12_22_150200_index_cache_lock_expiration.php');
$index = 'cache_locks_expiration_idx';
$indexed = true;
$emit = static fn (array $row) => print(json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL);
$cutoff = time();
$signature = static fn (): array => (array) DB::selectOne("SELECT COUNT(*) AS n, SUM(CRC32(CONCAT_WS('|', `key`, owner, expiration))) AS fingerprint FROM cache_locks");
$handlers = static fn (): array => array_column(DB::select("SHOW SESSION STATUS LIKE 'Handler_read%'"), 'Value', 'Variable_name');
$measure = static function (Closure $operation) use ($handlers): array {
    $before = $handlers();
    DB::beginTransaction();
    try {
        $started = hrtime(true);
        $result = $operation();
        $elapsed = (hrtime(true)-$started)/1e6;
        $after = $handlers();
        $delta = [];
        foreach ($before as $key => $value) $delta[$key] = (int)($after[$key] ?? $value)-(int)$value;
        return ['ms'=>$elapsed, 'affected'=>$result, 'handler_reads'=>$delta];
    } finally {
        DB::rollBack();
    }
};
$aggregate = static function (array $samples): array {
    $times = array_column($samples,'ms'); sort($times,SORT_NUMERIC); $n=count($times);
    return ['n'=>$n,'p50_ms'=>($times[intdiv($n-1,2)]+$times[intdiv($n,2)])/2,
        'p95_ms'=>$times[(int)ceil(.95*$n)-1], 'min_ms'=>min($times), 'max_ms'=>max($times)];
};
$setIndex = static function(bool $wanted, int $size) use (&$indexed,$migration,$signature,$emit,$index): void {
    if($wanted===$indexed)return;
    $before=$signature();
    $started=hrtime(true);
    if($wanted)$migration->up();else$migration->down();
    $elapsed=(hrtime(true)-$started)/1e6;
    if($signature()!==$before)throw new RuntimeException('Миграция изменила строки cache_locks.');
    $exists=DB::selectOne("SHOW INDEX FROM cache_locks WHERE Key_name = 'cache_locks_expiration_idx'")!==null;
    if($exists!==$wanted)throw new RuntimeException('Неверное состояние индекса.');
    $indexed=$wanted;
    $emit(['kind'=>'migration','size'=>$size,'up'=>$wanted,'ms'=>$elapsed,'rows_preserved'=>$before['n']]);
};
foreach ([100000,500000] as $size) {
    $setIndex(false,0);
    $prefix='n06-r02-synthetic-'.$size.':';
    for($offset=0;$offset<$size;$offset+=500){
        $locks=[];
        for($n=$offset;$n<min($size,$offset+500);$n++){
            $locks[]=['key'=>$prefix.$n,'owner'=>'synthetic','expiration'=>$n%100===0?$cutoff-3600:$cutoff+3600];
        }
        DB::table('cache_locks')->insert($locks);
    }
    $original=$signature();
    if((int)$original['n']!==$size)throw new RuntimeException('Неверный размер фикстуры.');
    try{
        // Стоимость записи при физическом наличии/отсутствии индекса.
        // Один и тот же набор исходных строк, DDL вне замера, rollback batch.
        $writes=['no_index'=>[],'indexed'=>[]];
        if($size===100000){
            for($i=0;$i<10;$i++){
                foreach($i%2===0?[false,true]:[true,false] as $on){
                    $setIndex($on,$size);
                    $result=$measure(function()use($i,$prefix,$cutoff):int{
                        for($n=0;$n<100;$n++){
                            DB::table('cache_locks')->insert(['key'=>$prefix.'write-'.$i.'-'.$n,'owner'=>'synthetic','expiration'=>$cutoff+3600]);
                        }
                        return 100;
                    });
                    $name=$on?'indexed':'no_index';
                    $writes[$name][]=$result;
                    $emit(['kind'=>'write_sample','size'=>$size,'variant'=>$name,'round'=>$i,'metrics'=>$result]);
                }
            }
            foreach($writes as $variant=>$samples)$emit(['kind'=>'write_summary','size'=>$size,'variant'=>$variant,'metrics'=>$aggregate($samples)]);
        }
        $setIndex(true,$size);
        // Для чередующихся замеров штатного DELETE индекс физически одинаков
        // во всех вариантах; выключаем только возможность выбора плана.
        DB::statement("ALTER TABLE cache_locks ALTER INDEX $index INVISIBLE");
        try{
            foreach(['empty'=>$cutoff-7200,'one_percent'=>$cutoff] as $scenario=>$threshold){
                $results=['old_plan'=>[],'indexed_plan'=>[]];
                $expected=$scenario==='empty'?0:intdiv($size,100);
                foreach([false,true] as $on){
                    DB::statement("SET SESSION optimizer_switch='use_invisible_indexes=".($on?'on':'off')."'");
                    $plan = DB::select('EXPLAIN DELETE FROM cache_locks WHERE expiration <= ?',[$threshold]);
                    $chosen = array_column($plan,'key');
                    // План и фактические операции читаем из артефакта: при пустом диапазоне optimizer вправе сообщить Impossible WHERE.
                    $emit(['kind'=>'plan','size'=>$size,'scenario'=>$scenario,'variant'=>$on?'indexed_plan':'old_plan',
                        'delete_explain'=>$plan,'chosen_index'=>$chosen,
                        'predicate_analyze'=>DB::select('EXPLAIN ANALYZE SELECT `key` FROM cache_locks WHERE expiration <= ?',[$threshold])]);
                    $warm=$measure(fn()=>DB::table('cache_locks')->where('expiration','<=',$threshold)->delete());
                    if($warm['affected']!==$expected)throw new RuntimeException('Неверное число истёкших строк.');
                }
                for($i=0;$i<10;$i++){
                    foreach($i%2===0?[false,true]:[true,false] as $on){
                        DB::statement("SET SESSION optimizer_switch='use_invisible_indexes=".($on?'on':'off')."'");
                        $result=$measure(fn()=>DB::table('cache_locks')->where('expiration','<=',$threshold)->delete());
                        if($result['affected']!==$expected)throw new RuntimeException('Индекс изменил множество удалений.');
                        $name=$on?'indexed_plan':'old_plan';
                        $results[$name][]=$result;
                        $emit(['kind'=>'prune_sample','size'=>$size,'scenario'=>$scenario,'variant'=>$name,'round'=>$i,'metrics'=>$result]);
                    }
                }
                foreach($results as $name=>$samples)$emit(['kind'=>'prune_summary','size'=>$size,'scenario'=>$scenario,'variant'=>$name,'metrics'=>$aggregate($samples)]);
            }
        }finally{
            DB::statement("SET SESSION optimizer_switch='use_invisible_indexes=off'");
            DB::statement("ALTER TABLE cache_locks ALTER INDEX $index VISIBLE");
        }
        $setIndex(false,$size);
        $setIndex(true,$size);
        if($signature()!==$original)throw new RuntimeException('Профиль изменил исходные данные lock.');
    }finally{
        // Это искусственные строки выделенного стенда, не захваченные
        // ShouldBeUnique/worker lock: ни одного действующего lock не сбрасываем.
        DB::table('cache_locks')->where('key','like',$prefix.'%')->delete();
        $setIndex(true,0);
    }
}
echo "N06_R02_LOCK_INDEX_PASS\n";
