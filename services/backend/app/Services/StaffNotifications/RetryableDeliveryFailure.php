<?php

namespace App\Services\StaffNotifications;

use RuntimeException;

/** Только когда адаптер достоверно знает, что транспорт ничего не принял. */
final class RetryableDeliveryFailure extends RuntimeException {}
