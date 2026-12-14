<?php

namespace ComponentTests\EnvVar;

use ArrayObject;
use CCR\Configuration\IniConfiguration;
use CCR\Kernel;
use InvalidArgumentException;
use Monolog\Handler\FingersCrossedHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Monolog\Handler\ConsoleHandler;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// The fixture kernel is used only by this test.
// phpcs:ignoreFile PSR1.Classes.ClassDeclaration.MultipleClasses

/**
 * Verify that Symfony resolves portal settings and uses them to configure logging.
 *
 * Each test starts with a temporary directory containing a base portal_settings.ini
 * and a portal_settings.d/module.ini file. The defaults provide a base value, an
 * override, a module-only section, and an array option. Tests edit or remove those
 * files as needed for their scenario. A custom kernel boots XDMoD's application
 * configuration with the test's INI files, cache directory, and log directory.
 * It exposes services that consume env expressions and gives the tests access to
 * the configured logger. Teardown shuts down the kernel and removes the directory
 * so each test starts with its own fixtures and cache.
 *
 * The real compiled container exercises processor registration and dotted selector
 * resolution together, including override precedence and malformed names. The Monolog tests
 * check severity thresholds and console verbosity, and inspect the log file to
 * verify which records were written. Tests that edit or remove INI settings between
 * simulated requests boot a fresh kernel against the same cache and verify that it
 * skips the container build. This checks that runtime configuration changes take
 * effect even when Symfony reuses its compiled container.
 */
class PortalSettingsEnvVarProcessorTest extends TestCase
{
    private string $directory;
    private PortalSettingsEnvVarProcessorKernel $kernel;

    /**
     * Give each test its own INI files, log files, and compiled container.
     */
    protected function setUp(): void
    {
        // Seed the base settings and the log filename used by the application's file handlers.
        $this->directory = sys_get_temp_dir() . '/xdmod-portal-env-' . bin2hex(random_bytes(8));
        $filesystem = new Filesystem();
        $filesystem->dumpFile($this->directory . '/portal_settings.ini', <<<'INI'
[general]
title = "Base title"
debug_mode = "base"
exceptions_logfile = "exceptions.log"
INI
        );
        // Seed a conflicting value and a new section to exercise both paths through the INI merge.
        $filesystem->dumpFile($this->directory . '/portal_settings.d/module.ini', <<<'INI'
[general]
debug_mode = "override"

[module]
name = "Module name"
items[] = "first"
items[] = "second"
INI
        );

        // Each test boots the kernel after preparing the INI values for its scenario.
        $this->kernel = new PortalSettingsEnvVarProcessorKernel($this->directory);
    }

    /**
     * Shut down the kernel before deleting its files, even if an assertion failed.
     */
    protected function tearDown(): void
    {
        try {
            // Release the kernel and its handlers before removing the files they use.
            if (isset($this->kernel)) {
                $this->kernel->shutdown();
            }
        } finally {
            (new Filesystem())->remove($this->directory);
        }
    }

    /**
     * Verify that Symfony resolves base values, overrides, and module-only settings
     * through the portal settings processor, including array-valued options.
     */
    public function testResolvesBaseAndPartialSettingsThroughTheContainer(): void
    {
        // Fetching the consumer resolves its env expressions through Symfony's processor chain.
        $this->kernel->boot();
        $settings = $this->kernel->getContainer()->get('test.portal_settings');

        // Check that the merge retains base values, applies overrides, and preserves array values.
        $this->assertSame('Base title', $settings['title']);
        $this->assertSame('override', $settings['debug_mode']);
        $this->assertSame('Module name', $settings['module']);
        $this->assertSame(['first', 'second'], $settings['items']);
    }

    /**
     * Verify that resolving an env expression without a section and key raises
     * an InvalidArgumentException that identifies the malformed name.
     */
    public function testRejectsANameWithoutASectionAndKey(): void
    {
        // Boot first so the exception assertion covers the malformed lookup during service retrieval.
        $this->kernel->boot();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('title');

        // Fetch the dedicated consumer to trigger resolution of its invalid selector.
        $this->kernel->getContainer()->get('test.malformed_portal_setting');
    }

