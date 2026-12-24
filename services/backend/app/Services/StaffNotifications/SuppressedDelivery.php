<?php

namespace App\Services\StaffNotifications;

use RuntimeException;

/** Системный допуск утрачен до начала внешней отправки. */
final class SuppressedDelivery extends RuntimeException {}
