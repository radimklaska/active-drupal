<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Scripts;

use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Takes and compares pictures of a tiny site. Needs "runner-visual.sh prepare"
 * to have been run; skipped otherwise.
 */
final class RunnerVisualTest extends TestCase
{
    use TempDirTrait {
        tearDown as private removeTempDir;
    }

    private const PASSWORD = 'visitor:not-for-reports';

    /** @var list<Process> */
    private array $servers = [];

    protected function setUp(): void
    {
        if (!is_dir(dirname(__DIR__, 2) . '/visual/node_modules')) {
            self::markTestSkipped('Playwright is not installed.');
        }
        file_put_contents($this->tempDir() . '/site.php', <<<'PHP'
            <?php
            $after = getenv('VERSION') === 'after';
            $given = ($_SERVER['PHP_AUTH_USER'] ?? '') . ':' . ($_SERVER['PHP_AUTH_PW'] ?? '');
            if (getenv('PASSWORD') && $given !== getenv('PASSWORD')) {
                header('WWW-Authenticate: Basic realm="test"');
                http_response_code(401);
                return;
            }
            $path = $_SERVER['REQUEST_URI'];
            if ($path === ($after ? '/gone' : '/new')) {
                http_response_code(404);
                return;
            }
            // As shared hosting does: the first request for a style sheet is turned away.
            if (str_starts_with($path, '/style.css')) {
                $seen = __DIR__ . '/seen-' . getenv('VERSION');
                if (!is_file($seen)) {
                    touch($seen);
                    http_response_code(429);
                    return;
                }
                header('Content-Type: text/css');
                echo 'h1 { font-size: 90px; }';
                return;
            }
            echo '<link rel="stylesheet" href="/style.css">';
            $color = $after && $path === '/changed' ? 'red' : 'blue';
            echo "<h1 style='color: $color'>$path</h1><p class='release'>", str_repeat('release<br>', $after ? 3 : 1), '</p><div style="height: 2000px"></div>';
            PHP);
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->stop(1);
        }
        $this->removeTempDir();
    }

    private function serve(string $version): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $server = new Process([PHP_BINARY, '-S', $address, $this->tempDir() . '/site.php'], null, ['VERSION' => $version, 'PASSWORD' => $version === 'before' ? self::PASSWORD : '']);
        $server->start();
        $server->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'started'));
        $this->servers[] = $server;

        return 'http://' . $address;
    }

    public function testChangedAndMissingPagesAreReportedAndThePasswordIsNot(): void
    {
        $plan = [
            'project' => 'demo', 'environment' => 'dev', 'type' => 'development', 'url' => 'https://dev.example.com', 'protect' => true,
            'php' => 'php', 'domain' => 'example.com', 'production' => null, 'production_url' => null, 'paths' => ['project_root' => 'active-drupal/demo'],
            'database' => ['provision' => 'manual', 'prefix' => 'demo', 'type' => 'mariadb114'],
            'visual' => ['paths' => ['/', '/changed', '/gone', '/new'], 'ignore' => ['.release'], 'max_diff_pixels' => 100],
        ];
        $file = $this->tempDir() . '/plan.json';
        $output = $this->tempDir() . '/output';
        $root = dirname(__DIR__, 2);

        // The script insists on https, which the test site does not speak: take the first pictures without it.
        file_put_contents($file, json_encode(['url' => $this->serve('before')] + $plan));
        $take = new Process(['npx', 'playwright', 'test', '--update-snapshots=all'], $root . '/visual', [
            'VISUAL_PLAN' => $file, 'VISUAL_PICTURES' => $this->tempDir() . '/pictures', 'VISUAL_OUTPUT' => $output, 'PREVIEW_AUTH' => self::PASSWORD,
        ], null, 120);
        $take->run();
        self::assertSame(0, $take->getExitCode(), $take->getOutput() . $take->getErrorOutput());
        self::assertStringContainsString('/ is not complete (429 /style.css), trying again', $take->getOutput());
        self::assertStringNotContainsString('not-for-reports', (string) file_get_contents($output . '/result.json'));

        file_put_contents($file, json_encode($plan));
        $compare = new Process([$root . '/scripts/runner-visual.sh', 'compare', $file, $this->tempDir() . '/pictures'], null, [
            'VISUAL_URL' => $this->serve('after'), 'VISUAL_OUTPUT' => $output,
            'GITHUB_OUTPUT' => $this->tempDir() . '/outputs', 'GITHUB_STEP_SUMMARY' => $this->tempDir() . '/summary',
        ], null, 180);
        $compare->run();
        self::assertSame(0, $compare->getExitCode(), $compare->getOutput() . $compare->getErrorOutput());
        self::assertStringContainsString("result=different\n", (string) file_get_contents($this->tempDir() . '/outputs'));
        $summary = (string) file_get_contents($this->tempDir() . '/summary');
        // Desktop and phone each: "/" is the same, "/changed" and "/gone" are not, "/new" has no picture.
        self::assertStringContainsString('2 pages look the same, 4 look different, 2 had no earlier picture', $summary);
        self::assertStringContainsString('- `/gone` (phone)', $summary);
        self::assertFileExists($output . '/report/index.html');
    }
}
