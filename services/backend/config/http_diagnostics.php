<?php

return [
    'enabled' => (bool) env('HTTP_DIAGNOSTICS_ENABLED', true),
    'slow_sql_ms' => (int) env('HTTP_DIAGNOSTICS_SLOW_SQL_MS', 500),
];
