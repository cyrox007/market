<?php

namespace App\Services\SupportChat;

use Symfony\Component\Process\Process;

/** Fixed F04 corpus only. No application conversation, account or message input. */
class SyntheticExperimentEvaluator
{
    public const FIXTURE = '5e54945e41a1d3e03a2281afe10416351fa08a02fd7c9a30164c8b2ad28064d0';
    public const MODEL = '1d579841e2a09037c5da88984085e75983d5d4702e033678af6d797388b10fef';
    public const REPORT = '3290efb9e668816e142810cdfeeefb0d0a9ba03c0b06f90ee329d58f08a19a06';
    private const TRAIN_CODE = '93f92f875c48e82f541302270691dfbba5ae00907ad41210483b9c130cec4332';
    private const VERIFY_CODE = '15555a8ed2646fffaefd9ce9d83af4562a6c8f3bf1187dc3adae5eff139b922c';
    private const PARITY = '89d63f430743fc5a90d14aade172173098e1f1a5ba9a8574a2a1b19b6f4b81cc';
    public const CANDIDATES = ['nb_word', 'pa_word', 'pa_char', 'logistic_word', 'logistic_char'];
    private const MAX = 262144;

    private function root(): string { return base_path('../../tools/support-text-experiment'); }

    private function read(string $name, string $sha): string
    {
        $path = $this->root().'/'.$name;
        if (is_link($path) || ! is_file($path) || filesize($path) > self::MAX) { throw new \RuntimeException('artifact_unavailable'); }
        $bytes = file_get_contents($path, false, null, 0, self::MAX + 1);
        if (! is_string($bytes) || strlen($bytes) > self::MAX || ! hash_equals($sha, hash('sha256', $bytes))) { throw new \RuntimeException('artifact_invalid'); }
        return $bytes;
    }

    public function fingerprint(string $candidate): string
    {
        if (! in_array($candidate, self::CANDIDATES, true)) { throw new \InvalidArgumentException('candidate_invalid'); }
        $this->read('fixture-v1.json', self::FIXTURE);
        $this->read('model-v1.json', self::MODEL);
        $this->read('report-v1.json', self::REPORT);
        $this->read('train.py',self::TRAIN_CODE);
        $this->read('verify.php',self::VERIFY_CODE);
        $this->read('parity-v1.json',self::PARITY);
        return hash('sha256', implode(':',['synthetic-v1',self::FIXTURE,self::MODEL,self::REPORT,self::TRAIN_CODE,self::VERIFY_CODE,self::PARITY,$candidate]));
    }

    public function evaluate(string $candidate): array
    {
        $fingerprint = $this->fingerprint($candidate);
        $start = hrtime(true);
        // Bounded offline reproducibility and parity. No arbitrary path/arguments and no output capture.
        $runner = new Process(['python3', '-B', '-c', 'import resource,runpy,sys; resource.setrlimit(resource.RLIMIT_AS,(134217728,134217728)); sys.argv=["train.py","--check"]; runpy.run_path("train.py",run_name="__main__")'], $this->root());
        $runner->setTimeout(6)->disableOutput();
        $runner->mustRun();
        $parity = new Process([PHP_BINARY, '-n', 'verify.php'], $this->root());
        $parity->setTimeout(5)->disableOutput();
        $parity->mustRun();
        if ($fingerprint !== $this->fingerprint($candidate)) { throw new \RuntimeException('artifact_changed'); }
        $report = json_decode($this->read('report-v1.json', self::REPORT), true, 16, JSON_THROW_ON_ERROR);
        $metrics = [];
        foreach (['purpose', 'safety'] as $axis) {
            foreach (['baseline'=>'nb_word', 'candidate'=>$candidate] as $variant=>$model) {
                foreach (['guest','buyer'] as $source) {
                    $row = $report['models'][$axis][$model]['holdout'][$source];
                    $metrics[$axis][$variant][$source] = [
                        'n'=>$row['n'], 'precision'=>$row['macro_precision'], 'recall'=>$row['macro_recall'],
                        'classes'=>$row['classes'], 'macro_f1'=>$row['macro_f1'],
                        // Predicted risk is NOT isolation. No real recovery outcome exists.
                        'ordinary_predicted_risk'=>$row['ordinary_predicted_risk'] ?? null,
                        'actual_false_isolation'=>null, 'actual_restored_fraction'=>null,
                    ];
                }
            }
        }
        return ['origin'=>'synthetic-only', 'fingerprint'=>$fingerprint,'model'=>self::MODEL,'fixture'=>self::FIXTURE,'report'=>self::REPORT,
            'candidate'=>$candidate,'metrics'=>$metrics,'duration_ms'=>min(12000,(int)((hrtime(true)-$start)/1e6)), 'limits'=>['training_timeout_seconds'=>6,'parity_timeout_seconds'=>5,'python_address_space_bytes'=>134217728,'php_parity_memory_bytes'=>67108864], 'real_quality'=>null];
    }
}