    /**
     * Verify that changing the base debug_mode from off to on lets a fresh kernel
     * append debug records alongside warnings while reusing the compiled container.
     */
    public function testFreshKernelUsesUpdatedLogLevelWithoutRecompilingTheContainer(): void
    {
        // Give the base INI sole control of the level so editing it changes the effective setting.
        $filesystem = new Filesystem();
        $settingsFile = $this->directory . '/portal_settings.ini';
        $filesystem->dumpFile($settingsFile, "[general]\ndebug_mode = off\nexceptions_logfile = exceptions.log\n");
        $filesystem->dumpFile($this->directory . '/portal_settings.d/module.ini', "[module]\nname = Module\n");

        // Simulate the first request and send one record on each side of the warning threshold.
        $this->kernel->boot();
        $this->assertTrue($this->kernel->containerWasBuilt);
        $logger = $this->kernel->getContainer()->get('test.logger');
        $logFile = $this->kernel->getLogDir() . '/exceptions.log';
        $logger->debug('Before edit: debug message');
        $logger->warning('Before edit: warning message');

        // Read the file before the edit to establish which records were written on the first request.
        $this->assertFileExists($logFile);
        $beforeEdit = file_get_contents($logFile);
        $this->assertStringNotContainsString('Before edit: debug message', $beforeEdit);
        $this->assertStringContainsString('Before edit: warning message', $beforeEdit);
        $this->kernel->shutdown();

        // Edit the INI between requests and boot a fresh kernel against the same cache directory.
        $filesystem->dumpFile($settingsFile, "[general]\ndebug_mode = on\nexceptions_logfile = exceptions.log\n");

        // Simulate the second request and send one record on each side of the warning threshold.
        $this->kernel = new PortalSettingsEnvVarProcessorKernel($this->directory);
        $this->kernel->boot();
        $this->assertFalse($this->kernel->containerWasBuilt);
        $logger = $this->kernel->getContainer()->get('test.logger');
        $logger->debug('After edit: debug message');
        $logger->warning('After edit: warning message');

        // Check that the new threshold applies to appended records and preserves earlier output.
        $afterEdit = file_get_contents($logFile);
        $this->assertStringStartsWith($beforeEdit, $afterEdit);
        $this->assertStringNotContainsString('Before edit: debug message', $afterEdit);
        $this->assertStringContainsString('After edit: debug message', $afterEdit);
        $this->assertStringContainsString('After edit: warning message', $afterEdit);
    }

    /**
     * Verify that removing an override that enables debug logging makes a fresh
     * kernel fall back to the base warning threshold while reusing the compiled container.
     */
    public function testFreshKernelUsesBaseLogLevelAfterOverrideRemoval(): void
    {
        // Start with conflicting settings so removing the partial file changes the effective level.
        $filesystem = new Filesystem();
        $overrideFile = $this->directory . '/portal_settings.d/module.ini';
        $filesystem->dumpFile(
            $this->directory . '/portal_settings.ini',
            "[general]\ndebug_mode = off\nexceptions_logfile = exceptions.log\n"
        );
        $filesystem->dumpFile($overrideFile, "[general]\ndebug_mode = on\n");

        // Simulate the request with the override present and exercise both severities.
        $this->kernel->boot();
        $this->assertTrue($this->kernel->containerWasBuilt);
        $logger = $this->kernel->getContainer()->get('test.logger');
        $logger->debug('Before override removal: debug message');
        $logger->warning('Before override removal: warning message');

        // Both records must reach the file while the override enables debug logging.
        $logFile = $this->kernel->getLogDir() . '/exceptions.log';
        $this->assertFileExists($logFile);
        $beforeRemoval = file_get_contents($logFile);
        $this->assertStringContainsString('Before override removal: debug message', $beforeRemoval);
        $this->assertStringContainsString('Before override removal: warning message', $beforeRemoval);
        $this->kernel->shutdown();

        // Remove only the override so the next request still has the base INI and compiled cache.
        $filesystem->remove($overrideFile);
        $this->kernel = new PortalSettingsEnvVarProcessorKernel($this->directory);
        $this->kernel->boot();
        $this->assertFalse($this->kernel->containerWasBuilt);
        $logger = $this->kernel->getContainer()->get('test.logger');
        $logger->debug('After override removal: debug message');
        $logger->warning('After override removal: warning message');

        // Check that the base threshold filters new debug records and retains previous output.
        $afterRemoval = file_get_contents($logFile);
        $this->assertStringStartsWith($beforeRemoval, $afterRemoval);
        $this->assertStringNotContainsString('After override removal: debug message', $afterRemoval);
        $this->assertStringContainsString('After override removal: warning message', $afterRemoval);
    }

