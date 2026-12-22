<?php

namespace UnitTests\Helper;

use CCR\Helper\Exception\NonZeroStatusCodeException;
use CCR\Helper\SymfonyCommandHelper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Filesystem\Filesystem;

// The test stub included at the bottom of this file will only ever be used by these tests.
// phpcs:ignoreFile PSR1.Classes.ClassDeclaration.MultipleClasses

/**
 * Covers SymfonyCommandHelper command execution and environment file generation.
 * Commands below omit the common `xdmod-admin --console` prefix.
 *
 * testDumpDotEnvExecutesCommandsInOrder()
 * - Runs `cache:clear` and then `dotenv:dump` exactly once each.
 *
 * testDumpDotEnvFailure()
 * - Reports a `cache:clear` failure and skips `dotenv:dump`.
 * - Reports a `dotenv:dump` failure after `cache:clear` succeeds.
 *
 * testEnvironmentRestoration()
 * - Restores the caller's environment after `list` succeeds.
 * - Restores it after `list --bad-option` fails.
 * - Restores it when kernel creation throws before `list` runs.
 * - Leaves initially unset APP_ENV and APP_DEBUG variables unset after `list`.
 *
 * testEmptyCommand()
 * - Rejects an empty string.
 * - Rejects an empty argument array.
 *
 * testEnvironmentOverrides()
 * - Runs `list` with the helper's environment argument set to dev.
 * - Runs `list` with debugging enabled in prod.
 * - Runs `list` with debugging disabled in dev.
 * - Verifies that `list --env=prod` overrides the helper's dev environment.
 * - Verifies that `list -e prod` overrides the helper's dev environment.
 * - Verifies that `list --no-debug` overrides the helper's request to enable debugging.
 *
 * testInvalidCommandInput()
 * - Checks that `router:match` reports a missing path argument.
 * - Checks that `list --bad-option` reports an unknown option.
 * - Checks that `list --format=bad` reports an unsupported format with array input.
 *
 * testSuccessfulCommandAfterFailure()
 * - Checks that `list` succeeds without retaining the error from `list --bad-option`.
 *
 * testFailedCommandIncludesSymfonyErrorInOutput()
 * - Checks that `xdmod:nonexistent-command` returns Symfony's unknown command diagnostic.
 *
 * testSyntaxErrorInSymfonyConfiguration()
 * - Checks that `list` reports the PHP syntax error and names the broken configuration file.
 *
 * testCommandOutput()
 * - Checks the `cache:clear` success message.
 * - Checks that `dotenv:dump` reports writing .env.local.php.
 * - Checks the route and controller for `router:match /warehouse/dimensions` using string input.
 * - Checks the route and controller for `router:match /warehouse/quick_filters --env prod` using array input.
 * - Checks the default configuration reported by `config:dump-reference framework http_client.default_options`.
 */
class SymfonyCommandHelperTest extends TestCase
{
    /**
     * Verify that a successful dump clears the cache before regenerating .env.local.php.
     */
    public function testDumpDotEnvExecutesCommandsInOrder(): void
    {
        // Let both commands succeed without changing the cache or environment files.
        $helper = new DumpDotEnvCommandStub();

        // Run the real dump method so the stub records its full command sequence.
        $helper->dumpDotEnv();

        // Require exactly one call to each command in the expected order.
        $this->assertSame(['cache:clear', 'dotenv:dump'], $helper->commands->getArrayCopy());
    }

