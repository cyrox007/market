<?php

namespace App\Services\Diagnostics;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/** Диагностика одного HTTP-запроса. Записи доступны даже если прокси не дождался ответа. */
final class HttpRequestTrace
{
    public const ATTRIBUTE = 'http_request_trace';

    private readonly string $id;
    private readonly int $started;
    private array $context;
    private int $queryCount = 0;
    private float $queryMs = 0;
    private float $longestQueryMs = 0;
    private ?array $longestQuery = null;
    private ?array $pendingQuery = null;
    private array $httpCalls = [];
    private float $httpMs = 0;
    private int $httpCount = 0;
    private int $checkpointAt = 0;
    private bool $finished = false;
    private string $stage = 'middleware';
    private ?string $exception = null;

    public function __construct(private readonly Request $request)
    {
        $this->id = (string) Str::uuid();
        $this->started = hrtime(true);
        $client = $request->header('X-Operator-Client-Request-ID');
        $this->context = [
            'request_id' => $this->id,
            'client_request_id' => is_string($client) && Str::isUuid($client) ? $client : null,
            'method' => $request->method(),
            // До определения маршрута фиксируем только безопасную группу пути.
            'path_group' => self::pathGroup($request),
            'pid' => getmypid(),
            'content_length' => max(0, (int) $request->server('CONTENT_LENGTH', 0)),
        ];
        $this->write('request_started');
        if ($request->is('livewire/update')) {
            $this->context['livewire'] = self::livewireMetadata($request);
            $this->write('livewire_received');
        }
    }

    public static function current(): ?self
    {
        if (! app()->bound('request')) {
            return null;
        }
        $trace = app('request')->attributes->get(self::ATTRIBUTE);

        return $trace instanceof self && ! $trace->finished ? $trace : null;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function routeMatched(string $uri, ?string $name, array $parameters): void
    {
        $this->context['route'] = $uri;
        $this->context['route_name'] = $name;
        $this->context['numeric_route_parameters'] = array_filter($parameters,
            fn ($value, $key): bool => in_array($key, ['id', 'record', 'product', 'productId', 'order', 'orderId', 'warehouse', 'warehouseId'], true)
                && (is_int($value) || (is_string($value) && ctype_digit($value))), ARRAY_FILTER_USE_BOTH);
        $this->checkpoint('route_matched');
    }

    public function checkpoint(string $stage): void
    {
        if ($this->finished) {
            return;
        }
        $this->stage = $stage;
        $this->write('request_checkpoint', ['stage' => $stage]);
    }

    public function queryStarted(string $sql): void
    {
        $this->pendingQuery = self::queryMetadata($sql);
        $this->stage = 'sql';
        // Пишем первый запрос и затем не чаще раза в секунду, чтобы журнал не создавал N+1 нагрузки.
        $elapsed = $this->elapsed();
        if ($this->queryCount === 0 || $elapsed - $this->checkpointAt >= 1000) {
            $this->checkpointAt = $elapsed;
            $this->pendingQuery['source'] = self::applicationSource();
            $this->write('sql_started', ['query' => $this->pendingQuery]);
        }
    }

    public function queryFinished(QueryExecuted $event): void
    {
        $this->queryCount++;
        $time = max(0, (float) $event->time);
        $this->queryMs += $time;
        $query = self::queryMetadata($event->sql) + ['duration_ms' => round($time, 2)];
        if ($time >= $this->longestQueryMs || $time >= (int) config('http_diagnostics.slow_sql_ms', 500)) {
            $query['source'] = self::applicationSource();
        }
        if ($time >= $this->longestQueryMs) {
            $this->longestQueryMs = $time;
            $this->longestQuery = $query;
        }
        $this->pendingQuery = null;
        $this->stage = 'application';
        if ($time >= (int) config('http_diagnostics.slow_sql_ms', 500)) {
            $this->write('slow_sql', ['query' => $query]);
        }
    }

    public function outgoingStarted(object $request, string $url, string $method): void
    {
        $host = parse_url($url, PHP_URL_HOST);
        $call = ['host' => is_string($host) ? substr($host, 0, 253) : null, 'method' => $method, 'source' => self::applicationSource()];
        $this->httpCalls[spl_object_id($request)] = $call + ['started' => hrtime(true)];
        $this->httpCount++;
        $this->stage = 'external_http';
        $this->write('external_http_started', $call);
    }

    public function outgoingFinished(object $request, ?int $status): void
    {
        $key = spl_object_id($request);
        if (! isset($this->httpCalls[$key])) {
            return;
        }
        $call = $this->httpCalls[$key];
        $duration = (hrtime(true) - $call['started']) / 1_000_000;
        unset($call['started'], $this->httpCalls[$key]);
        $this->httpMs += $duration;
        $this->stage = 'application';
        $this->write('external_http_finished', $call + ['status' => $status, 'duration_ms' => round($duration, 2)]);
    }

    public function exception(Throwable $error): void
    {
        $this->exception = $error::class;
        $this->write('request_exception', ['stage' => $this->stage, 'exception_class' => $this->exception]);
    }

    public function finish(int $status): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;
        $userId = null;
        try {
            if (! $this->request->attributes->get('session_lock_rejected')
                && $this->request->is('office', 'office/*', 'livewire/*') && auth('web')->hasUser()) {
                $userId = auth('web')->id();
            }
        } catch (Throwable) {}
        $this->write('request_finished', $this->summary() + ['status' => $status, 'operator_id' => $userId]);
    }

