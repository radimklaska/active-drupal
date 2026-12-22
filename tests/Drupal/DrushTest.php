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
}