    /**
     * Verify that dumpDotEnv stops at the first failure and reports that command's result.
     *
     * @dataProvider provideDumpDotEnvFailures
     */
    public function testDumpDotEnvFailure(array $expectedCommands, int $status): void
    {
        // Simulate the failure without clearing the application cache or writing .env.local.php.
        $failedCommand = end($expectedCommands);
        $output = "Error running $failedCommand" . PHP_EOL;
        $helper = new DumpDotEnvCommandStub($failedCommand, $status, $output);

        // Exercise the real orchestration and require a non-zero result to reach the caller.
        try {
            $helper->dumpDotEnv();
            $this->fail("Expected $failedCommand to raise a NonZeroStatusCodeException.");
        } catch (NonZeroStatusCodeException $exception) {
            // Check the call order and ensure the original output and exit code survive.
            $this->assertSame($expectedCommands, $helper->commands->getArrayCopy());
            $this->assertSame($output, $exception->output);
            $this->assertStringContainsString($output, $exception->getMessage());
            $this->assertSame($status, $exception->getCode());
        }
    }

    /**
     * Provide the expected command sequence up to and including each failing step.
     */
    public function provideDumpDotEnvFailures(): array
    {
        // Use different non-zero statuses to catch checks limited to Command::FAILURE.
        return [
            'cache clear fails' => [['cache:clear'], Command::FAILURE],
            'dotenv dump fails' => [['cache:clear', 'dotenv:dump'], Command::INVALID],
        ];
    }

    /**
     * Verify that a command restores the caller's environment even if kernel creation throws.
     *
     * @dataProvider provideRestorationCases
     */
    public function testEnvironmentRestoration(string $command, ?int $expectedStatus, bool $unset): void
    {
        // Save the real process state because PHPUnit's global backup does not cover putenv().
        $original = ['APP_ENV' => getenv('APP_ENV'), 'APP_DEBUG' => getenv('APP_DEBUG')];
        $server = $_SERVER;
        $environment = $_ENV;

        try {
            // Give each source distinct values so restoring one from another would fail the test.
            foreach (['APP_ENV' => 'caller', 'APP_DEBUG' => '1'] as $name => $value) {
                if ($unset) {
                    unset($_SERVER[$name], $_ENV[$name]);
                    putenv($name);
                } else {
                    $_SERVER[$name] = 'server_' . $value;
                    $_ENV[$name] = 'env_' . $value;
                    putenv("$name=$value");
                }
            }

            // A forbidden secret triggers validation after the helper has applied both overrides.
            if ($expectedStatus === null) {
                $_SERVER['APP_SECRET'] = 'invalid-override';
            }
            $beforeServer = $_SERVER;
            $beforeEnv = $_ENV;

            // Check the execution path before inspecting the state left behind by the call.
            try {
                [$status, $output] = (new SymfonyCommandHelper())->executeCommand($command, 'prod', false);
                $this->assertNotNull($expectedStatus, 'Expected kernel creation to fail.');
                $this->assertSame($expectedStatus, $status, $output);
            } catch (\LogicException $exception) {
                $this->assertNull($expectedStatus, $exception->getMessage());
                $this->assertStringContainsString('APP_SECRET', $exception->getMessage());
            }

            // Check both PHP arrays and the process environment, including absent variables.
            $this->assertSame($beforeServer, $_SERVER);
            $this->assertSame($beforeEnv, $_ENV);
            $this->assertSame($unset ? false : 'caller', getenv('APP_ENV'));
            $this->assertSame($unset ? false : '1', getenv('APP_DEBUG'));
        } finally {
            // Keep a failed assertion or a regression from changing later tests.
            $_SERVER = $server;
            $_ENV = $environment;
            foreach ($original as $name => $value) {
                putenv($value === false ? $name : "$name=$value");
            }
        }
    }

    /**
     * Cover normal completion, command failure, bootstrap failure and missing variables.
     */
    public function provideRestorationCases(): array
    {
        // A null status denotes an exception before the command can return a status.
        return [
            'success' => ['list', Command::SUCCESS, false],
            'command failure' => ['list --bad-option', Command::FAILURE, false],
            'kernel creation failure' => ['list', null, false],
            'initially unset' => ['list', Command::SUCCESS, true],
        ];
    }

