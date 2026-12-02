<?php

namespace UnitTests\Configuration;

use CCR\Configuration\IniConfiguration;
use PHPUnit\Framework\TestCase;
use Exception;
use ArgumentCountError;
use TypeError;

class IniConfigurationTest extends TestCase
{
    /**
     * The directory in which all temporary files will be created / stored. Cleaned up after each test.
     */
    private string $directory;

    /**
     * The temporary file each test will use.
     */
    private string $iniFile;

    /**
     * Create and seed initial temporary file.
     *
     * @return void
     * @throws \Random\RandomException
     */
    protected function setUp(): void
    {
        // Keep fixtures independent of installed configuration and concurrent runs.
        $this->directory = sys_get_temp_dir() . '/xdmod-ini-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        $this->iniFile = $this->directory . '/settings.ini';
        file_put_contents($this->iniFile, "[general]\ntitle = Original\nretained = Keep\n");
    }

    /**
     * Make sure to cleanup all temporary files / directories.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        // Restore permissions first so failed unreadable-file tests also clean up.
        foreach (glob($this->directory . '/settings.d/*') ?: [] as $file) {
            chmod($file, 0600);
            unlink($file);
        }
        if (is_dir($this->directory . '/settings.d')) {
            rmdir($this->directory . '/settings.d');
        }
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            chmod($file, 0600);
            unlink($file);
        }
        rmdir($this->directory);
    }

    private function createConfiguration(): IniConfiguration
    {
        return new IniConfiguration($this->iniFile);
    }

    /**
     * Create a new file in the settings.d directory for tests that exercise partial configuration files.
     *
     * @param string $name the name of the file to create
     * @param string $contents the content to use in the creation of the file.
     * @return string the path of the file created.
     */
    private function writeOverride(string $name, string $contents): string
    {
        $directory = $this->directory . '/settings.d';
        if (!is_dir($directory)) {
            mkdir($directory, 0700);
        }
        $path = $directory . '/' . $name;
        file_put_contents($path, $contents);
        return $path;
    }

    /**
     * Verify key and section retrieval without a .d directory, so overrides
     * remain optional for ordinary INI files.
     */
    public function testLoadsBaseFileWithoutOverrideDirectory(): void
    {
        $configuration = $this->createConfiguration();

        $this->assertSame('Original', $configuration->getConfigurationOption('general', 'title'));
        $expected = ['title' => 'Original', 'retained' => 'Keep'];
        $this->assertSame($expected, $configuration->getConfigurationSection('general'));
    }

    /**
     * Verify an existing but empty .d directory preserves the base configuration,
     * allowing installations to create the directory before adding module files.
     */
    public function testEmptyOverrideDirectoryLeavesBaseValuesIntact(): void
    {
        mkdir($this->directory . '/settings.d');

        $configuration = $this->createConfiguration();

        $this->assertSame('Original', $configuration->getConfigurationOption('general', 'title'));
        $this->assertSame('Keep', $configuration->getConfigurationOption('general', 'retained'));
    }

    /**
     * Verify a partial file adds a new section without altering unrelated sections,
     * supporting modules that contribute their own configuration namespaces.
     */
    public function testOverrideCanAddASection(): void
    {
        $this->writeOverride('module.ini', "[module]\nurl = https://example.org\n");

        $configuration = $this->createConfiguration();

        $this->assertSame('https://example.org', $configuration->getConfigurationOption('module', 'url'));
        $this->assertSame('Original', $configuration->getConfigurationOption('general', 'title'));
    }

    /**
     * Verify a partial can add a key without discarding existing section values,
     * preserving the legacy merge behavior used by module configuration.
     */
    public function testAddingAKeyInAnOverridePreservesExistingKeys(): void
    {
        $this->writeOverride('module.ini', "[general]\nadded = New\n");

        $configuration = $this->createConfiguration();

        $this->assertSame('New', $configuration->getConfigurationOption('general', 'added'));
        $this->assertSame(
            ['title' => 'Original', 'retained' => 'Keep', 'added' => 'New'],
            $configuration->getConfigurationSection('general')
        );
    }

    /**
     * Verify a partial takes precedence over a base value with the same section
     * and key, allowing local configuration to override shipped defaults.
     */
    public function testOverrideReplacesMatchingKey(): void
    {
        $this->writeOverride('module.ini', "[general]\ntitle = Replaced\n");

        $configuration = $this->createConfiguration();

        $this->assertSame('Replaced', $configuration->getConfigurationOption('general', 'title'));
    }

