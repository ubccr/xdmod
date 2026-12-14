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
    /**
     * Builds a disposable project with a valid application_secret in its base
     * portal settings and no secret in .env. The tests can control the secret
     * and add overrides without editing the checkout's configuration.
     */
    public static function createWithPortalSecret(string $directory, string $secret): void
    {
        self::create($directory, "APP_ENV=prod\n");

        $filesystem = new Filesystem();
        $settings = $directory . '/configuration/portal_settings.ini';
        $originalSettings = file_get_contents($settings);
        if ($originalSettings === false) {
            throw new \RuntimeException('Could not read the portal settings fixture.');
        }
        $contents = preg_replace(
            '/^application_secret[ \t]*=.*$/m',
            'application_secret = "' . $secret . '"',
            $originalSettings,
            1,
            $replacements
        );
        if ($contents === null || $replacements !== 1) {
            throw new \RuntimeException('The portal settings fixture must declare application_secret.');
        }

        // Replace the fixture symlinks before writing settings or overrides.
        $filesystem->remove([$settings, $directory . '/configuration/portal_settings.d']);
        $filesystem->dumpFile($settings, $contents);
        $filesystem->mkdir($directory . '/logs');
    }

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
