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
 * Exercises XDMoD's Symfony Runtime bootstrap with isolated portal and Dotenv files.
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
     * Symfony Runtime's resolved context. The fixture includes a production
     * Dotenv dump to check that portal defaults and explicit overrides still
     * produce the expected kernel settings when a dump exists.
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
            $filesystem->dumpFile($directory . '/.env', "APP_ENV=prod\n");
            $filesystem->dumpFile($directory . '/.env.local.php', "<?php return ['APP_ENV' => 'prod'];\n");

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
        yield 'on overrides the prod dotenv dump' => ['on', [], [], 'dev', true];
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

    /**
     * Verifies that the secret validator rejects explicit values after Runtime
     * bootstraps the environment. An empty process value still counts as an
     * override, and a value imported from a Dotenv dump must also be rejected
     * so portal settings remain the sole source of the application secret.
     *
     * @dataProvider explicitSecretSources
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testRejectsExplicitAppSecret(string $source): void
    {
        // Clear inherited secret and Dotenv state so the source under test is the only source of APP_SECRET.
        unset($_SERVER['APP_SECRET'], $_ENV['APP_SECRET'], $_SERVER['SYMFONY_DOTENV_VARS'], $_ENV['SYMFONY_DOTENV_VARS']);
        putenv('APP_SECRET');
        $_SERVER['argv'] = ['bin/console', 'about'];

        // Create private Dotenv fixtures and expose the secret through the source selected by the provider.
        $directory = sys_get_temp_dir() . '/xdmod-runtime-' . bin2hex(random_bytes(8));
        $filesystem = new Filesystem();
        try {
            $filesystem->dumpFile($directory . '/.env', "APP_ENV=prod\n");
            match ($source) {
                'process' => putenv('APP_SECRET='),
                'server' => $_SERVER['APP_SECRET'] = 'fixture',
                'dotenv' => $filesystem->dumpFile($directory . '/.env.local.php', "<?php return ['APP_SECRET' => 'fixture'];\n"),
            };

            // Bootstrap Dotenv with a fixed environment so this case can focus on secret validation.
            new XdmodRuntime(['project_dir' => $directory, 'env' => 'prod']);

            // Check that the validator raises the error that directs users to the portal setting.
            $this->expectException(\LogicException::class);
            $this->expectExceptionMessage('APP_SECRET must be configured as general.application_secret in portal_settings.ini.');
            ApplicationSecretValidator::rejectEnvironmentOverride();
        } finally {
            // Remove the temporary Dotenv files even when the expected exception is thrown.
            $filesystem->remove($directory);
        }
    }

    /**
     * Supplies the ways an explicit secret can be visible after Runtime startup.
     */
    public static function explicitSecretSources(): iterable
    {
        // Cover an empty process variable, a PHP server variable, and a value loaded by Dotenv.
        yield 'empty process value' => ['process'];
        yield 'server value' => ['server'];
        yield 'dotenv dump' => ['dotenv'];
    }
}
