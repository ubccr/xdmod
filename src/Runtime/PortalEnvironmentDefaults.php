<?php

declare(strict_types=1);

namespace CCR\Runtime;

use CCR\Configuration\IniConfiguration;

/**
 * Supplies the portal's default kernel environment before Symfony loads Dotenv.
 */
final readonly class PortalEnvironmentDefaults
{
    public function __construct(private ?IniConfiguration $portalSettings = null)
    {
    }

    /**
     * Seeds Symfony's environment inputs, preferring an explicit value from the caller.
     */
    public function apply(string $envKey = 'APP_ENV'): void
    {
        // Retrieve the environment variable value from the superglobals or the environment.
        $environment = $_SERVER[$envKey] ?? $_ENV[$envKey] ?? getenv($envKey);

        // If the environment variable is not set, use the portal settings to determine the environment.
        if ($environment === false) {
            // this allows us to utilize this class as a service that is auto-wired by Symfony's Dependency Injection
            // container or as a stand alone class.
            $portalSettings = $this->portalSettings ?? new IniConfiguration(CONFIG_PORTAL_SETTINGS);

            $debugMode = $portalSettings->getConfigurationOption('general', 'debug_mode');
            $environment = filter_var($debugMode, FILTER_VALIDATE_BOOLEAN) ? 'dev' : 'prod';
        }

        // Save off the newly determined environment variable value.
        $_SERVER[$envKey] = $_ENV[$envKey] = $environment;
    }
}
