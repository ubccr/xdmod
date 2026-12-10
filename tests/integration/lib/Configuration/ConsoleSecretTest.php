<?php

declare(strict_types=1);

namespace IntegrationTests\Configuration;

use IntegrationTests\TestHarness\PlainDotenvProject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

class ConsoleSecretTest extends TestCase
{
    /**
     * Verifies that the xdmod-admin --console entry point rejects an environment-provided
     * secret before running the Symfony command. The plain .env cases use an
     * isolated project with no dotenv dump and no APP_SECRET in the process environment.
     *
     * @dataProvider explicitSecrets
     */
    public function testConsoleRejectsExplicitAppSecret(array $command, string|false $secret): void
    {
        $fixture = $secret === false ? sys_get_temp_dir() . '/xdmod-dotenv-' . bin2hex(random_bytes(8)) : null;
        $project = $fixture ?? BASE_DIR;

        try {
            if ($fixture !== null) {
                PlainDotenvProject::create($fixture);
            }

            $process = new Process(
                [PHP_BINARY, $project . '/' . $command[0], ...array_slice($command, 1), 'about'],
                $project,
                [
                    'APP_ENV' => 'prod',
                    'APP_DEBUG' => '0',
                    'APP_SECRET' => $secret,
                    'APP_RUNTIME' => false,
                    'APP_RUNTIME_OPTIONS' => false,
                    'SYMFONY_DOTENV_VARS' => false,
                ]
            );
            $process->run();

            self::assertNotSame(0, $process->getExitCode());
            if (in_array('--console', $command, true)) {
                self::assertSame(1, $process->getExitCode());
                self::assertSame('', $process->getOutput());
                self::assertStringContainsString('APP_SECRET must be configured', $process->getErrorOutput());
            }
            self::assertStringContainsString(
                'APP_SECRET must be configured as general.application_secret in portal_settings.ini.',
                $process->getErrorOutput() . $process->getOutput()
            );
            self::assertStringNotContainsString('Symfony Kernel', $process->getOutput());
        } finally {
            if ($fixture !== null) {
                (new Filesystem())->remove($fixture);
            }
        }
    }

    public static function explicitSecrets(): iterable
    {
        $entryPoint = 'xdmod-admin';
        $command = ['bin/xdmod-admin', '--console'];
        yield "$entryPoint with a nonempty value" => [$command, 'explicit-test-value'];
        yield "$entryPoint with an empty value" => [$command, ''];
        yield "$entryPoint with a plain .env value" => [$command, false];
    }
}
