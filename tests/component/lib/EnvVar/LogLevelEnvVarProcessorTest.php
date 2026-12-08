<?php

declare(strict_types=1);

namespace ComponentTests\EnvVar;

use ArrayObject;
use CCR\Configuration\IniConfiguration;
use CCR\EnvVar\LogLevelEnvVarProcessor;
use CCR\EnvVar\PortalSettingsEnvVarProcessor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\RegisterEnvVarProcessorsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Resolve the chained processors through Symfony using a real INI fixture.
 *
 * Note, we do not use a custom Kernel for these tests as we are only exercising the logic of the `LogLevelEnvVarProcessor`.
 * This is unlike `PortalSettingsEnvVarProcessor`, which tests behavior across requests, which necessitates the use of a
 * custom Kernel.
 */
class LogLevelEnvVarProcessorTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/xdmod-log-level-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /**
     * Verify the two accepted debug values and the warning fallback for other inputs the INI reader can return.
     *
     * @dataProvider debugModes
     */
    public function testResolvesLogLevelFromPortalSettings(string $setting, string $expectedLevel): void
    {
        $container = $this->buildContainer($setting);

        $this->assertSame($expectedLevel, $container->get('test.log_level')['level']);
    }

    public static function debugModes(): iterable
    {
        yield 'unquoted on parsed as one' => ['debug_mode = on', 'debug'];
        yield 'quoted on' => ['debug_mode = "on"', 'debug'];
        yield 'explicit string one' => ['debug_mode = "1"', 'debug'];
        yield 'unquoted off parsed as empty' => ['debug_mode = off', 'warning'];
        yield 'quoted off' => ['debug_mode = "off"', 'warning'];
        yield 'zero' => ['debug_mode = "0"', 'warning'];
        yield 'empty string' => ['debug_mode = ""', 'warning'];
        yield 'uppercase quoted on' => ['debug_mode = "ON"', 'warning'];
        yield 'quoted on with surrounding spaces' => ['debug_mode = " on "', 'warning'];
        yield 'truthy quoted text' => ['debug_mode = "true"', 'warning'];
        yield 'array containing on' => ['debug_mode[] = "on"', 'warning'];
    }

    /**
     * Verify that a missing setting surfaces the underlying lookup error.
     */
    public function testPropagatesMissingSettingError(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("Option 'debug_mode' does not exist in section 'general'");
        $this->buildContainer('title = "Test portal"');
    }

    /**
     * Register the real processors and a public consumer of the chained env expression.
     */
    private function buildContainer(string $setting): ContainerBuilder
    {
        $iniFile = $this->directory . '/portal_settings.ini';
        (new Filesystem())->dumpFile($iniFile, "[general]\n$setting\n");

        $container = new ContainerBuilder();
        $container->addCompilerPass(new RegisterEnvVarProcessorsPass());
        $container->register(IniConfiguration::class)
            ->setArguments([$iniFile]);
        $container->register(PortalSettingsEnvVarProcessor::class)
            ->setArguments([new Reference(IniConfiguration::class)])
            ->addTag('container.env_var_processor');
        $container->register(LogLevelEnvVarProcessor::class)
            ->addTag('container.env_var_processor');
        $container->register('test.log_level', ArrayObject::class)
            ->setArguments([['level' => '%env(xdmod_log_level:portal_settings:general_debug_mode)%']])
            ->setPublic(true);
        $container->compile(true);

        return $container;
    }
}
