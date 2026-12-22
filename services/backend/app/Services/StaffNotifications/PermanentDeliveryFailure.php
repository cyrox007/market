<?php

namespace App\Services\StaffNotifications;

use RuntimeException;

/** Внешняя отправка не состоялась, а повтор без исправления локальной причины бесполезен. */
final class PermanentDeliveryFailure extends RuntimeException {}
