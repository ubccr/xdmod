<?php

declare(strict_types=1);

namespace CCR\Configuration;

final class ApplicationSecretValidator
{
    public static function rejectEnvironmentOverride(): void
    {
        if (array_key_exists('APP_SECRET', $_SERVER) || array_key_exists('APP_SECRET', $_ENV) || getenv('APP_SECRET') !== false) {
            throw new \LogicException('APP_SECRET must be configured as general.application_secret in portal_settings.ini.');
        }
    }
}