    /**
     * Verify that a portal_settings.d override controls whether debug records reach
     * the log file in both directions and that warnings are written in both cases.
     *
     * @dataProvider loggingOverrides
     */
    public function testPortalSettingsOverrideControlsWhatIsWrittenToTheLogFile(
        string $baseMode,
        string $overrideMode,
        bool $writesDebug
    ): void {
        // Give the two INI files opposing values so the output reveals which setting took precedence.
        $filesystem = new Filesystem();
        $filesystem->dumpFile(
            $this->directory . '/portal_settings.ini',
            "[general]\ndebug_mode = $baseMode\nexceptions_logfile = exceptions.log\n"
        );
        $filesystem->dumpFile(
            $this->directory . '/portal_settings.d/module.ini',
            "[general]\ndebug_mode = $overrideMode\n"
        );

        // Boot with both files present and send records above and below the warning threshold.
        $this->kernel->boot();
        $logger = $this->kernel->getContainer()->get('test.logger');
        $logger->debug('Override test debug message');
        $logger->warning('Override test warning message');

        // The warning confirms the file handler is writing. The debug record reveals the threshold.
        $logFile = $this->kernel->getLogDir() . '/exceptions.log';
        $this->assertFileExists($logFile);
        $contents = file_get_contents($logFile);
        $this->assertStringContainsString('Override test warning message', $contents);
        $this->assertSame($writesDebug, str_contains($contents, 'Override test debug message'));
    }

    /**
     * Exercise precedence in both directions to catch a fixed threshold.
     */
    public static function loggingOverrides(): iterable
    {
        yield 'override enables debug' => ['off', 'on', true];
        yield 'override disables debug' => ['on', 'off', false];
    }

    /**
     * Verifies that the dev deprecation handler records info-level notices when
     * the effective portal setting puts the application logger at warning.
     *
     * Both channels write to the same fixture file in dev. Checking the record
     * count also catches duplicate deprecation output through the main handler.
     */
    public function testDevLogsInfoDeprecationsWhenDebugModeIsOff(): void
    {
        // Force the warning threshold for general logging and load the dev handler configuration.
        (new Filesystem())->dumpFile($this->directory . '/portal_settings.d/module.ini', "[general]\ndebug_mode = off\n");
        $this->kernel = new PortalSettingsEnvVarProcessorKernel($this->directory, 'dev');
        $this->kernel->boot();

        // Write records on both channels so their thresholds can be compared in the same file.
        $container = $this->kernel->getContainer();
        $deprecationLogger = $container->get('test.deprecation_logger');
        $deprecationLogger->debug('Deprecation debug record');
        $deprecationLogger->info('Deprecation info record');
        $deprecationLogger->warning('Deprecation warning record');

        $logger = $container->get('test.logger');
        $logger->info('Application info record');
        $logger->warning('Application warning record');

        // Verify the two cutoffs and count the warning to catch duplicate deprecation output.
        $logFile = $this->kernel->getLogDir() . '/exceptions.log';
        $this->assertFileExists($logFile);
        $contents = file_get_contents($logFile);
        $this->assertStringNotContainsString('Deprecation debug record', $contents);
        $this->assertStringContainsString('Deprecation info record', $contents);
        $this->assertSame(1, substr_count($contents, 'Deprecation warning record'));
        $this->assertStringNotContainsString('Application info record', $contents);
        $this->assertStringContainsString('Application warning record', $contents);
    }

    /**
     * Verifies that the production file and stderr streams write an info-level
     * deprecation only when the effective portal debug setting enables it.
     * An application warning confirms that each stream is active in both cases.
     *
     * @dataProvider productionDeprecationModes
     */
    public function testProdDeprecationsFollowDebugMode(string $mode, bool $writesDeprecation): void
    {
        // Use the partial INI to select the threshold before the production kernel boots.
        (new Filesystem())->dumpFile($this->directory . '/portal_settings.d/module.ini', "[general]\ndebug_mode = $mode\n");
        $this->kernel->boot();

        // Write one notice at info and one application warning as a control.
        $container = $this->kernel->getContainer();
        $container->get('test.deprecation_logger')->info('Production deprecation notice');
        $container->get('test.logger')->warning('Production application warning');

        // The fixture kernel captures the production stderr stream in stderr.log.
        foreach (['exceptions.log', 'stderr.log'] as $filename) {
            $logFile = $this->kernel->getLogDir() . '/' . $filename;
            $this->assertFileExists($logFile);
            $contents = file_get_contents($logFile);
            $this->assertStringContainsString('Production application warning', $contents, $filename);
            $this->assertSame((int) $writesDeprecation, substr_count($contents, 'Production deprecation notice'), $filename);
        }
    }

