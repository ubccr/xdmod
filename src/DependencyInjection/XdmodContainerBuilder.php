<?php

declare(strict_types=1);

namespace CCR\DependencyInjection;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Supports dotted portal setting expressions in Symfony bundle configuration.
 *
 * Symfony 6.4 uses a dedicated parameter bag to resolve configuration for
 * bundle extensions, so the application's custom placeholder bag does not
 * handle those expressions directly.
 */
#[Exclude]
class XdmodContainerBuilder extends ContainerBuilder
{
    /**
     * Returns bundle configuration with dotted portal setting expressions normalized.
     *
     * Normalize the values before Symfony's extension merge pass resolves them.
     * This lets its parameter bag accept dotted arguments and track their env
     * placeholders for the compiled container.
     */
    public function getExtensionConfig(string $name): array
    {
        return XdmodEnvPlaceholderParameterBag::normalizeValue(parent::getExtensionConfig($name));
    }
}
