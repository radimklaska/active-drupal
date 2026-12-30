<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Drupal;

use ActiveDrupal\Drupal\Dr;
use ActiveDrupal\Host\Shell;
use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\TestCase;

final class DrTest extends TestCase
{
    use TempDirTrait;

    private const REPORT = '<?php echo json_encode(["script" => __FILE__, "arguments" => array_slice($argv, 1), "php" => trim((string) shell_exec("command -v php")), "php_runs" => trim((string) shell_exec("php -r \'echo PHP_VERSION;\'")), "env" => getenv("ACTIVE_DRUPAL_ENV_FILE"), "pwd" => getenv("PWD")]);';

    /**
     * @param list<string> $without paths the release does not have
     */
    private function release(array $without = []): string
    {
        $release = $this->tempDir() . '/release-' . bin2hex(random_bytes(3));
        $files = [
            '/vendor/drush/drush/composer.json' => '{}',
            '/vendor/autoload_runtime.php' => '<?php',
            '/vendor/bin/dr' => "#!/usr/bin/env php\n" . self::REPORT,
            '/scripts/content.php' => '<?php',
        ];
        foreach (array_diff_key($files, array_flip($without)) as $file => $content) {
            if (!is_dir(dirname($release . $file))) {
                mkdir(dirname($release . $file), 0755, true);
            }
            file_put_contents($release . $file, $content);
        }

        return $release;
    }

    public function testRunsDrOfTheReleaseInItsEnvironment(): void
    {
        $release = $this->release();
        $result = (new Dr(new Shell(), PHP_BINARY))->mustRun($release, '/somewhere/env.php', 'https://example.com', ['status', '--format=json'], false);

        // PHP leaves out the first line, so this is not only the text of the file.
        $report = json_decode($result->output, true);
        self::assertSame($release . '/vendor/bin/dr', $report['script']);
        self::assertSame(['--no-interaction', '--url=https://example.com', 'status', '--format=json'], $report['arguments']);
        self::assertSame('/somewhere/env.php', $report['env']);
        self::assertSame($release, $report['pwd']);
    }

    public function testFurtherProcessesFindTheSamePhpOnThePath(): void
    {
        $release = $this->release();
        $pathDir = $this->tempDir() . '/bin/path';
        // A PHP that is not the first "php" on the PATH, as on a host with several versions.
        $other = $this->tempDir() . '/php-other';
        symlink(PHP_BINARY, $other);

        $report = json_decode((new Dr(new Shell(), $other, $pathDir))->mustRun($release, '/e', null, ['deploy'], false)->output, true);

        self::assertSame($pathDir . '/php', $report['php']);
        self::assertSame(PHP_VERSION, $report['php_runs']);
        self::assertStringContainsString("exec '" . $other . "'", (string) file_get_contents($pathDir . '/php'));
        self::assertFalse(is_link($pathDir . '/php'), 'Hosts may forbid links to files of another owner.');
        self::assertSame('0700', substr(sprintf('%o', fileperms($pathDir . '/php')), -4));

        // Asking again with another PHP replaces the command.
        (new Dr(new Shell(), PHP_BINARY, $pathDir))->mustRun($release, '/e', null, ['deploy'], false);
        self::assertStringContainsString("exec '" . PHP_BINARY . "'", (string) file_get_contents($pathDir . '/php'));
        self::assertSame(['php'], array_values(array_diff((array) scandir($pathDir), ['.', '..'])));
    }

    public function testScriptOfTheProjectIsFoundFromTheWebRoot(): void
    {
        $release = $this->release();
        $dr = new Dr(new Shell(), PHP_BINARY);
        $script = static fn (string $path): string => json_decode($dr->mustRun($release, '/e', null, ['php:script', $path], false)->output, true)['arguments'][2];

        self::assertSame($release . '/scripts/content.php', $script('scripts/content.php'));
        self::assertSame('/toolkit/align.php', $script('/toolkit/align.php'));
    }

    public function testInstallsSitesWithTheScriptOfTheToolkit(): void
    {
        // Not a Drupal site, so the script refuses. That it answers is what counts here.
        $result = (new Dr(new Shell(), PHP_BINARY))->run($this->release(), '/e', null, ['site:install', '--existing-config'], false);

        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('--root must name the web root of a Drupal site', $result->errorOutput);
    }

    public function testTellsWhatAReleaseLacks(): void
    {
        $dr = new Dr(new Shell(), PHP_BINARY);
        self::assertNull($dr->problem($this->release()));
        self::assertStringContainsString('composer require drush/drush:^15.0', (string) $dr->problem($this->release(['/vendor/drush/drush/composer.json'])));
        self::assertStringContainsString('Drupal 11.5', (string) $dr->problem($this->release(['/vendor/bin/dr'])));
        self::assertStringContainsString('symfony/runtime', (string) $dr->problem($this->release(['/vendor/autoload_runtime.php'])));

        // PHP would print a shell script and report success, and the deploy would go on without its database updates.
        $release = $this->release();
        file_put_contents($release . '/vendor/bin/dr', "#!/bin/sh\necho hello\n");
        self::assertNotNull($dr->problem($release));
    }

    public function testAnOldDrushIsRefusedButARollbackToItWorks(): void
    {
        $release = $this->release();
        file_put_contents($release . '/vendor/drush/drush/drush.php', '<?php');
        $dr = new Dr(new Shell(), PHP_BINARY);
        self::assertTrue($dr->run($release, '/e', null, ['cache:rebuild'], false)->successful());

        $this->expectExceptionMessage('needs Drush 15');
        $dr->run($release, '/e', null, ['deploy'], false);
    }
}
