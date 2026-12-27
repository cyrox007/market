<?php

/** Guard only a disposable local Android pilot SQLite fixture. No production configuration. */
function androidPilotFixtureGuard(): string
{
    $directory = getenv('MARKET_ANDROID_PILOT_FIXTURE_DIR');
    $database = getenv('DB_DATABASE');
    if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'sqlite' || getenv('MARKET_ANDROID_PILOT_ENABLED') !== 'true'
        || ! is_string($directory) || ! str_starts_with(basename($directory), 'market-android-pilot-')
        || realpath($directory) !== $directory || $database !== $directory.'/pilot.sqlite' || ! is_file($database)
        || ! empty(getenv('DB_URL')) || getenv('MAIL_MAILER') !== 'array') {
        throw new RuntimeException('Dedicated Android pilot fixture required');
    }
    return $directory;
}
