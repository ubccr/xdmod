<?php declare(strict_types=1);

namespace CCR\EnvVar;

use CCR\Configuration\IniConfiguration;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\EnvVarLoaderInterface;

/**
 * This class is responsible for populating required Symfony environment variables with values from
 * portal_settings.[ini|d]. If either of these values are not set, then we default to a `prod` environment and a
 */
class DefaultXdmodEnvVarLoader implements EnvVarLoaderInterface
{
    public function __construct(
        protected IniConfiguration $portalSettings,
        protected LoggerInterface $logger
    ) {
    }

    public function loadEnvVars(): array
    {
        $debugMode = $this->portalSettings->getConfigurationOption('general', 'debug_mode');
        $appEnv = $debugMode === null || $debugMode === 'off' ? 'prod' : 'dev';
        $appSecret = $this->portalSettings->getConfigurationOption('general', 'application_secret');
        return [
            'APP_ENV' => $appEnv,
            'APP_SECRET' => $appSecret
        ];
    }
}