    public function shutdown(): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;
        $error = error_get_last();
        $fatalType = $error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)
            ? $error['type'] : null;
        // Не записываем текст ошибки: он может содержать значения SQL или ключи доступа.
        $this->write('request_aborted', $this->summary() + ['php_fatal_type' => $fatalType]);
    }

    private function summary(): array
    {
        return [
            'stage' => $this->stage,
            'exception_class' => $this->exception,
            'sql_count' => $this->queryCount,
            'sql_total_ms' => round($this->queryMs, 2),
            'longest_query' => $this->longestQuery,
            'pending_query' => $this->pendingQuery,
            'external_http_count' => $this->httpCount,
            'external_http_total_ms' => round($this->httpMs, 2),
            'external_http_pending' => count($this->httpCalls),
            'session_lock_wait_ms' => $this->request->attributes->get('operator_lock_wait_ms'),
            'session_lock_acquired' => $this->request->attributes->get('operator_lock_acquired'),
            'memory_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
        ];
    }

    private function elapsed(): int
    {
        return (int) round((hrtime(true) - $this->started) / 1_000_000);
    }

    private function write(string $event, array $fields = []): void
    {
        try {
            Log::channel('http_diagnostics')->info($event, $fields + $this->context + ['elapsed_ms' => $this->elapsed()]);
        } catch (Throwable) {
            // Диагностика никогда не должна препятствовать обработке запроса.
        }
    }

    private static function pathGroup(Request $request): string
    {
        if ($request->is('livewire/update', 'livewire/upload-file')) {
            return $request->path();
        }
        if ($request->is('office', 'office/*')) {
            return 'office';
        }

        return 'api';
    }

    private static function applicationSource(): ?string
    {
        $prefix = app_path().DIRECTORY_SEPARATOR;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 32) as $frame) {
            $file = $frame['file'] ?? '';
            if (! str_starts_with($file, $prefix)) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file, strlen($prefix)));
            if (! str_starts_with($relative, 'Services/Diagnostics/') && $relative !== 'Providers/AppServiceProvider.php') {
                return $relative.':'.($frame['line'] ?? 0);
            }
        }

        return null;
    }

    private static function queryMetadata(string $sql): array
    {
        // Только тип и отпечаток запроса, без SQL-текста и параметров.
        $shape = preg_replace(["/'(?:''|[^'])*'/", '/"(?:""|[^"])*"/', '/\b\d+(?:\.\d+)?\b/'], '?', substr($sql, 0, 4096)) ?? '';
        preg_match('/^\s*([a-z]+)/i', $shape, $operation);
        preg_match_all('/\b(?:from|join|into|update)\s+`?([a-z_][a-z0-9_]{0,62})`?/i', $shape, $tables);

        return ['operation' => strtolower($operation[1] ?? 'unknown'), 'tables' => array_slice(array_values(array_unique($tables[1] ?? [])), 0, 8), 'fingerprint' => substr(hash('sha256', $shape), 0, 16)];
    }

    private static function livewireMetadata(Request $request): array
    {
        $components = $request->input('components', []);
        if (! is_array($components)) {
            return [];
        }
        $result = [];
        foreach (array_slice($components, 0, 10) as $component) {
            if (! is_array($component)) {
                continue;
            }
            $snapshot = $component['snapshot'] ?? null;
            $memo = is_string($snapshot) ? json_decode($snapshot, true, 32) : null;
            $name = $memo['memo']['name'] ?? null;
            $calls = [];
            foreach (array_slice(is_array($component['calls'] ?? null) ? $component['calls'] : [], 0, 10) as $call) {
                $method = is_array($call) ? ($call['method'] ?? null) : null;
                if (is_string($method) && preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,79}$/D', $method)) {
                    $calls[] = $method;
                }
            }
            $result[] = ['component' => is_string($name) && preg_match('/^(?:app\.filament|filament)\.[a-zA-Z0-9_.-]{1,140}$/D', $name) ? $name : null,
                'calls' => $calls, 'updates_count' => is_array($component['updates'] ?? null) ? count($component['updates']) : 0];
        }

        return $result;
    }
}
