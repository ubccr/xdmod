<?php

namespace CCR\Helper;

use CCR\Configuration\ApplicationSecretValidator;
use CCR\Helper\Exception\NonZeroStatusCodeException;
use CCR\Kernel;
use CCR\Runtime\PortalEnvironmentDefaults;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Dotenv\Dotenv;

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
     * @throws \Exception if an error is encountered while running the specified command.
     * @throws \RuntimeException if a non-zero exit code is returned by the Symfony Command.
     */
    public function executeCommand(string|array $command, ?string $env = null, ?bool $debug = null): string
    {
        $this->logger?->debug('Executing Symfony String Command', ['command' => var_export($command, true)]);

        if (empty($command)) {
            throw new \LogicException('Command must not be empty.');
        }

        $input = is_array($command) ? new ArgvInput($command) : new StringInput($command);
        $server = $_SERVER;
        $environment = $_ENV;
        $processEnvironment = ['APP_ENV' => getenv('APP_ENV'), 'APP_DEBUG' => getenv('APP_DEBUG')];

        try {
            $application = new Application($this->createKernel($input, $env, $debug));
            $application->setAutoExit(false);
            $output = new BufferedOutput();
            $statusCode = $application->run($input, $output);
            $this->logger?->debug('Symfony Command Executed', ['status_code' => $statusCode]);

            $commandOutput = $output->fetch();
            if ($statusCode !== 0) {
                $message = 'Error Running Symfony Command';
                $details = trim($commandOutput);
                if ($details !== '') {
                    $message .= PHP_EOL . $details;
                }
                throw new NonZeroStatusCodeException($commandOutput, $message);
            }

            return $commandOutput;
        } finally {
            $_SERVER = $server;
            $_ENV = $environment;
            foreach ($processEnvironment as $name => $value) {
                if (getenv($name) !== $value) {
                    putenv($value === false ? $name : "$name=$value");
                }
            }
        }
    }

    /**
     * Creates the kernel for an in-process console command using the same
     * portal defaults and Dotenv loading rules as bin/console.
     *
     * The command's flags take precedence over the helper arguments. The helper
     * applies the shared portal default and loads Dotenv before it validates
     * APP_SECRET and passes the final values to the kernel.
     * executeCommand() restores the caller's environment after the command.
     */
    private function createKernel(InputInterface $input, ?string $env, ?bool $debug): Kernel
    {
        // Apply --env or -e from this command before choosing the portal default.
        $env = $input->getParameterOption(['--env', '-e'], $env, true);
        if ($env !== null) {
            $_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = (string) $env;
            putenv('APP_ENV=' . $env);
        }

        // Apply --no-debug first. With no debug override, Symfony derives the flag from the selected environment.
        if ($input->hasParameterOption('--no-debug', true)) {
            $debug = false;
        }
        if ($debug !== null) {
            $_SERVER['APP_DEBUG'] = $_ENV['APP_DEBUG'] = $debug ? '1' : '0';
            putenv('APP_DEBUG=' . $_SERVER['APP_DEBUG']);
        }

        // Seed APP_ENV before Dotenv loads environment-specific files and resolves APP_DEBUG.
        (new PortalEnvironmentDefaults())->apply();
        (new Dotenv())->bootEnv(BASE_DIR . '/.env');

        // Validate after Dotenv has loaded so file-based APP_SECRET values are also rejected.
        ApplicationSecretValidator::rejectEnvironmentOverride();

        // The resolved environment and debug flag determine which configuration the new kernel loads.
        return new Kernel($_SERVER['APP_ENV'], (bool) $_SERVER['APP_DEBUG']);
    }

    /**
     * A helper function that first executes cache:clear followed by dotenv:dump. This ensures that we have an up to
     * date `.env.local.php` file.
     *
     * @return void
     * @throws \Exception
     */
    public function dumpDotEnv(): void
    {
        // Make sure to clear the cache before dumping the dotenv so we start clean.
        $this->executeCommand('cache:clear');

        // Dump dotenv data so we don't read .env each time in prod.
        // Note: this means that if you want to start debugging stuff you'll need to delete or modify the generated
        // .env.local.php.
        $this->executeCommand('dotenv:dump');
    }
}
