<?php

declare(strict_types=1);

namespace App\Services\SupportChat;

/**
 * F04 pure synthetic inference. No Laravel bootstrap, persistence, I/O, queue,
 * network, moderation action or runtime call site. F05 activation is separate.
 */
final class ExperimentalTextClassifier
{
    public const FIXTURE_SHA256 = '5e54945e41a1d3e03a2281afe10416351fa08a02fd7c9a30164c8b2ad28064d0';
    public const MODEL_SHA256 = '1d579841e2a09037c5da88984085e75983d5d4702e033678af6d797388b10fef';
    public const MAX_ARTIFACT_BYTES = 262144;
    public const MAX_TEXT_BYTES = 2048;
    private const WIDTH = 128;
    private const MAX_TOKENS = 64;
    private const LABELS = [
        'purpose' => ['product','order','delivery','return','other'],
        'safety' => ['ordinary','spam','flood','suspected_fraud'],
    ];
    private const FEATURES = [
        'nb_word'=>'word_binary','pa_word'=>'word_tfidf','pa_char'=>'char_tfidf',
        'logistic_word'=>'word_tfidf','logistic_char'=>'char_tfidf',
    ];

    private function __construct(private readonly array $artifact) {}

    /** Only the reviewed, pinned synthetic v1 artifact is supported. */
    public static function fromSyntheticJson(string $json): self
    {
        if (PHP_INT_SIZE < 8 || strlen($json) > self::MAX_ARTIFACT_BYTES
            || ! hash_equals(self::MODEL_SHA256, hash('sha256',$json))) {
            throw new \RuntimeException('Synthetic experiment artifact rejected');
        }
        $model = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($model) || ! self::keys($model,['version','origin','fixture_sha256','normalization','width','idf','models'])
            || $model['version'] !== 1 || $model['origin'] !== 'synthetic-only' || $model['normalization'] !== 'ru-text-v1'
            || $model['fixture_sha256'] !== self::FIXTURE_SHA256 || $model['width'] !== self::WIDTH
            || ! is_array($model['idf']) || ! self::keys($model['idf'], ['word','char'])
            || ! is_array($model['models']) || ! self::keys($model['models'], array_keys(self::LABELS))) {
            throw new \RuntimeException('Invalid synthetic experiment schema');
        }
        foreach ($model['idf'] as $idf) {
            self::numericVector($idf,self::WIDTH,1,10);
        }
        foreach (self::LABELS as $axis=>$labels) {
            $candidates = $model['models'][$axis] ?? null;
            if (! is_array($candidates) || ! self::keys($candidates,array_keys(self::FEATURES))) {
                throw new \RuntimeException('Invalid synthetic candidates');
            }
            foreach (self::FEATURES as $name=>$feature) {
                $next = $candidates[$name];
                if (! is_array($next) || ! self::keys($next,['feature','labels','weights','bias','temperature'])
                    || $next['feature'] !== $feature || $next['labels'] !== $labels
                    || ! self::validNumber($next['temperature'],0.5,8)
                    || ! is_array($next['weights']) || ! array_is_list($next['weights']) || count($next['weights']) !== count($labels)) {
                    throw new \RuntimeException('Invalid synthetic model shape');
                }
                foreach ($next['weights'] as $row) {
                    self::numericVector($row,self::WIDTH,-100,100);
                }
                self::numericVector($next['bias'],count($labels),-1000,1000);
            }
        }
        return new self($model);
    }

    private static function keys(array $value, array $expected): bool
    {
        $actual = array_keys($value);
        sort($actual);
        sort($expected);
        return $actual === $expected;
    }

    private static function validNumber(mixed $value, float $minimum, float $maximum): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float)$value) && $value >= $minimum && $value <= $maximum;
    }

    private static function numericVector(mixed $value, int $size, float $minimum, float $maximum): void
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) !== $size) {
            throw new \RuntimeException('Invalid synthetic vector shape');
        }
        foreach ($value as $element) {
            if (! self::validNumber($element,$minimum,$maximum)) { throw new \RuntimeException('Invalid synthetic vector value'); }
        }
    }

    /** @return list<string> This is minimization, NOT a proven anonymizer for real text. */
    public static function tokens(string $text): array
    {
        if (strlen($text) > self::MAX_TEXT_BYTES || ! preg_match('//u',$text)) {
            throw new \InvalidArgumentException('Text outside synthetic boundary');
        }
        $clean = strtr(strtolower($text), [
            'А'=>'а','Б'=>'б','В'=>'в','Г'=>'г','Д'=>'д','Е'=>'е','Ё'=>'е','Ж'=>'ж','З'=>'з','И'=>'и',
            'Й'=>'й','К'=>'к','Л'=>'л','М'=>'м','Н'=>'н','О'=>'о','П'=>'п','Р'=>'р','С'=>'с','Т'=>'т',
            'У'=>'у','Ф'=>'ф','Х'=>'х','Ц'=>'ц','Ч'=>'ч','Ш'=>'ш','Щ'=>'щ','Ъ'=>'ъ','Ы'=>'ы','Ь'=>'ь',
            'Э'=>'э','Ю'=>'ю','Я'=>'я','ё'=>'е',
        ]);
        $clean = preg_replace('~(?:https?://|www\.)[^ \t\r\n]+~u',' ',$clean);
        $clean = preg_replace('~[^ \t\r\n@]+@[^ \t\r\n@]+~u',' ',$clean ?? '');
        if ($clean === null || preg_match_all('~[a-zа-я]+~u',$clean,$matches) === false) {
            throw new \InvalidArgumentException('Synthetic normalization failed');
        }
        $tokens=[];
        foreach ($matches[0] as $word) {
            $chars=preg_split('//u',$word,-1,PREG_SPLIT_NO_EMPTY);
            if ($chars !== false && count($chars)>=2 && count($chars)<=24) {
                $tokens[]=$word;
                if (count($tokens)>=self::MAX_TOKENS) { break; }
            }
        }
        return $tokens;
    }

    /** @return array<int,int> */
    private static function counts(array $tokens,string $kind): array
    {
        $result=[];
        foreach ($tokens as $word) {
            if ($kind==='word') { $features=[$word]; }
            else {
                $chars=preg_split('//u','^'.$word.'$',-1,PREG_SPLIT_NO_EMPTY);
                if ($chars===false) { throw new \RuntimeException('Synthetic feature failed'); }
                $features=[];
                for ($i=0;$i<=count($chars)-3;$i++) { $features[]=implode('',array_slice($chars,$i,3)); }
            }
            foreach ($features as $feature) {
                $key=(int)hexdec(substr(hash('sha256',$kind.':'.$feature),0,8))%self::WIDTH;
                $result[$key]=($result[$key]??0)+1;
            }
        }
        ksort($result);
        return $result;
    }

    private static function vector(array $counts,?array $idf): array
    {
        if ($idf===null) { return array_fill_keys(array_keys($counts),1.0); }
        $values=[];
        $sum=0.0;
        foreach ($counts as $key=>$count) {
            $value=(1+log($count))*$idf[$key];
            $values[$key]=$value;
            $sum+=$value*$value;
        }
        $norm=sqrt($sum);
        if ($norm===0.0) { return []; }
        foreach ($values as &$value) { $value/=$norm; }
        unset($value);
        return $values;
    }

    private static function probabilities(array $model,array $x): array
    {
        $scores=[];
        foreach ($model['weights'] as $i=>$row) {
            $sum=0.0;
            foreach ($x as $key=>$value) { $sum+=$row[$key]*$value; }
            $scores[]=$model['bias'][$i]+$sum;
        }
        $peak=max($scores);
        $exp=array_map(fn ($value)=>exp(($value-$peak)/$model['temperature']),$scores);
        $total=array_sum($exp);
        return array_map(fn ($value)=>$value/$total,$exp);
    }

    /** Experimental category distributions; no threshold or action is returned. */
    public function predictSynthetic(string $text): array
    {
        $tokens=self::tokens($text);
        $word=self::counts($tokens,'word');
        $char=self::counts($tokens,'char');
        $vectors=[
            'word_binary'=>self::vector($word,null),
            'word_tfidf'=>self::vector($word,$this->artifact['idf']['word']),
            'char_tfidf'=>self::vector($char,$this->artifact['idf']['char']),
        ];
        $result=[];
        foreach ($this->artifact['models'] as $axis=>$models) {
            foreach ($models as $name=>$model) {
                $result[$axis][$name]=self::probabilities($model,$vectors[$model['feature']]);
            }
        }
        return $result;
    }
}
