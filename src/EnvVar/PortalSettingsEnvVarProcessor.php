<?php

namespace CCR\EnvVar;

use CCR\Configuration\IniConfiguration;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;

/**
 * This class allows for the processing of `%env(portal_settings:<section>_<option>)%`, it utilizes the `IniConfiguration` class
 * to retrieve the value of a specific option from a given section from portal_settings.ini/.d files.
 */
readonly class PortalSettingsEnvVarProcessor implements EnvVarProcessorInterface
{
    public function __construct(
        private IniConfiguration $iniConfiguration
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getEnv(string $prefix, string $name, \Closure $getEnv): string|array
    {
        $sepPos = strpos($name, '_');
        if (false === $sepPos) {
            throw new InvalidArgumentException("Invalid portal setting name '$name', expected <section>_<key>");
        }
        $section = substr($name, 0, $sepPos);
        $option = substr($name, $sepPos + 1);
        return $this->iniConfiguration->getConfigurationOption($section, $option);
    }

    /**
     * @inheritDoc
     */
    public static function getProvidedTypes(): array
    {
        return [
            'portal_settings' => 'string|array',
        ];
    }
}