    /**
     * Verify that empty input is rejected before Symfony can select its default command.
     *
     * @dataProvider provideEmptyCommands
     */
    public function testEmptyCommand(string|array $command): void
    {
        // Require the helper's own validation error for both input types.
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Command must not be empty.');

        // Pass the empty value directly to exercise validation before input parsing.
        (new SymfonyCommandHelper())->executeCommand($command);
    }

    /**
     * Supply the empty value for each supported command representation.
     */
    public function provideEmptyCommands(): array
    {
        return ['empty string' => [''], 'empty array' => [[]]];
    }

    /**
     * Check how explicit arguments and console flags determine the running kernel's settings.
     *
     * @dataProvider provideEnvironmentOverrides
     */
    public function testEnvironmentOverrides(string $command, string $env, ?bool $debug, string $expected): void
    {
        // The list banner reports the settings actually used by the kernel.
        [$status, $output] = (new SymfonyCommandHelper())->executeCommand($command, $env, $debug);

        // Require successful execution before checking the resolved settings.
        $this->assertSame(Command::SUCCESS, $status, $output);
        $this->assertStringContainsString($expected, $output);
    }

    /**
     * Supply explicit settings and conflicting flags to exercise precedence.
     */
    public function provideEnvironmentOverrides(): array
    {
        return [
            // Establish the effect of helper arguments alone.
            'environment' => ['list', 'dev', null, 'env: dev,'],
            'debug enabled' => ['list', 'prod', true, 'env: prod, debug: true'],
            'debug disabled' => ['list', 'dev', false, 'env: dev, debug: false'],

            // Command flags should win when the helper arguments disagree.
            'long environment flag' => ['list --env=prod', 'dev', false, 'env: prod, debug: false'],
            'short environment flag' => ['list -e prod', 'dev', false, 'env: prod, debug: false'],
            'no debug flag' => ['list --no-debug', 'dev', true, 'env: dev, debug: false'],
        ];
    }

    /**
     * Verify that invalid arguments and options return Symfony's diagnostic with a failure status.
     *
     * @dataProvider provideInvalidCommands
     */
    public function testInvalidCommandInput(string|array $command, string $expected): void
    {
        // Run a known command so the failure comes from its input.
        [$status, $output] = (new SymfonyCommandHelper())->executeCommand($command);

        // Check the specific diagnostic to rule out an unrelated startup failure.
        $this->assertSame(Command::FAILURE, $status);
        $this->assertStringContainsString($expected, $output);
    }

    /**
     * Exercise argument validation and option parsing through both Symfony input types.
     */
    public function provideInvalidCommands(): array
    {
        // ArgvInput consumes the executable name before reading the command.
        return [
            'missing argument' => ['router:match', 'Not enough arguments (missing: "path_info")'],
            'unknown option' => ['list --bad-option', 'The "--bad-option" option does not exist.'],
            'invalid value' => [['--console', 'list', '--format=bad'], 'Unsupported format "bad".'],
        ];
    }

    /**
     * Verify that a failed call leaves no status or diagnostic in the next result.
     */
    public function testSuccessfulCommandAfterFailure(): void
    {
        // Establish a recognizable failure on the instance that will be reused.
        $helper = new SymfonyCommandHelper();
        [$status, $output] = $helper->executeCommand('list --bad-option');
        $this->assertSame(Command::FAILURE, $status);
        $this->assertStringContainsString('--bad-option', $output);

        // A valid invocation should return only its own output and status.
        [$status, $output] = $helper->executeCommand('list');
        $this->assertSame(Command::SUCCESS, $status, $output);
        $this->assertStringContainsString('Available commands', $output);
        $this->assertStringNotContainsString('--bad-option', $output);
    }