    public function testProdExcludesNotFoundExceptionsBeforeAndAfterServerErrors(): void
    {
        (new Filesystem())->dumpFile($this->directory . '/portal_settings.d/module.ini', "[general]\ndebug_mode = off\n");
        $this->kernel->boot();
        $container = $this->kernel->getContainer();
        $logger = $container->get('test.logger');
        $requests = $container->get('request_stack');
        $requests->push(Request::create('/missing'));
        try {
            // A 500 must neither flush an earlier 404 nor disable filtering for later records.
            $logger->error('Missing before', ['exception' => new NotFoundHttpException()]);
            $logger->error('Server failure', ['exception' => new HttpException(500)]);
            $logger->error('Missing after', ['exception' => new NotFoundHttpException()]);
        } finally {
            $requests->pop();
        }

        foreach (['exceptions.log', 'stderr.log'] as $filename) {
            $logFile = $this->kernel->getLogDir() . '/' . $filename;
            $this->assertFileExists($logFile);
            $contents = file_get_contents($logFile);
            $this->assertStringContainsString('Server failure', $contents, $filename);
            $this->assertStringNotContainsString('Missing before', $contents, $filename);
            $this->assertStringNotContainsString('Missing after', $contents, $filename);
        }
    }

    /**
     * Supplies the portal settings that allow or filter info-level deprecations in production.
     */
    public static function productionDeprecationModes(): iterable
    {
        yield 'debug mode on' => ['on', true];
        yield 'debug mode off' => ['off', false];
    }

    /**
     * Verify that stream handlers follow debug_mode in each Symfony environment
     * and that console handlers, where configured, follow CLI verbosity.
     *
     * @dataProvider loggingModes
     */
    public function testMonologUsesPortalDebugMode(string $environment, string $mode, bool $debug): void
    {
        // Set the effective debug mode before booting with the selected environment's handlers.
        (new Filesystem())->dumpFile(
            $this->directory . '/portal_settings.d/module.ini',
            "[general]\ndebug_mode = $mode\n"
        );
        $this->kernel = new PortalSettingsEnvVarProcessorKernel($this->directory, $environment);
        $this->kernel->boot();

        // Require at least one handler so missing wiring cannot silently skip the severity checks.
        $container = $this->kernel->getContainer();
        $handlers = $container->get('test.logger')->getHandlers();
        $this->assertNotEmpty($handlers);

        foreach ($handlers as $handler) {
            // Simulate CLI verbosity with buffered output. Console log thresholds follow Symfony's verbosity map.
            if ($handler instanceof ConsoleHandler) {
                foreach ([
                    OutputInterface::VERBOSITY_QUIET => Level::Error,
                    OutputInterface::VERBOSITY_NORMAL => Level::Warning,
                    OutputInterface::VERBOSITY_VERBOSE => Level::Notice,
                    OutputInterface::VERBOSITY_VERY_VERBOSE => Level::Info,
                    OutputInterface::VERBOSITY_DEBUG => Level::Debug,
                ] as $verbosity => $threshold) {
                    $handler->setOutput(new BufferedOutput($verbosity));
                    foreach (Level::cases() as $level) {
                        $record = new LogRecord(new \DateTimeImmutable(), 'app', $level, 'Test message');
                        $this->assertSame(
                            $level->value >= $threshold->value,
                            $handler->isHandling($record),
                            "Console verbosity $verbosity at level {$level->name}"
                        );
                    }
                }
                continue;
            }

            // FingersCrossedHandler accepts all levels for buffering. Check the underlying stream.
            if ($handler instanceof FingersCrossedHandler) {
                $handler = $handler->getHandler();
            }
            // Stream handlers use the portal setting. Check all levels for the expected cutoff.
            foreach (Level::cases() as $level) {
                $record = new LogRecord(new \DateTimeImmutable(), 'app', $level, 'Test message');
                $this->assertSame($debug || $level->value >= Level::Warning->value, $handler->isHandling($record));
            }
        }
    }

    /**
     * Cover each configured environment and both INI spellings that enable debug logging.
     */
    public static function loggingModes(): iterable
    {
        foreach (['dev', 'test', 'prod'] as $environment) {
            yield "$environment off" => [$environment, 'off', false];
            yield "$environment on" => [$environment, 'on', true];
            yield "$environment quoted on" => [$environment, '"on"', true];
        }
    }
}

