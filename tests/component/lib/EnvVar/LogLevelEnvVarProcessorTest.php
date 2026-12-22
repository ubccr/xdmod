<?php

declare(strict_types=1);

namespace ComponentTests\EnvVar;

use ArrayObject;
use CCR\Configuration\IniConfiguration;
use CCR\DependencyInjection\XdmodEnvPlaceholderParameterBag;
use CCR\EnvVar\LogLevelEnvVarProcessor;
use CCR\EnvVar\PortalSettingsEnvVarProcessor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\RegisterEnvVarProcessorsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Exercises the Symfony env processor chain that derives a Monolog level
 * from the portal's general.debug_mode setting.
 *
 * Each test compiles a small container with a real INI fixture and both
 * processors. This covers how the INI reader supplies values to PHP's boolean
 * filter and verifies that configuration lookup errors reach callers.
 */
class LogLevelEnvVarProcessorTest extends TestCase
{
    private string $directory;

    /**
     * Assigns each test invocation a unique directory for its INI fixture.
     */
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/xdmod-log-level-' . bin2hex(random_bytes(8));
    }

    /**
     * Removes the INI fixture after each test invocation.
     */
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /**
     * Verifies that the chained expression returns debug or warning for each
     * supported INI input. The cases exercise the values actually produced by
     * the INI reader, including quoted strings and unquoted boolean keywords.
     *
     * @dataProvider debugModes
     */
    public function testResolvesLogLevelFromPortalSettings(string $setting, string $expectedLevel): void
    {
        // Compile the consumer with this case's INI setting to exercise both processors.
        $container = $this->buildContainer($setting);

        // Read the resolved service argument that would supply a log level.
        $this->assertSame($expectedLevel, $container->get('test.log_level')['level']);
    }

    /**
     * Supplies raw INI assignments and their expected log levels, including
     * case and whitespace handling, false values, and an array input.
     */
    public static function debugModes(): iterable
    {
        yield 'unquoted on parsed as one' => ['debug_mode = on', 'debug'];
        yield 'quoted on' => ['debug_mode = "on"', 'debug'];
        yield 'explicit string one' => ['debug_mode = "1"', 'debug'];
        yield 'unquoted off parsed as empty' => ['debug_mode = off', 'warning'];
        yield 'quoted off' => ['debug_mode = "off"', 'warning'];
        yield 'zero' => ['debug_mode = "0"', 'warning'];
        yield 'empty string' => ['debug_mode = ""', 'warning'];
        yield 'uppercase quoted on' => ['debug_mode = "ON"', 'debug'];
        yield 'quoted on with surrounding spaces' => ['debug_mode = " on "', 'debug'];
        yield 'truthy quoted text' => ['debug_mode = "true"', 'debug'];
        yield 'array containing on' => ['debug_mode[] = "on"', 'warning'];
    }

    /**
     * Verifies that a missing debug_mode surfaces the INI reader's lookup
     * error. The message identifies the missing option and its section so
     * an incomplete configuration can be diagnosed.
     */
    public function testPropagatesMissingSettingError(): void
    {
        // Compilation resolves the expression, so register the exception expectations first.
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("Option 'debug_mode' does not exist in section 'general'");

        // Keep the general section present so the lookup fails on the missing option.
        $this->buildContainer('title = "Test portal"');
    }

    /**
     * Builds and compiles a minimal container that resolves the same dotted
     * processor chain used by the application's logging configuration.
     */
    private function buildContainer(string $setting): ContainerBuilder
    {
        // Write the raw assignment so the INI reader controls how the value is parsed.
        $iniFile = $this->directory . '/portal_settings.ini';
        (new Filesystem())->dumpFile($iniFile, "[general]\n$setting\n");

        // Wire the dotted placeholder bag, INI reader, and both env processors.
        $container = new ContainerBuilder(new XdmodEnvPlaceholderParameterBag());
        $container->addCompilerPass(new RegisterEnvVarProcessorsPass());
        $container->register(IniConfiguration::class)
            ->setArguments([$iniFile]);
        $container->register(PortalSettingsEnvVarProcessor::class)
            ->setArguments([new Reference(IniConfiguration::class)])
            ->addTag('container.env_var_processor');
        $container->register(LogLevelEnvVarProcessor::class)
            ->addTag('container.env_var_processor');
        // Expose a consumer so the test can inspect the resolved service argument.
        $container->register('test.log_level', ArrayObject::class)
            ->setArguments([['level' => '%env(xdmod_log_level:portal_settings:general.debug_mode)%']])
            ->setPublic(true);
        // Resolve env placeholders during compilation so both tests use the same lookup path.
        $container->compile(true);

        return $container;
    }
}
