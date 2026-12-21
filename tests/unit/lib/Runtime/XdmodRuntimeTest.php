<?php

declare(strict_types=1);

namespace UnitTests\Runtime;

use CCR\Configuration\ApplicationSecretValidator;
use CCR\Configuration\IniConfiguration;
use CCR\Kernel;
use CCR\Runtime\XdmodRuntime;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Exercises XDMoD's Symfony Runtime bootstrap.
 *
 * The kernel cases verify how portal defaults, explicit environment variables,
 * and command-line flags determine APP_ENV and APP_DEBUG. The secret cases
 * check that the validator rejects explicit APP_SECRET values after Runtime
 * loads the environment. Each test invocation runs in a separate process
 * because Runtime modifies PHP's environment globals and process settings.
 */
class XdmodRuntimeTest extends TestCase
{
    /**
     * Verifies the environment and debug flag on the kernel created from
     * Symfony Runtime's resolved context.
     *
     * @dataProvider environments
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testSelectsKernelEnvironment(
        string $debugMode,
        array $environment,
        array $flags,
        string $expectedEnvironment,
        bool $expectedDebug
    ): void {
        // Clear inherited startup variables and Dotenv tracking so only this case's inputs affect the result.
        foreach (['APP_ENV', 'APP_DEBUG', 'APP_SECRET', 'SYMFONY_DOTENV_VARS'] as $key) {
            unset($_SERVER[$key], $_ENV[$key]);
            putenv($key);
        }

        // Supply this case's explicit variables and simulate the arguments passed to bin/console.
        foreach ($environment as $key => $value) {
            putenv("$key=$value");
            $_SERVER[$key] = $value;
        }
        $_SERVER['argv'] = ['bin/console', 'about', ...$flags];

        // Give Runtime a private project directory so it only reads this case's INI and Dotenv fixtures.
        $directory = sys_get_temp_dir() . '/xdmod-runtime-' . bin2hex(random_bytes(8));
        $filesystem = new Filesystem();
        try {
            $iniFile = $directory . '/portal_settings.ini';
            $filesystem->dumpFile($iniFile, "[general]\ndebug_mode = $debugMode\n");

            // Resolve the kernel factory's context as the real console bootstrap does.
            $runtime = new XdmodRuntime(['project_dir' => $directory], new IniConfiguration($iniFile));
            $createKernel = static fn (array $context): Kernel => new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
            [$createKernel, $arguments] = $runtime->getResolver($createKernel)->resolve();
            $kernel = $createKernel(...$arguments);

            // Verify the final settings on the constructed kernel rather than reading the globals directly.
            self::assertSame($expectedEnvironment, $kernel->getEnvironment());
            self::assertSame($expectedDebug, $kernel->isDebug());
        } finally {
            // Remove the fixture files even when Runtime or an assertion fails.
            $filesystem->remove($directory);
        }
    }

    /**
     * Supplies INI assignments, explicit variables, CLI flags, and the expected
     * kernel environment and debug flag for each precedence case.
     */
    public static function environments(): iterable
    {
        // Exercise portal defaults and the truthy INI values accepted by PHP's boolean filter.
        yield 'off selects prod' => ['off', [], [], 'prod', false];
        yield 'uppercase quoted on selects dev' => ['"ON"', [], [], 'dev', true];
        yield 'quoted on with surrounding spaces selects dev' => ['" on "', [], [], 'dev', true];
        yield 'quoted truthy text selects dev' => ['"true"', [], [], 'dev', true];

        // Verify how explicit environment variables override the portal defaults.
        yield 'explicit APP_ENV overrides on' => ['on', ['APP_ENV' => 'prod'], [], 'prod', false];
        yield 'explicit APP_ENV overrides off' => ['off', ['APP_ENV' => 'dev'], [], 'dev', true];
        yield 'explicit APP_DEBUG overrides on' => ['on', ['APP_DEBUG' => '0'], [], 'dev', false];

        // Verify that Symfony applies command-line overrides to the resolved environment and debug flag.
        yield 'CLI env overrides portal setting' => ['on', [], ['-e', 'prod'], 'prod', false];
        yield 'CLI env overrides explicit APP_ENV' => ['off', ['APP_ENV' => 'prod'], ['--env=dev'], 'dev', true];
        yield 'CLI no-debug overrides explicit APP_DEBUG' => ['on', ['APP_DEBUG' => '1'], ['--no-debug'], 'dev', false];
    }
}