/**
 * Boots XDMoD's real container with fixture-specific INI, cache, and log paths.
 *
 * Tests inspect the configured handlers and compiled service arguments
 * through public aliases. Instances that share a fixture directory also
 * share a cache so the tests can model successive requests.
 */
class PortalSettingsEnvVarProcessorKernel extends Kernel
{
    // A fresh kernel can reuse the compiled container without calling build().
    public bool $containerWasBuilt = false;

    /**
     * Accept a test-local fixture directory and select the application's environment.
     * Disable Symfony kernel debug mode so tests can exercise production-style container cache reuse.
     */
    public function __construct(private string $fixtureDirectory, string $environment = 'prod')
    {
        parent::__construct($environment, false);
    }

    /**
     * Override Symfony's cache path to keep compiled files inside the fixture.
     * Fresh kernels using the same fixture directory can reuse its compiled container.
     */
    public function getCacheDir(): string
    {
        return $this->fixtureDirectory . '/cache';
    }

    /**
     * Keeps a compiled class unique to one fixture and stable across its kernel boots.
     */
    protected function getContainerClass(): string
    {
        // PHP retains dumped classes after their fixture directories are removed.
        return parent::getContainerClass() . '_' . hash('sha256', $this->fixtureDirectory);
    }

    /**
     * Override Symfony's log path so the tests can inspect and clean up their own output.
     */
    public function getLogDir(): string
    {
        return $this->fixtureDirectory . '/logs';
    }

    /**
     * Extend the application container build with fixture-specific wiring.
     * Record that a build occurred so tests can distinguish compilation from cache reuse.
     */
    protected function build(ContainerBuilder $container): void
    {
        // Mark only actual builds so tests can detect whether a later boot reused the cache.
        $this->containerWasBuilt = true;
        parent::build($container);

        // Apply fixture paths and expose test consumers while compiling the application services.
        $container->addCompilerPass(
            new class($this->fixtureDirectory) implements CompilerPassInterface {
                /**
                 * Pass the fixture path into the compiler pass so it can configure test-local files.
                 */
                public function __construct(private string $directory)
                {
                }

                /**
                 * Implement the compiler pass hook to redirect INI and log paths and expose
                 * test consumers while retaining the application's processor and handler wiring.
                 */
                public function process(ContainerBuilder $container): void
                {
                    // Point the real INI service at the fixture and expose the configured application logger.
                    $container->setParameter('log_dir', $this->directory . '/logs');
                    $container->getDefinition(IniConfiguration::class)
                        ->setArgument('$iniFilePath', $this->directory . '/portal_settings.ini');
                    $container->setAlias('test.logger', 'monolog.logger')->setPublic(true);
                    $container->setAlias('test.deprecation_logger', 'monolog.logger.deprecation')->setPublic(true);

                    // Production uses a separate exceptions file handler. Capture its stderr stream locally too.
                    $fileHandlerId = 'monolog.handler.main';
                    if ($container->hasDefinition('monolog.handler.file')) {
                        $fileHandlerId = 'monolog.handler.file';
                        $container->getDefinition('monolog.handler.main')
                            ->replaceArgument(0, $this->directory . '/logs/stderr.log');
                    }

                    // Capture stderr streams and preserve the configured filename for file streams.
                    $fileHandlerIds = [$fileHandlerId];
                    if ($container->hasDefinition('monolog.handler.deprecation')) {
                        $fileHandlerIds[] = 'monolog.handler.deprecation';
                    }
                    foreach ($fileHandlerIds as $id) {
                        $fileHandler = $container->getDefinition($id);
                        $path = $fileHandler->getArgument(0);
                        $filename = $path === 'php://stderr' ? 'stderr.log' : basename($path);
                        $fileHandler->replaceArgument(0, $this->directory . '/logs/' . $filename);
                    }
                    // Keep env expressions in public test consumers so assertions exercise compiled service arguments.
                    $container->register('test.portal_settings', ArrayObject::class)
                        ->setArguments([[
                            'title' => '%env(portal_settings:general.title)%',
                            'debug_mode' => '%env(portal_settings:general.debug_mode)%',
                            'module' => '%env(portal_settings:module.name)%',
                            'items' => '%env(portal_settings:module.items)%',
                        ]])
                        ->setPublic(true);
                    // Isolate the malformed expression so it is resolved only when this consumer is requested.
                    $container->register('test.malformed_portal_setting', ArrayObject::class)
                        ->setArguments([['%env(portal_settings:title)%']])
                        ->setPublic(true);
                }
            }
        );
    }
}
