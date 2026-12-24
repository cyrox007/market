<?php

namespace App\Logging;

use Monolog\Formatter\LineFormatter;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\WhatFailureGroupHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;

/** Платёжный лог: сбой записи в файл глушится, оплата и возврат продолжаются. */
class PaymentsLogger
{
    public function __invoke(array $config): Logger
    {
        $file = new RotatingFileHandler($config['path'], $config['days'], Level::Info);
        $file->setFormatter(new LineFormatter(null, 'Y-m-d H:i:s', true, true, true));

        return new Logger(app()->environment(), [new WhatFailureGroupHandler([$file])], [new PsrLogMessageProcessor()]);
    }
}
