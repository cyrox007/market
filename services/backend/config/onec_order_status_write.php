<?php

return [
    // Подтверждение выгрузки выключено по умолчанию. Существующее право orders:status:write сохраняется.
    'enabled' => (bool) env('ONEC_ORDER_STATUS_WRITE_ENABLED', false),
];
