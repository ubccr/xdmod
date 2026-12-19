<?php

declare(strict_types=1);

namespace CCR;

use CCR\DependencyInjection\XdmodContainerBuilder;
use CCR\DependencyInjection\XdmodEnvPlaceholderParameterBag;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

/**
 *
 */
class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * Gets the application root dir (path of the project's composer file).
     *
     * @return string
     */
    public function getProjectDir(): string
    {
        return BASE_DIR;
    }

    public function getLogDir(): string
    {
        return \LOG_DIR;
    }

    /**
     * Builds the container with support for portal setting selectors such as
     * `%env(portal_settings:general.debug_mode)%` in Symfony YAML configuration.
     *
     * Symfony 6.4's default placeholder bag rejects a period in the final
     * segment of an env expression. XdmodEnvPlaceholderParameterBag appends
     * an internal trailing colon to dotted portal setting arguments so Symfony
     * can validate and track their placeholders.
     *
     * Symfony resolves bundle configuration, including Monolog's, with a
     * separate parameter bag during extension merging. XdmodContainerBuilder
     * applies the same normalization before that step. At runtime,
     * {@see \CCR\EnvVar\PortalSettingsEnvVarProcessor} strips the internal
     * colon and splits the selector into its INI section and option.
     */
    protected function getContainerBuilder(): ContainerBuilder
    {
        return new XdmodContainerBuilder(new XdmodEnvPlaceholderParameterBag($this->getKernelParameters()));
    }
}
