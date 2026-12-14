<?php

declare(strict_types=1);

namespace UnitTests\EnvVar;

use ArrayObject;
use CCR\Configuration\IniConfiguration;
use CCR\DependencyInjection\XdmodContainerBuilder;
use CCR\DependencyInjection\XdmodEnvPlaceholderParameterBag;
use CCR\EnvVar\LogLevelEnvVarProcessor;
use CCR\EnvVar\PortalSettingsEnvVarProcessor;
use Monolog\Level;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Component\DependencyInjection\Compiler\RegisterEnvVarProcessorsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Exercises dotted portal setting selectors through Symfony's container.
 *
 * The tests cover direct lookups, built-in processor chains, and a Monolog
 * handler loaded from a PHP container dump. Together they check both placeholder
 * resolution during compilation and the runtime path used after cache warmup.
 * The Monolog case guards against an unresolved placeholder reaching the
 * handler as its log level.
 */
class DottedPortalSettingsEnvVarTest extends TestCase
{
    private string $fixtureDirectory;

    /**
     * Assigns a unique fixture directory for this test invocation.
     */
    protected function setUp(): void
    {
        $this->fixtureDirectory = sys_get_temp_dir() . '/xdmod-dotted-env-' . bin2hex(random_bytes(8));
    }

    /**
     * Removes the INI fixture and any container dump produced by the test.
     */
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->fixtureDirectory);
    }

    /**
     * Verifies the exact value and PHP type produced by each env expression.
     *
     * A public service consumes each expression through the compiled container.
     * This exercises the dotted lookup alongside Symfony's built-in processors
     * and checks that a regular env expression still resolves through the same
     * container.
     *
     * @dataProvider expressions
     */
    public function testResolvesEnvExpression(string $expression, string|bool|int $expected): void
    {
        // Use a real INI fixture and give the regular env expression a predictable fallback.
        $container = $this->createContainer();
        $container->setParameter('env(XDMOD_TEST_DOTTED_PORTAL_SETTINGS_BOOL)', '0');

        // Expose a service argument so Symfony resolves the expression through its DI pipeline.
        $container->register('test.result', ArrayObject::class)
            ->setArguments([['value' => $expression]])
            ->setPublic(true);

        // Resolve env placeholders during compilation to compare the processed value and type.
        $container->compile(true);

        self::assertSame($expected, $container->get('test.result')['value']);
    }

    /**
     * Verifies that a dumped Symfony container builds a Monolog handler with a
     * log level and file path resolved from the portal INI fixture.
     *
     * This follows the production cache path. Symfony processes the bundle
     * configuration, writes the container to PHP, and resolves the env
     * expressions when the generated container constructs the handler.
     */
    public function testDumpedMonologHandlerResolvesDottedPortalSetting(): void
    {
        // Reproduce the application wiring for a chained level expression and a fixture-local log directory.
        $container = $this->createContainer();
        $container->register(LogLevelEnvVarProcessor::class)->addTag('container.env_var_processor');
        $container->setParameter('xdmod.log_level', '%env(xdmod_log_level:portal_settings:general.debug_mode)%');
        $container->setParameter('kernel.logs_dir', $this->fixtureDirectory);

        // Load the real bundle configuration so its extension pass processes the dotted path and level parameter.
        $bundle = new MonologBundle();
        $container->registerExtension($bundle->getContainerExtension());
        $bundle->build($container);
        $container->loadFromExtension('monolog', [
            'handlers' => [
                'portal' => [
                    'type' => 'stream',
                    'path' => '%kernel.logs_dir%/%env(portal_settings:general.exceptions_logfile)%',
                    'level' => '%xdmod.log_level%',
                ],
            ],
        ]);
        // Expose the handler for inspection and defer env resolution until the dumped container uses it.
        $container->setAlias('test.portal_handler', 'monolog.handler.portal')->setPublic(true);
        $container->compile();

        // Write and load the PHP cache with a unique class name for this test run.
        $class = 'DottedPortalSettingsContainer' . bin2hex(random_bytes(8));
        $path = $this->fixtureDirectory . '/container.php';
        (new Filesystem())->dumpFile($path, (new PhpDumper($container))->dump(['class' => $class]));
        require $path;

        // Fetching the handler triggers runtime resolution of both INI settings.
        $dumpedContainer = new $class();
        $handler = $dumpedContainer->get('test.portal_handler');
        self::assertSame(Level::Debug, $handler->getLevel());
        self::assertSame($this->fixtureDirectory . '/portal.log', $handler->getUrl());
    }

    /**
     * Supplies direct and chained dotted lookups, plus a regular env expression
     * as a control. Expected values include the types returned by the processors.
     */
    public static function expressions(): iterable
    {
        yield 'dotted lookup' => ['%env(portal_settings:general.debug_mode)%', '1'];
        yield 'bool processor' => ['%env(bool:portal_settings:general.debug_mode)%', true];
        yield 'key processor' => ['%env(key:1:portal_settings:general.items)%', 'second'];
        yield 'multiple built-in processors' => ['%env(int:bool:portal_settings:general.debug_mode)%', 1];
        yield 'ordinary env var' => ['%env(bool:XDMOD_TEST_DOTTED_PORTAL_SETTINGS_BOOL)%', false];
    }

    /**
     * Creates an uncompiled container with the application's dotted-selector
     * support and an isolated INI file for both test paths.
     */
    private function createContainer(): ContainerBuilder
    {
        // Provide a scalar, an array, and a log filename for the expression and handler cases.
        $iniFile = $this->fixtureDirectory . '/portal_settings.ini';
        (new Filesystem())->dumpFile($iniFile, <<<'INI'
            [general]
            debug_mode = "1"
            items[] = "first"
            items[] = "second"
            exceptions_logfile = "portal.log"
            INI);

        // Register the real INI reader and portal processor so Symfony resolves the fixture values.
        $container = new XdmodContainerBuilder(new XdmodEnvPlaceholderParameterBag());
        $container->addCompilerPass(new RegisterEnvVarProcessorsPass());
        $container->register(IniConfiguration::class)
            ->setArguments([$iniFile]);
        $container->register(PortalSettingsEnvVarProcessor::class)
            ->setArguments([new Reference(IniConfiguration::class)])
            ->addTag('container.env_var_processor');

        return $container;
    }
}
