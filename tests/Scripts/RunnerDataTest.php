<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Scripts;

use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The scripts that refresh a development environment and fetch its database,
 * against a stand-in for SSH that runs the commands in a local directory.
 */
final class RunnerDataTest extends TestCase
{
    use TempDirTrait;

    private const ROOT = 'active-drupal/demo';

    protected function setUp(): void
    {
        $home = $this->tempDir() . '/home';
        mkdir($home, 0755, true);
        mkdir($this->tempDir() . '/bin');
        file_put_contents($this->tempDir() . '/bin/ssh', "#!/bin/bash\ncd '$home' && exec bash -c \"\${@: -1}\"\n");
        chmod($this->tempDir() . '/bin/ssh', 0755);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function plan(array $values = []): string
    {
        $file = $this->tempDir() . '/plan.json';
        file_put_contents($file, json_encode($values + [
            'project' => 'demo', 'environment' => 'dev', 'type' => 'development', 'url' => 'https://dev.example.com',
            'php' => 'php', 'domain' => 'example.com', 'production' => 'prod', 'paths' => ['project_root' => self::ROOT],
            'database' => ['provision' => 'manual', 'prefix' => 'demo', 'type' => 'mariadb114'],
        ]));

        return $file;
    }

    private function host(string $file, string $content, int $mode = 0755): void
    {
        $file = $this->tempDir() . '/home/' . self::ROOT . '/' . $file;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        file_put_contents($file, $content);
        chmod($file, $mode);
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string}
     */
    private function runScript(string $script, array $arguments, string $expected = 'dev'): array
    {
        $process = new Process(['bash', dirname(__DIR__, 2) . '/scripts/' . $script, ...$arguments], null, [
            'PATH' => $this->tempDir() . '/bin:' . getenv('PATH'),
            'TMPDIR' => $this->tempDir(),
            'EXPECTED_ENVIRONMENT' => $expected,
            'DEPLOY_SSH_HOST' => 'host.example.com', 'DEPLOY_SSH_USER' => 'user',
            'DEPLOY_SSH_KEY' => 'key', 'DEPLOY_SSH_KNOWN_HOSTS' => 'known',
        ]);
        $process->run();

        return [(int) $process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    }

    public function testRefreshWaitsUntilEverythingIsSetUp(): void
    {
        $this->host('bin/active-drupal', "#!/bin/sh\necho \"called: \$*\"\n");
        $this->host('envs/dev/current/x', '');
        $this->host('envs/scratch/env.php', '');

        [$code, $output] = $this->runScript('runner-refresh.sh', [$this->plan()]);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('Nothing to refresh yet', $output);

        $this->host('envs/prod/current/x', '');
        [$code, $output] = $this->runScript('runner-refresh.sh', [$this->plan()]);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('called: sync dev --fresh --yes', $output);
    }

    public function testRefreshTouchesOnlyTheDevelopmentEnvironmentOfTheRun(): void
    {
        [$code, $output] = $this->runScript('runner-refresh.sh', [$this->plan()], 'staging');
        self::assertSame(1, $code);
        self::assertStringContainsString('for another environment', $output);

        [$code, $output] = $this->runScript('runner-refresh.sh', [$this->plan(['environment' => 'prod', 'type' => 'production'])], 'prod');
        self::assertSame(1, $code);
        self::assertStringContainsString('Only development environments', $output);
    }

    public function testExportStoresTheDumpAndNothingElse(): void
    {
        $target = $this->tempDir() . '/dump.sql.gz';
        $tool = 'envs/dev/current/vendor/bin/active-drupal';

        // A release from before the command existed.
        $this->host($tool, '<?php');
        [$code, $output] = $this->runScript('runner-export.sh', [$this->plan(), $target]);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('cannot be fetched yet', $output);
        self::assertFileDoesNotExist($target);

        $this->host('envs/dev/current/vendor/radimklaska/active-drupal/src/Command/DatabaseExportCommand.php', '');
        $this->host($tool, '<?php fwrite(STDERR, "note"); echo gzencode(implode(" ", array_slice($argv, 1)));');
        [$code, $output] = $this->runScript('runner-export.sh', [$this->plan(), $target]);
        self::assertSame(0, $code, $output);
        self::assertSame('database:export dev', gzdecode((string) file_get_contents($target)));
        self::assertSame('0600', substr(sprintf('%o', fileperms($target)), -4));

        $this->host($tool, '<?php echo "not a dump";');
        [$code] = $this->runScript('runner-export.sh', [$this->plan(), $target]);
        self::assertSame(1, $code);
        self::assertFileDoesNotExist($target);

        [$code] = $this->runScript('runner-export.sh', [$this->plan(['environment' => 'pr-1', 'type' => 'preview']), $target]);
        self::assertSame(1, $code);
    }

    public function testProductionIsOnlyFetchedAsTheSanitizedCopy(): void
    {
        $target = $this->tempDir() . '/dump.sql.gz';
        $plan = $this->plan(['environment' => 'prod', 'type' => 'production']);
        // Production could answer, but must not be asked.
        $this->host('envs/prod/current/vendor/radimklaska/active-drupal/src/Command/DatabaseExportCommand.php', '');
        $this->host('envs/prod/current/vendor/bin/active-drupal', '<?php echo gzencode("live data");');

        [$code, $output] = $this->runScript('runner-export.sh', [$plan, $target]);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('no sanitized copy of production yet', $output);
        self::assertFileDoesNotExist($target);

        $this->host('shared/sanitized/latest.sql.gz', (string) gzencode('sanitized'));
        [$code, $output] = $this->runScript('runner-export.sh', [$plan, $target]);
        self::assertSame(0, $code, $output);
        self::assertSame('sanitized', gzdecode((string) file_get_contents($target)));
        self::assertSame('0600', substr(sprintf('%o', fileperms($target)), -4));
    }
}
