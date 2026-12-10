<?php

declare(strict_types=1);

namespace CCR\EnvVar;

use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;

/**
 * This processor is responsible for processing the xdmod_log_level environment variable.
 *
 * An eample usage can be found below:
 * ```yaml
 * parameters:
 *     app.log_level: '%env(xdmod_log_level:portal_settings:general.debug_mode)%'
 *```
 *
 * This example reads `general.debug_mode` from portal_settings.ini. PHP's boolean filter determines
 * whether to return the Monolog level `debug` or `warning`.
 */
class LogLevelEnvVarProcessor implements EnvVarProcessorInterface
{
    public function getEnv(string $prefix, string $name, \Closure $getEnv): string
    {
        // We call the getEnv closure to retrieve the value of the environment variable. This allows any other envvar
        // loaders / processors to do their thing ( like PortalSettingsEnvVarProcessor ), so we end up with a value that
        // we can use to determine the log level.
        $debugMode = $getEnv($name);

        // The INI parser returns '1' for an unquoted on.
        return filter_var($debugMode, FILTER_VALIDATE_BOOLEAN) ? 'debug' : 'warning';
    }

    public static function getProvidedTypes(): array
    {
        return ['xdmod_log_level' => 'string'];
    }
}
