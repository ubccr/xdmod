<?php

declare(strict_types=1);

namespace CCR\Runtime;

use CCR\Configuration\IniConfiguration;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Runtime\SymfonyRuntime;

/**
 * Applies the portal environment default before Symfony Runtime bootstraps the kernel.
 */
#[Exclude]
class XdmodRuntime extends SymfonyRuntime
{
    public function __construct(array $options = [], ?IniConfiguration $portalSettings = null)
    {
        if (!isset($options['env'])) {
            (new PortalEnvironmentDefaults($portalSettings))->apply($options['env_var_name'] ?? 'APP_ENV');
        }

        parent::__construct($options);
    }
}
