<?php

namespace CCR\EnvVar;

use CCR\Configuration\IniConfiguration;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;

/**
 * This class allows for the processing of `%env(portal_settings:<section>.<option>)%`, it utilizes the `IniConfiguration` class
 * to retrieve the value of a specific option from a given section from portal_settings.ini/.d files.
 */
readonly class PortalSettingsEnvVarProcessor implements EnvVarProcessorInterface
{
    const SEPERATOR = '.';

    public function __construct(
        private IniConfiguration $iniConfiguration
    ) {
    }

    /**
     * Resolves a dotted portal setting from the INI configuration.
     *
     * {@see \CCR\DependencyInjection\XdmodEnvPlaceholderParameterBag} appends an internal trailing colon so
     * Symfony 6.4 accepts the period during placeholder validation. Symfony
     * passes that colon through to this processor, which strips it before
     * splitting the argument into the INI section and option.
     */
    public function getEnv(string $prefix, string $name, \Closure $getEnv): string|array
    {
        if (str_ends_with($name, ':')) {
            $name = substr($name, 0, -1);
        }

        $sepPos = strpos($name, self::SEPERATOR);
        if (false === $sepPos) {
            throw new InvalidArgumentException(sprintf("Invalid portal setting name '$name', expected <section>%s<key>", self::SEPERATOR ));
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
