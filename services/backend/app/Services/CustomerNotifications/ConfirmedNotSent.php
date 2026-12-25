<?php

namespace App\Services\CustomerNotifications;

/** Только сбой, для которого достоверно известно, что передача не состоялась. */
final class ConfirmedNotSent extends \RuntimeException {}
