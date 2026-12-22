<?php

declare(strict_types=1);

namespace IntegrationTests\Configuration;

use IntegrationTests\TestHarness\PlainDotenvProject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

class WebAppSecretTest extends TestCase
{
    /**
     * Verifies that ErrorController renders a JSON 500 when an APP_SECRET environment variable is set.
     *
     * The rejection enforces portal settings as the single source of the
     * application secret. Both entry URLs exercise the main-request listener
     * and Symfony's error-rendering subrequest.
     *
     * @dataProvider requestPaths
     */
    public function testWebEntryPointRejectsExplicitAppSecret(string $path, string $accept, bool $usePlainDotenv = false): void
    {
        // Use a disposable directory for the response probe and, when needed,
        // an isolated project whose plain .env is the source of APP_SECRET.
        $filesystem = new Filesystem();
        $directory = sys_get_temp_dir() . '/xdmod-http-status-' . bin2hex(random_bytes(8));
        $probe = $directory . '/status.php';
        $project = $usePlainDotenv ? $directory . '/project' : BASE_DIR;

        try {
            if ($usePlainDotenv) {
                PlainDotenvProject::create($project);
            }

            // Inspect the response from the real web kernel because CLI PHP
            // does not emit HTTP status lines or headers.
            $filesystem->dumpFile($probe, <<<'PHP_PROBE'
                <?php

                spl_autoload_register(static function (string $class): void {
                    if ($class !== 'WebAppSecretResponseProbeRuntime') {
                        return;
                    }

                    class WebAppSecretResponseProbeRuntime extends \CCR\Runtime\XdmodRuntime
                    {
                        public function getRunner(?object $application): \Symfony\Component\Runtime\RunnerInterface
                        {
                            return new \Symfony\Component\Runtime\Runner\ClosureRunner(static function () use ($application): string {
                                $request = \Symfony\Component\HttpFoundation\Request::createFromGlobals();
                                $response = $application->handle($request);

                                return json_encode([
                                    'status' => $response->getStatusCode(),
                                    'content_type' => $response->headers->get('Content-Type'),
                                    'body' => $response->getContent(),
                                ], JSON_THROW_ON_ERROR);
                            });
                        }
                    }
                });
                PHP_PROBE);

            // Set APP_SECRET in the process or let Dotenv load it from the
            // fixture. Pass request globals so both page and REST paths are tested.
            $process = $this->runWebEntryPoint([
                'APP_DEBUG' => '1',
                'APP_RUNTIME' => 'WebAppSecretResponseProbeRuntime',
                'APP_SECRET' => $usePlainDotenv ? false : 'explicit-test-value',
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => $path,
                'HTTP_ACCEPT' => $accept,
                'SERVER_PROTOCOL' => 'HTTP/1.1',
            ], ['-d', 'auto_prepend_file=' . $probe], $project);

            // Confirm the child renders the rejection as a JSON response and
            // reports where the application secret must be configured.
            self::assertSame(0, $process->getExitCode(), 'Symfony should render the exception as a response.');
            $response = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(500, $response['status']);
            self::assertSame('application/json', $response['content_type']);
            $body = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
            self::assertFalse($body['success']);
            self::assertSame(
                'APP_SECRET must be configured as general.application_secret in portal_settings.ini.',
                $body['message']
            );
        } finally {
            // Clean up the response probe and any project fixture after every case.
            $filesystem->remove($directory);
        }
    }

    public static function requestPaths(): iterable
    {
        // Cover both request types with each source of the rejected value.
        yield 'web page' => ['/index.php', 'text/html'];
        yield 'REST endpoint' => ['/rest/v1.0/warehouse/dimensions', 'application/json'];
        yield 'web page with a plain .env value' => ['/index.php', 'text/html', true];
        yield 'REST endpoint with a plain .env value' => ['/rest/v1.0/warehouse/dimensions', 'application/json', true];
    }

