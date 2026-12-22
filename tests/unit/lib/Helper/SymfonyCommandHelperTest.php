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
 * testEmptyCommand()
 * - Rejects an empty string.
 * - Rejects an empty argument array.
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
 * testCommandOutput()
 * - Checks the `cache:clear` success message.
 * - Checks the route and controller for `router:match /warehouse/dimensions` using string input.
 * - Checks the route and controller for `router:match /warehouse/quick_filters --env prod` using array input.
 * - Checks the default configuration reported by `config:dump-reference framework http_client.default_options`.
 */
class SymfonyCommandHelperTest extends TestCase
{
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
        [$statusCode, $output] = (new SymfonyCommandHelper())->executeCommand('cache:nonexistent-command');

        // Verify that callers receive both the failure and the missing command name.
        $this->assertSame(Command::FAILURE, $statusCode);
        $this->assertStringContainsString('Command "cache:nonexistent-command" is not defined.', $output);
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
