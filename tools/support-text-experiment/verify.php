<?php

declare(strict_types=1);

use App\Services\SupportChat\ExperimentalTextClassifier as Classifier;

require_once __DIR__.'/../../services/backend/app/Services/SupportChat/ExperimentalTextClassifier.php';

// A standalone, fixed-fixture CLI. No bootstrap, DB, API, scheduler or arbitrary input.
if (PHP_SAPI !== 'cli' || $argc !== 1) {
    fwrite(STDERR,"Synthetic-only CLI; no parameters or external inputs.\n");
    exit(1);
}
ini_set('memory_limit','64M');
set_time_limit(10);
$start=hrtime(true);
function verify(bool $condition,string $message): void
{
    if (! $condition) { throw new RuntimeException($message); }
}
function fixedFile(string $name,string $sha): string
{
    $path=__DIR__.'/'.$name;
    if (is_link($path) || ! is_file($path) || filesize($path)>Classifier::MAX_ARTIFACT_BYTES) {
        throw new RuntimeException('Invalid fixed synthetic file');
    }
    $bytes=file_get_contents($path,false,null,0,Classifier::MAX_ARTIFACT_BYTES+1);
    verify(is_string($bytes) && strlen($bytes)<=Classifier::MAX_ARTIFACT_BYTES && hash_equals($sha,hash('sha256',$bytes)),'Synthetic file hash differs');
    return $bytes;
}
try {
    $artifact=fixedFile('model-v1.json',Classifier::MODEL_SHA256);
    $classifier=Classifier::fromSyntheticJson($artifact);
    $fixture=json_decode(fixedFile('fixture-v1.json',Classifier::FIXTURE_SHA256),true,16,JSON_THROW_ON_ERROR);
    $parity=json_decode(fixedFile('parity-v1.json','89d63f430743fc5a90d14aade172173098e1f1a5ba9a8574a2a1b19b6f4b81cc'),true,16,JSON_THROW_ON_ERROR);
    verify($fixture['synthetic']===true && $parity['origin']==='synthetic-only','Synthetic marker differs');
    $holdout=[];
    foreach ($fixture['records'] as $row) {
        if ($row['partition']==='holdout') {
            verify(!isset($holdout[$row['group']]),'Repeated holdout group');
            $holdout[$row['group']]=$row['text'];
        }
    }
    verify(count($holdout)===40 && count($parity['rows'])===count($holdout),'Holdout coverage differs');
    $compared=0;
    $maxDelta=0.0;
    foreach ($parity['rows'] as $row) {
        verify(isset($holdout[$row['group']]),'Unknown or repeated parity group');
        $actual=$classifier->predictSynthetic($holdout[$row['group']]);
        unset($holdout[$row['group']]);
        verify(count($actual)===2,'Taxonomy shape differs');
        foreach ($row['probabilities'] as $axis=>$models) {
            verify(count($actual[$axis])===5,'Candidate shape differs');
            foreach ($models as $name=>$expected) {
                $observed=$actual[$axis][$name];
                verify(count($observed)===count($expected) && abs(array_sum($observed)-1.0)<1e-10,'Distribution shape differs');
                foreach ($expected as $i=>$value) {
                    $delta=abs($observed[$i]-$value);
                    verify(is_finite($observed[$i]) && $observed[$i]>=0 && $observed[$i]<=1 && $delta<1e-8,'Python/PHP parity differs');
                    $maxDelta=max($maxDelta,$delta);
                    $compared++;
                }
            }
        }
    }
    verify(!$holdout,'Holdout not fully compared');
    $synthetic='ЁЛКА, СТОЛ +7 (000) 000-00-00 fixture@example.test https://example.test/secret www.example.test';
    verify(Classifier::tokens($synthetic)===$parity['normalization_tokens'],'Normalization parity differs');
    verify(count(Classifier::tokens(str_repeat('стол ',100)))===64,'Token cap differs');
    foreach ([str_repeat('а',1025),"\xff"] as $invalid) {
        try {
            $classifier->predictSynthetic($invalid);
            throw new RuntimeException('Invalid text accepted');
        } catch (InvalidArgumentException) {}
    }
    foreach ([$artifact.' ',str_repeat('x',Classifier::MAX_ARTIFACT_BYTES+1)] as $invalid) {
        try {
            Classifier::fromSyntheticJson($invalid);
            throw new LogicException('Invalid artifact accepted');
        } catch (RuntimeException) {}
    }
    printf("F04_SYNTHETIC_PHP_PARITY_PASS groups=%d probabilities=%d max_delta=%.12g elapsed_ms=%.2f peak_bytes=%d\n",
        count($parity['rows']),$compared,$maxDelta,(hrtime(true)-$start)/1e6,memory_get_peak_usage(true));
} catch (Throwable $failure) {
    // No contents, raw input, probabilities, paths or stack traces in diagnostic.
    fwrite(STDERR,"F04_SYNTHETIC_PHP_PARITY_FAIL ".get_class($failure)."\n");
    exit(1);
}