    /**
     * Verifies that the kernel created by html/index.php resolves kernel.secret
     * from portal settings and handles a request when APP_SECRET is unset.
     *
     * This catches regressions that reintroduce a dependency on APP_SECRET or
     * break the portal settings lookup in the compiled Symfony container.
     *
     * @dataProvider portalSecretSources
     */
    public function testWebEntryPointReadsAppSecretFromPortalSettings(bool $useOverride): void
    {
        // Give each case its own configuration and kernel cache so the resolved
        // secret can only come from that case's fixture.
        $filesystem = new Filesystem();
        $directory = sys_get_temp_dir() . '/xdmod-web-secret-' . bin2hex(random_bytes(8));
        $project = $directory . '/project';
        $secret = bin2hex(random_bytes(24));

        try {
            PlainDotenvProject::createWithPortalSecret($project, $secret);
            // Give the override a different value so this case proves that
            // portal_settings.d takes precedence over portal_settings.ini.
            if ($useOverride) {
                $secret = bin2hex(random_bytes(24));
                $override = $project . '/configuration/portal_settings.d/secret.ini';
                $filesystem->dumpFile($override, "[general]\napplication_secret = \"$secret\"\n");
            }

            // PHP prepends this probe in the child process. It registers a test
            // runtime that compares the resolved secret and exercises the main
            // request listener through the home route's OPTIONS handler.
            $probe = $directory . '/probe.php';
            $filesystem->dumpFile($probe, <<<'PHP_PROBE'
                <?php

                spl_autoload_register(static function (string $class): void {
                    if ($class !== 'WebAppSecretProbeRuntime') {
                        return;
                    }

                    class WebAppSecretProbeRuntime extends \CCR\Runtime\XdmodRuntime
                    {
                        public function getRunner(?object $application): \Symfony\Component\Runtime\RunnerInterface
                        {
                            return new \Symfony\Component\Runtime\Runner\ClosureRunner(static function () use ($application): int {
                                // Compare the resolved parameter inside the child
                                // process so the probe never prints the secret.
                                $application->boot();
                                $actual = $application->getContainer()->getParameter('kernel.secret');
                                if (!hash_equals(getenv('XDMOD_TEST_EXPECTED_SECRET'), $actual)) {
                                    return 1;
                                }

                                // The home route's OPTIONS handler checks that the
                                // request listener allows valid setup without rendering the portal.
                                $request = \Symfony\Component\HttpFoundation\Request::create('/', 'OPTIONS');
                                $response = $application->handle($request);
                                echo $response->getStatusCode();
                                return 0;
                            });
                        }
                    }
                });
                PHP_PROBE);

            // Run the actual web entry point with the fixture secret as the
            // expected value and the helper's default of an unset APP_SECRET.
            $process = $this->runWebEntryPoint([
                'APP_RUNTIME' => 'WebAppSecretProbeRuntime',
                'XDMOD_TEST_EXPECTED_SECRET' => $secret,
            ], ['-d', 'auto_prepend_file=' . $probe], $project);

            // A successful probe must resolve the secret and return HTTP 200.
            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            self::assertSame('200', $process->getOutput());
        } finally {
            // Remove the generated settings, cache, and probe even on failure.
            $filesystem->remove($directory);
        }
    }

    /**
     * Exercises both the base INI file and a portal_settings.d override so the
     * web kernel must resolve the secret using the configured override precedence.
     */
    public static function portalSecretSources(): iterable
    {
        yield 'portal_settings.ini' => [false];
        yield 'portal_settings.d override' => [true];
    }

    /**
     * Runs html/index.php in a fresh PHP process and returns the completed process
     * so the tests can inspect its exit code and output.
     *
     * Both cases exercise the real web bootstrap with a controlled environment.
     * The defaults clear inherited secret and runtime settings. Each case can
     * override those defaults to supply an explicit secret or install a probe
     * through PHP's command-line options.
     */
    private function runWebEntryPoint(array $environment, array $phpOptions = [], string $project = BASE_DIR): Process
    {
        // Keep PHP diagnostics on stderr so stdout contains only probe output.
        // The array union gives caller-supplied environment values precedence.
        $process = new Process(
            [PHP_BINARY, '-d', 'display_errors=stderr', ...$phpOptions, $project . '/html/index.php'],
            $project,
            $environment + [
                'APP_ENV' => 'prod',
                'APP_DEBUG' => '0',
                'APP_SECRET' => false,
                'APP_RUNTIME' => false,
                'APP_RUNTIME_OPTIONS' => false,
                'SYMFONY_DOTENV_VARS' => false,
            ]
        );
        $process->run();

        return $process;
    }
}
