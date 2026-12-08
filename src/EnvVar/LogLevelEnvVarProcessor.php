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
 *     app.log_level: '%env(xdmod_log_level:portal_settings:general_debug_mode)%'
 *```
 *
 * In this example we load the `debug_mode` option from the `general` section of the portal_settings.ini file and if it
 * is set to `on` or `1` we return `debug` otherwise we return `warning`. These values correspond to the different
 * default Monolog log levels to be used by XDMoD depending on whether or not debug mode is enabled.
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
        return in_array($debugMode, ['on', '1'], true) ? 'debug' : 'warning';
    }

    public static function getProvidedTypes(): array
    {
        return ['xdmod_log_level' => 'string'];
    }
}
