<?php

declare(strict_types=1);

namespace IntegrationTests\TestHarness;


use FilesystemIterator;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Creates an isolated project root for testing plain .env loading.
 */
final class PlainDotenvProject
{
    public static function create(string $directory, string $dotenv = "APP_ENV=prod\nAPP_SECRET=explicit-test-value\n"): void
    {
        $filesystem = new Filesystem();
        $filesystem->dumpFile($directory . '/.env', $dotenv);

        foreach (['classes', 'config', 'libraries', 'src', 'templates', 'composer.json'] as $path) {
            $filesystem->symlink(BASE_DIR . '/' . $path, $directory . '/' . $path);
        }

        $filesystem->mkdir([$directory . '/configuration', $directory . '/vendor']);
        foreach (new FilesystemIterator(CONFIG_DIR) as $entry) {
            $destination = $directory . '/configuration/' . $entry->getFilename();
            if (in_array($entry->getFilename(), ['constants.php', 'linker.php'], true)) {
                // These files derive the project and configuration paths from __DIR__.
                $filesystem->copy($entry->getPathname(), $destination);
            } else {
                $filesystem->symlink($entry->getPathname(), $destination);
            }
        }

        foreach (['bin/console', 'bin/xdmod-admin', 'html/index.php', 'vendor/autoload.php', 'vendor/autoload_runtime.php'] as $path) {
            // The entry points and generated autoloaders must resolve their own paths inside the fixture.
            $filesystem->copy(BASE_DIR . '/' . $path, $directory . '/' . $path);
        }

        $filesystem->mirror(BASE_DIR . '/vendor/composer', $directory . '/vendor/composer');
        foreach (new FilesystemIterator(BASE_DIR . '/vendor') as $entry) {
            if ($entry->isDir() && $entry->getFilename() !== 'composer') {
                $filesystem->symlink($entry->getPathname(), $directory . '/vendor/' . $entry->getFilename());
            }
        }
    }
}
