<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Drupal;

use ActiveDrupal\Drupal\Drush;
use ActiveDrupal\Host\Shell;
use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\TestCase;

final class DrushTest extends TestCase
{
    use TempDirTrait;

    private const REPORT = '<?php echo json_encode(["script" => __FILE__, "arguments" => array_slice($argv, 1), "php" => trim((string) shell_exec("command -v php")), "php_runs" => trim((string) shell_exec("php -r \'echo PHP_VERSION;\'")), "env" => getenv("ACTIVE_DRUPAL_ENV_FILE"), "pwd" => getenv("PWD")]);';

    private function release(string ...$files): string
    {
        $release = $this->tempDir() . '/release-' . bin2hex(random_bytes(3));
        foreach ($files as $file) {
            if (!is_dir(dirname($release . $file))) {
                mkdir(dirname($release . $file), 0755, true);
            }
            file_put_contents($release . $file, str_ends_with($file, '.php') ? self::REPORT : "#!/usr/bin/env sh\necho this is the shell script Composer writes\n");
        }

        return $release;
    }

    public function testStartsThePhpFileOfDrushAndNotComposersShellScript(): void
    {
        $release = $this->release('/vendor/bin/drush', '/vendor/bin/drush.php', '/vendor/drush/drush/drush.php');
        $drush = new Drush(new Shell(), PHP_BINARY);

        $result = $drush->mustRun($release, '/somewhere/env.php', 'https://example.com', ['status', '--field=x'], false);

        $report = json_decode($result->output, true);
        self::assertSame($release . '/vendor/bin/drush.php', $report['script']);
        self::assertSame(['--root=' . $release . '/web', '--no-interaction', '--uri=https://example.com', 'status', '--field=x'], $report['arguments']);
        self::assertSame('/somewhere/env.php', $report['env']);
        self::assertSame($release, $report['pwd'], 'Drush takes its working directory from PWD.');
    }

    public function testFallsBackToThePackageItselfAndTellsWhenDrushIsMissing(): void
    {
        $release = $this->release('/vendor/bin/drush', '/vendor/drush/drush/drush.php');
        $report = json_decode((new Drush(new Shell(), PHP_BINARY))->mustRun($release, '/e', null, ['status'], false)->output, true);
        self::assertSame($release . '/vendor/drush/drush/drush.php', $report['script']);

        $this->expectExceptionMessage('composer require drush/drush');
        (new Drush(new Shell(), PHP_BINARY))->run($this->release('/web/index.php'), '/e', null, ['status'], false);
    }

    public function testFurtherDrushProcessesFindTheSamePhpOnThePath(): void
    {
        $release = $this->release('/vendor/bin/drush.php');
        $pathDir = $this->tempDir() . '/bin/path';
        // A PHP that is not the first "php" on the PATH, as on a host with several versions.
        $other = $this->tempDir() . '/php-other';
        symlink(PHP_BINARY, $other);

        $report = json_decode((new Drush(new Shell(), $other, $pathDir))->mustRun($release, '/e', null, ['deploy'], false)->output, true);

        self::assertSame($pathDir . '/php', $report['php']);
        self::assertSame(PHP_VERSION, $report['php_runs']);
        self::assertStringContainsString("exec '" . $other . "'", (string) file_get_contents($pathDir . '/php'));
        self::assertFalse(is_link($pathDir . '/php'), 'Hosts may forbid links to files of another owner.');
        self::assertSame('0700', substr(sprintf('%o', fileperms($pathDir . '/php')), -4));

        // Asking again with another PHP replaces the command.
        (new Drush(new Shell(), PHP_BINARY, $pathDir))->mustRun($release, '/e', null, ['deploy'], false);
        self::assertStringContainsString("exec '" . PHP_BINARY . "'", (string) file_get_contents($pathDir . '/php'));
        self::assertSame(['php'], array_values(array_diff((array) scandir($pathDir), ['.', '..'])));
    }

    /**
     * @param list<string> $arguments
     * @param list<string> $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('commandsForDr')]
    public function testDrush15RunsAsDrWithItsOwnOptions(array $arguments, array $expected): void
    {
        $release = $this->drush15();
        $report = json_decode((new Drush(new Shell(), PHP_BINARY))->mustRun($release, '/e', 'https://example.com', $arguments, false)->output, true);

        self::assertSame($release . '/vendor/bin/dr', $report['script']);
        self::assertSame(['--no-interaction', '--url=https://example.com', ...str_replace('%release%', $release, $expected)], $report['arguments']);
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function commandsForDr(): iterable
    {
        yield 'no --yes, which "deploy" refuses' => [['deploy', '--yes'], ['deploy']];
        yield 'other options stay' => [['sql:sanitize', '-y', '--sanitize-email=no'], ['sql:sanitize', '--sanitize-email=no']];
        yield 'renamed option' => [['--uri=https://other.example', 'user:login'], ['--url=https://other.example', 'user:login']];
        yield 'script of the project' => [['php:script', 'scripts/content.php'], ['php:script', '%release%/scripts/content.php']];
        yield 'script elsewhere' => [['php:script', '/toolkit/align.php'], ['php:script', '/toolkit/align.php']];
        yield 'code is not touched' => [['php:eval', 'print "--yes";'], ['php:eval', 'print "--yes";']];
    }

    public function testDrush15InstallsSitesWithTheScriptOfTheToolkit(): void
    {
        // Not a Drupal site, so the script refuses. That it answers is what counts here.
        $result = (new Drush(new Shell(), PHP_BINARY))->run($this->drush15(), '/e', null, ['site:install', '--existing-config', '--yes'], false);

        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('--root must name the web root of a Drupal site', $result->errorOutput);
    }

    public function testShellScriptIsNeverTakenForDrush(): void
    {
        // PHP would print the script and report success, and the deploy would go on without its database updates.
        $drush = new Drush(new Shell(), PHP_BINARY);
        $release = $this->release('/vendor/bin/drush');
        self::assertStringContainsString('no Drush that can be run', (string) $drush->problem($release));

        $this->expectExceptionMessage('no Drush that can be run');
        $drush->run($release, '/e', null, ['deploy'], false);
    }

    public function testDrNeedsTheRuntimeOfSymfony(): void
    {
        $drush = new Drush(new Shell(), PHP_BINARY);
        $release = $this->drush15();
        self::assertStringContainsString('symfony/runtime', (string) $drush->problem($release));

        file_put_contents($release . '/vendor/autoload_runtime.php', '<?php');
        self::assertNull($drush->problem($release));
        self::assertNull($drush->problem($this->release('/vendor/bin/drush', '/vendor/bin/drush.php')), 'Drush 13 does not need it.');
    }

    private function drush15(): string
    {
        // "drush" is only a script that says to call "dr" instead.
        $release = $this->release('/vendor/bin/drush', '/vendor/drush/drush/drush', '/vendor/bin/dr', '/scripts/content.php');
        file_put_contents($release . '/vendor/bin/dr', "#!/usr/bin/env php\n" . self::REPORT);

        return $release;
    }
}
