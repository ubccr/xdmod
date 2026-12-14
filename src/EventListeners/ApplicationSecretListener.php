<?php

declare(strict_types=1);

namespace CCR\EventListeners;

use CCR\Configuration\ApplicationSecretValidator;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * This class validates that `APP_SECRET` is not set in the environment. This is so that it *must* be pulled from
 * portal_settings
 */
#[AsEventListener(event: RequestEvent::class, priority: 64)]
final class ApplicationSecretListener
{
    public function __invoke(RequestEvent $event): void
    {
        // Validate before routing and allow the error controller's subrequest to run.
        if ($event->isMainRequest()) {
            ApplicationSecretValidator::rejectEnvironmentOverride();
        }
    }
}