    /**
     * Verify overriding one key preserves omitted sibling keys, so a partial
     * only needs to specify the settings it intends to change.
     */
    public function testOverridePreservesSiblingKeys(): void
    {
        $this->writeOverride('module.ini', "[general]\ntitle = Replaced\n");

        $configuration = $this->createConfiguration();

        $this->assertSame(
            ['title' => 'Replaced', 'retained' => 'Keep'],
            $configuration->getConfigurationSection('general')
        );
        $this->assertSame('Keep', $configuration->getConfigurationOption('general', 'retained'));
    }

    /**
     * Verify filename order determines precedence even when files are created in
     * reverse order, so numbered module and local overrides behave predictably.
     */
    public function testLaterFilenameWinsRegardlessOfCreationOrder(): void
    {
        $this->writeOverride('20-local.ini', "[general]\ntitle = Local\n");
        $this->writeOverride('10-module.ini', "[general]\ntitle = Module\n");

        $configuration = $this->createConfiguration();

        $this->assertSame('Local', $configuration->getConfigurationOption('general', 'title'));
    }

    /**
     * Verify files without the .ini extension are not parsed, so that other
     * unrelated files in the override directory cannot break configuration loading.
     */
    public function testNonIniFilesAreIgnored(): void
    {
        $this->writeOverride('notes.txt', "This is not valid INI: [\n");

        $configuration = $this->createConfiguration();

        $this->assertSame('Original', $configuration->getConfigurationOption('general', 'title'));
    }

    /**
     * Verify absent sections raise an exception rather than returning fallback
     * values, making missing required configuration visible to callers.
     */
    public function testMissingSectionIsRejected(): void
    {
        $configuration = $this->createConfiguration();
        $this->expectException(Exception::class);
        $this->expectExceptionMessage("Undefined configuration section: 'missing'");

        $configuration->getConfigurationSection('missing');
    }

    /**
     * Verify an absent option in an existing section raises an exception naming
     * both the option and section, helping callers identify the missing setting.
     */
    public function testMissingOptionIsRejected(): void
    {
        $configuration = $this->createConfiguration();
        $this->expectException(Exception::class);
        $this->expectExceptionMessage("Option 'missing' does not exist in section 'general'");

        $configuration->getConfigurationOption('general', 'missing');
    }

    /**
     * Verify normal INI scanning produces the expected strings and arrays and that
     * empty strings and zero survive lookup without conversion or rejection.
     */
    public function testParsingPreservesStringsArraysAndFalseLikeValues(): void
    {
        file_put_contents($this->iniFile, "[values]\nempty = \"\"\nzero = 0\ndisabled = false\n"
            . "enabled = true\nnull_value = null\nitems[] = first\nitems[] = second\n");

        $configuration = $this->createConfiguration();

        foreach (['empty' => '', 'zero' => '0', 'disabled' => '', 'enabled' => '1', 'null_value' => ''] as $key => $value) {
            $this->assertSame($value, $configuration->getConfigurationOption('values', $key), $key);
        }
        $this->assertSame(['first', 'second'], $configuration->getConfigurationOption('values', 'items'));
    }

    /**
     * Verify a missing base file raises Exception identifying its path,
     * preventing silent startup with missing required configuration.
     */
    public function testMissingBaseFileIsRejected(): void
    {
        unlink($this->iniFile);
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Could not read settings file: ' . $this->iniFile);

        $this->createConfiguration();
    }

    /**
     * Verify malformed base and partial files raise a parsing exception naming
     * the offending path, so invalid overrides are not silently ignored.
     *
     * @dataProvider provideInvalidFiles
     */
    public function testInvalidFilesAreRejected(bool $override, string $contents): void
    {
        if ($override) {
            $path = $this->writeOverride('invalid.ini', $contents);
        } else {
            $path = $this->iniFile;
            file_put_contents($path, $contents);
        }

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Failed to parse settings file: ' . $path);

        // parse_ini_file emits a warning before returning false. Suppress only
        // that expected parser warning so the class's exception can be checked.
        set_error_handler(static function (int $severity, string $message) use ($path): bool {
            return $severity === E_WARNING
                && str_contains($message, 'syntax error')
                && str_contains($message, $path);
        });
        try {
            $this->createConfiguration();
        } finally {
            restore_error_handler();
        }
    }

    public static function provideInvalidFiles(): array
    {
        return [
            'malformed base' => [false, "[unterminated\n"],
            'malformed override' => [true, "[unterminated\n"],
        ];
    }

    /**
     * Verify an empty base file loads successfully but a lookup still rejects
     * an absent section, distinguishing empty configuration from parse failure.
     */
    public function testEmptyBaseFileIsAccepted(): void
    {
        file_put_contents($this->iniFile, '');
        $configuration = $this->createConfiguration();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("Undefined configuration section: 'general'");
        $configuration->getConfigurationSection('general');
    }

