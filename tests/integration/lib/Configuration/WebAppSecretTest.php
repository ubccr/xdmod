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

            $process = $this->runWebEntryPoint([
                'APP_DEBUG' => '1',
                'APP_RUNTIME' => 'WebAppSecretResponseProbeRuntime',
                'APP_SECRET' => $usePlainDotenv ? false : 'explicit-test-value',
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => $path,
                'HTTP_ACCEPT' => $accept,
                'SERVER_PROTOCOL' => 'HTTP/1.1',
            ], ['-d', 'auto_prepend_file=' . $probe], $project);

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
            $filesystem->remove($directory);
        }
    }

    public static function requestPaths(): iterable
    {
        yield 'web page' => ['/index.php', 'text/html'];
        yield 'REST endpoint' => ['/rest/v1.0/warehouse/dimensions', 'application/json'];
        yield 'web page with a plain .env value' => ['/index.php', 'text/html', true];
        yield 'REST endpoint with a plain .env value' => ['/rest/v1.0/warehouse/dimensions', 'application/json', true];
    }

    /**
     * Verifies that the kernel created by html/index.php resolves kernel.secret
     * from general.application_secret when APP_SECRET is unset.
     *
     * This catches regressions that reintroduce a dependency on APP_SECRET or
     * break the portal settings lookup in the compiled Symfony container.
     */
    public function testWebEntryPointReadsAppSecretFromPortalSettings(): void
    {
        // Use a unique override and a generated secret to distinguish the test
        // value from any application secret already configured in this checkout.
        $filesystem = new Filesystem();
        $id = bin2hex(random_bytes(8));
        $directory = sys_get_temp_dir() . '/xdmod-web-secret-' . $id;
        $override = CONFIG_DIR . '/portal_settings.d/zzzz-web-secret-test-' . $id . '.ini';
        $secret = bin2hex(random_bytes(24));

        try {
            $filesystem->dumpFile($override, "[general]\napplication_secret = \"$secret\"\n");

            // PHP prepends this probe in the child process. It registers a test
            // runtime that receives the kernel created by html/index.php, boots
            // it without routing a request, and compares the resolved secret
            // against the fixture. It reports only a match marker and exit code.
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
                            // Boot the kernel created by html/index.php and inspect it without routing a request.
                            return new \Symfony\Component\Runtime\Runner\ClosureRunner(static function () use ($application): int {
                                $application->boot();
                                $actual = $application->getContainer()->getParameter('kernel.secret');
                                if (!hash_equals(getenv('XDMOD_TEST_EXPECTED_SECRET'), $actual)) {
                                    return 1;
                                }

                                echo 'Portal secret matched';
                                return 0;
                            });
                        }
                    }
                });
                PHP_PROBE);

            // Start the real web entry point in a fresh process. The helper
            // removes inherited APP_SECRET, and debug mode checks cache freshness.
            $process = $this->runWebEntryPoint([
                'APP_DEBUG' => '1',
                'APP_RUNTIME' => 'WebAppSecretProbeRuntime',
                'XDMOD_TEST_EXPECTED_SECRET' => $secret,
            ], ['-d', 'auto_prepend_file=' . $probe]);

            // Require both a successful exit and confirmation that the probe ran.
            self::assertSame(0, $process->getExitCode(), 'The web kernel should load the secret from the portal override.');
            self::assertTrue(str_contains($process->getOutput(), 'Portal secret matched'), 'The web kernel probe must run.');
        } finally {
            // Remove the temporary probe and portal override even if the child fails.
            $filesystem->remove([$override, $directory]);
        }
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
