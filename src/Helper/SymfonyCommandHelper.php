<?php

namespace CCR\Helper;

use CCR\Helper\Exception\NonZeroStatusCodeException;
use CCR\Kernel;
use CCR\Runtime\XdmodRuntime;
use CCR\Configuration\IniConfiguration;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The purpose of this class is to serve as a bridge to allow our existing code in `classes` to execute Symfony Commands
 * without relying on `exec`ing php scripts.
 *
 * NOTE: Once we have all of our existing code migrated to `src` then we can change `executeCommand` from a static
 * function to a regular function and use Dependency Injection to add it to the classes that need it.
 */
readonly class SymfonyCommandHelper
{

    public function __construct(private ?LoggerInterface $logger = null)
    {
    }

    /**
     * Execute the provided Symfony $command.
     *
     * @param string|array $command the Symfony command to run.
     * @param string|null $env Override the default kernel environment for this command.
     * @param bool|null $debug Override the default kernel debug flag for this command.
     * @throws \LogicException if the command is empty.
     * @return array{int, string} Exit status and buffered console output.
     */
    public function executeCommand(string|array $command): array
    {
        $this->logger?->debug('Executing Symfony String Command', ['command' => var_export($command, true)]);

        if (empty($command)) {
            throw new \LogicException('Command must not be empty.');
        }

        $input = is_array($command) ? new ArgvInput($command) : new StringInput($command);

        // Resolve the kernel factory's context as the real console bootstrap does.
        $runtime = new XdmodRuntime([], new IniConfiguration(CONFIG_PORTAL_SETTINGS));
        $createKernel = static fn (array $context): Kernel => new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
        [$createKernel, $arguments] = $runtime->getResolver($createKernel)->resolve();

        $application = new Application($createKernel(...$arguments));
        $application->setAutoExit(false);
        $output = new BufferedOutput();
        try {
            $statusCode = $application->run($input, $output);
            $this->logger?->debug('Symfony Command Executed', ['status_code' => $statusCode]);
        } catch (\Throwable $e) {
            $statusCode = Command::FAILURE;
            $application->renderThrowable($e, $output);
        }

        $message = trim($output->fetch()) . PHP_EOL;
        return [$statusCode, $message];
    }
}