    /**
     * Check that an unknown command returns the original Symfony diagnostic.
     */
    public function testFailedCommandIncludesSymfonyErrorInOutput(): void
    {
        // Trigger command lookup failure before any command runs.
        [$statusCode, $output] = (new SymfonyCommandHelper())->executeCommand('xdmod:nonexistent-command');

        // Verify that callers receive both the failure and the missing command name.
        $this->assertSame(Command::FAILURE, $statusCode);
        $this->assertStringContainsString('Command "xdmod:nonexistent-command" is not defined.', $output);
    }

    /**
     * Check that a PHP parse error during kernel boot is rendered as a command failure.
     */
    public function testSyntaxErrorInSymfonyConfiguration(): void
    {
        // Boot a fresh container that loads the broken configuration only for this test.
        $env = 'syntax_error_' . bin2hex(random_bytes(4));
        $directory = BASE_DIR . '/config/packages/' . $env;
        $file = $directory . '/invalid.php';
        $this->assertTrue(mkdir($directory));

        try {
            // Load malformed PHP during boot of an otherwise valid command.
            file_put_contents($file, '<?php return 1 + ;');

            [$statusCode, $output] = (new SymfonyCommandHelper())->executeCommand('list', $env, false);

            // Confirm that the diagnostic identifies the broken file and the cause.
            $this->assertSame(Command::FAILURE, $statusCode);
            $this->assertStringContainsStringIgnoringCase('syntax error', $output);
            $this->assertStringContainsString('invalid.php', $output);
        } finally {
            // Remove both the fixture and the environment-specific cache.
            (new Filesystem())->remove([$directory, BASE_DIR . '/var/cache/' . $env]);
        }
    }

    /**
     * Check that successful commands return the expected output for string and array input.
     *
     * @dataProvider provideCommands
     */
    public function testCommandOutput(string|array $command, array $expectedOutput): void
    {
        // Preserve the supplied input type to exercise the corresponding parser.
        [$statusCode, $output] = (new SymfonyCommandHelper())->executeCommand($command);

        // Confirm success before checking each command-specific output fragment.
        $this->assertSame(Command::SUCCESS, $statusCode, $output);

        foreach ($expectedOutput as $expected) {
            $this->assertStringContainsStringIgnoringCase(
                $expected,
                $output,
                sprintf("Expected to find '%s' in %s", $expected, $output)
            );
        }
    }

    /**
     * Provides the test cases for `testCommandOutput`.
     *
     * @return array[]
     */
    public function provideCommands(): array
    {
        return [
            ['cache:clear', ['was successfully cleared']],
            ['dotenv:dump', ['Successfully dumped .env files in .env.local.php']],
            ['router:match /warehouse/dimensions', ['ccr_warehouse_getdimensions', ' CCR\Controller\WarehouseController::getDimensions()']],
            // ArgvInput consumes the executable name before reading the command.
            [
                ['--console', 'router:match', '/warehouse/quick_filters', '--env', 'prod'],
                ['ccr_warehouse_getquickfilters', 'CCR\Controller\WarehouseController::getQuickFilters()']
            ],
            [
                ['--console', 'config:dump-reference', 'framework', 'http_client.default_options'],
                ['Default configuration for extension with alias: "framework" at path "http_client.default_options"']
            ]
        ];
    }
}

/**
 * Record calls while leaving the helper's dumpDotEnv implementation intact.
 */
readonly class DumpDotEnvCommandStub extends SymfonyCommandHelper
{
    public \ArrayObject $commands;

    /** Start with an empty call history and optionally configure one failing command. */
    public function __construct(
        private ?string $failedCommand = null,
        private int $status = Command::FAILURE,
        private string $output = ''
    ) {
        parent::__construct();
        $this->commands = new \ArrayObject();
    }

    /**
     * Return a successful result for every step except the selected failure.
     */
    public function executeCommand(string|array $command, ?string $env = null, ?bool $debug = null): array
    {
        // Record even unexpected calls so the test detects execution after a failure.
        $this->commands->append($command);
        return $command === $this->failedCommand ? [$this->status, $this->output] : [Command::SUCCESS, ''];
    }
}
