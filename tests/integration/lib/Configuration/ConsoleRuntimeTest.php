<?php

declare(strict_types=1);

namespace IntegrationTests\Configuration;

use IntegrationTests\TestHarness\PlainDotenvProject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Checks the kernel settings selected by both XDMoD console entry points.
 *
 * The standalone console defaults to Symfony Runtime and uses Dotenv to pick
 * its environment. The admin console uses the portal default. Both honor
 * explicit environment variables and command-line flags.
 */
class ConsoleRuntimeTest extends TestCase
{
    /**
     * Verifies the environment and debug flag reported by Symfony's about
     * command for each combination of portal settings and overrides.
     *
     * Each case uses an isolated project with a Dotenv dump and a portal
     * override so the two sources can specify different environments.
     *
     * @dataProvider environments
     */
    public function testConsoleEntryPointsUseTheirDefaultsAndHonorOverrides(
        string $debugMode,
        string $dotenvEnvironment,
        array $environment,
        array $flags,
        array $expectedConsole,
        array $expectedAdmin
    ): void {
        // Give each case its own project directory for configuration and generated caches.
        $directory = sys_get_temp_dir() . '/xdmod-console-runtime-' . bin2hex(random_bytes(8));
        $filesystem = new Filesystem();

        try {
            // Give the standalone console the same default in the plain file and the dump.
            PlainDotenvProject::create($directory, "APP_ENV=$dotenvEnvironment\n");
            $filesystem->dumpFile($directory . '/.env.local.php', "<?php return ['APP_ENV' => '$dotenvEnvironment'];\n");

            // Replace the fixture's directory link so the override stays local to this case.
            $overrides = $directory . '/configuration/portal_settings.d';
            $filesystem->remove($overrides);
            $filesystem->dumpFile($overrides . '/test.ini', "[general]\ndebug_mode = $debugMode\n");

            // Run each real entry point with the same flags and only the startup variables supplied by this case.
            foreach ([
                [['bin/console'], $expectedConsole],
                [['bin/xdmod-admin', '--console'], $expectedAdmin],
            ] as [$entryPoint, [$expectedEnvironment, $expectedDebug]]) {
                $process = new Process([PHP_BINARY, ...$entryPoint, 'about', ...$flags], $directory, $environment + [
                    'APP_ENV' => false,
                    'APP_DEBUG' => false,
                    'APP_SECRET' => false,
                    'APP_RUNTIME' => false,
                    'APP_RUNTIME_OPTIONS' => false,
                    'SYMFONY_DOTENV_VARS' => false,
                ]);
                $process->mustRun();

                // Compare each entry point against the expected kernel settings reported by about.
                $command = implode(' ', $entryPoint);
                self::assertMatchesRegularExpression('/^\s*Environment\s+' . $expectedEnvironment . '\s*$/m', $process->getOutput(), $command);
                $debug = $expectedDebug ? 'true' : 'false';
                self::assertMatchesRegularExpression('/^\s*Debug\s+' . $debug . '\s*$/m', $process->getOutput(), $command);
            }
        } finally {
            // Remove the isolated project even when a command or assertion fails.
            $filesystem->remove($directory);
        }
    }

    /**
     * Supplies portal and Dotenv defaults, explicit overrides, and the expected
     * environment and debug flag for each entry point.
     */
    public static function environments(): iterable
    {
        // Give the two sources opposing defaults in both directions.
        yield 'portal on with prod Dotenv' => ['on', 'prod', [], [], ['prod', false], ['dev', true]];
        yield 'portal off with dev Dotenv' => ['off', 'dev', [], [], ['dev', true], ['prod', false]];

        // Check that explicit variables and flags take precedence through both entry points.
        yield 'process environment' => ['on', 'dev', ['APP_ENV' => 'prod', 'APP_DEBUG' => '1'], [], ['prod', true], ['prod', true]];
        yield 'command flags' => ['off', 'prod', ['APP_ENV' => 'prod', 'APP_DEBUG' => '1'], ['-e', 'dev', '--no-debug'], ['dev', false], ['dev', false]];
        yield 'explicit runtime' => ['on', 'prod', ['APP_RUNTIME' => \CCR\Runtime\XdmodRuntime::class], [], ['dev', true], ['dev', true]];
    }
}
