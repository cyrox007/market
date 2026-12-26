<?php

namespace App\Models\Settings;

/** A noncanonical legacy row must be reviewed by the operator, never adopted automatically. */
final class ContactSettingsReconciliationRequired extends \RuntimeException {}