    /**
     * Verify an empty partial is a harmless no-op, allowing placeholder override
     * files without rejecting or erasing the base configuration.
     */
    public function testEmptyOverrideIsAcceptedWithoutChangingBaseValues(): void
    {
        $this->writeOverride('empty.ini', '');
        $configuration = $this->createConfiguration();

        $this->assertSame(['title' => 'Original', 'retained' => 'Keep'], $configuration->getConfigurationSection('general'));
    }

    /**
     * Verify empty-string and zero-string section names raise the documented
     * Exception, recording the validation imposed by empty().
     *
     * @dataProvider provideEmptySections
     */
    public function testEmptySectionIsRejectedWithException(string $section): void
    {
        $configuration = $this->createConfiguration();
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Configuration section not specified');

        $configuration->getConfigurationOption($section, 'title');
    }

    public static function provideEmptySections(): array
    {
        return ['empty string' => [''], 'zero string' => ['0']];
    }

    /**
     * @dataProvider provideEmptyOptions
     */
    public function testEmptyOptionIsRejected(string $option): void
    {
        file_put_contents($this->iniFile, "[general]\n0 = Zero\n");
        $configuration = $this->createConfiguration();
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Configuration option not specified');

        $configuration->getConfigurationOption('general', $option);
    }

    public static function provideEmptyOptions(): array
    {
        return ['empty string' => [''], 'zero string' => ['0']];
    }

    public function testOptionArgumentIsRequired(): void
    {
        $configuration = $this->createConfiguration();
        $this->expectException(ArgumentCountError::class);

        $configuration->getConfigurationOption('general');
    }

    public function testNullOptionIsRejected(): void
    {
        $configuration = $this->createConfiguration();
        $this->expectException(TypeError::class);

        $configuration->getConfigurationOption('general', null);
    }

    public function testUtilitiesUseCachedConfiguration(): void
    {
        $this->writeOverride('module.ini', "[module]\nurl = https://example.org\n");
        $configuration = $this->createConfiguration();
        $hadCache = array_key_exists('iniConfig', $GLOBALS);
        $originalCache = $GLOBALS['iniConfig'] ?? null;
        $GLOBALS['iniConfig'] = $configuration;

        try {
            unlink($this->iniFile);
            $this->assertSame('Original', \xd_utilities\getConfiguration('general', 'title'));
            $this->assertSame(
                ['url' => 'https://example.org'],
                \xd_utilities\getConfigurationSection('module')
            );
            $this->assertSame('https://example.org/', \xd_utilities\getConfigurationUrlBase('module', 'url'));
            $this->assertSame($configuration, $GLOBALS['iniConfig']);

            \xd_utilities\clearConfigurationCache();
            $this->assertNull($GLOBALS['iniConfig']);
        } finally {
            if ($hadCache) {
                $GLOBALS['iniConfig'] = $originalCache;
            } else {
                unset($GLOBALS['iniConfig']);
            }
        }
    }

    /**
     * Verify an existing instance still works after file deletion while constructing
     * another fails immediately, establishing eager loading and snapshot lifetime.
     */
    public function testConstructionLoadsImmediatelyAndExistingInstanceDoesNotReload(): void
    {
        $configuration = $this->createConfiguration();
        unlink($this->iniFile);

        $this->assertSame('Original', $configuration->getConfigurationOption('general', 'title'));
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Could not read settings file: ' . $this->iniFile);
        $this->createConfiguration();
    }

    /**
     * Verify unreadable base and partial files raise an exception naming the path,
     * preventing incomplete configuration from being used after permission errors.
     * Skip when the current user's privileges bypass the fixture's permissions.
     *
     * @dataProvider provideUnreadableFiles
     */
    public function testUnreadableFilesAreRejected(bool $override): void
    {
        $path = $override
            ? $this->writeOverride('unreadable.ini', "[module]\nvalue = test\n")
            : $this->iniFile;
        chmod($path, 0000);
        clearstatcache(true, $path);
        if (is_readable($path)) {
            $this->markTestSkipped('This user can read files despite removed read permissions.');
        }

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Could not read settings file: ' . $path);

        $this->createConfiguration();
    }

    public static function provideUnreadableFiles(): array
    {
        return ['base file' => [false], 'override file' => [true]];
    }

    /**
     * Verify edits affect newly constructed instances while existing instances keep
     * their original values, documenting when requests or workers see file changes.
     * NOTE: this verifies that changes to the file will be picked up on next request as the configuration is created
     * once per request cycle.
     */
    public function testExistingInstanceKeepsSnapshotWhileNewInstanceReadsChanges(): void
    {
        $configuration = $this->createConfiguration();
        file_put_contents($this->iniFile, "[general]\ntitle = Updated\n");

        $this->assertSame('Original', $configuration->getConfigurationOption('general', 'title'));
        $this->assertSame('Updated', $this->createConfiguration()->getConfigurationOption('general', 'title'));
    }
}
