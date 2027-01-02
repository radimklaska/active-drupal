<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Integration;

use ActiveDrupal\Host\EnvFile;
use ActiveDrupal\Tests\Support\HostSandbox;
use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\TestCase;

final class OperationsTest extends TestCase
{
    use TempDirTrait;

    /**
     * @return array{HostSandbox, list<string>} the sandbox and the two releases deployed to "dev"
     */
    private function deployedTwice(array $config = []): array
    {
        $sandbox = new HostSandbox($this->tempDir(), $config);
        $first = $sandbox->upload('dev');
        self::assertSame(0, $sandbox->deploy('dev', $first), $sandbox->lastOutput);
        $second = $sandbox->upload('dev');
        self::assertSame(0, $sandbox->deploy('dev', $second), $sandbox->lastOutput);

        return [$sandbox, [$first, $second]];
    }

    public function testRollbackSwitchesToThePreviousRelease(): void
    {
        [$sandbox, [$first, $second]] = $this->deployedTwice();
        $live = $sandbox->layout->releaseDir('dev', $second);

        self::assertSame(0, $sandbox->run($live, ['command' => 'rollback', 'environment' => 'dev']), $sandbox->lastOutput);

        self::assertSame($first, basename((string) readlink($sandbox->layout->currentLink('dev'))));
        $db = EnvFile::read($sandbox->layout->envFile('dev'))['database'];
        // Without --with-db the data stays as the newer release left it.
        self::assertContains('deployed ' . $second, $sandbox->database->content($db)['log']);
    }

    public function testRollbackWithDatabaseRestoresTheSnapshot(): void
    {
        [$sandbox, [$first, $second]] = $this->deployedTwice();
        $db = EnvFile::read($sandbox->layout->envFile('dev'))['database'];

        $code = $sandbox->run($sandbox->layout->releaseDir('dev', $second), ['command' => 'rollback', 'environment' => 'dev', '--with-db' => true]);

        self::assertSame(0, $code, $sandbox->lastOutput);
        self::assertSame($first, basename((string) readlink($sandbox->layout->currentLink('dev'))));
        self::assertNotContains('deployed ' . $second, $sandbox->database->content($db)['log']);
        // What was there before the rollback is kept, just in case.
        self::assertCount(1, glob($sandbox->layout->backupsDir('dev') . '/prerollback-*') ?: []);
        self::assertFileDoesNotExist($sandbox->layout->maintenanceFile('dev'));
    }

    public function testRollbackThatCannotRestoreTheDatabaseLeavesTheSiteClosed(): void
    {
        [$sandbox, [, $second]] = $this->deployedTwice();
        // A snapshot that restores something that is not a Drupal site.
        file_put_contents($sandbox->layout->backupsDir('dev') . '/predeploy-' . $second . '.sql.gz', (string) gzencode('{"tables":["junk"],"log":[]}'));

        $code = $sandbox->run($sandbox->layout->releaseDir('dev', $second), ['command' => 'rollback', 'environment' => 'dev', '--with-db' => true]);

        self::assertSame(1, $code);
        self::assertFileExists($sandbox->layout->maintenanceFile('dev'));

        // A closed environment refuses deploys until someone has reopened it.
        $next = $sandbox->upload('dev');
        self::assertSame(1, $sandbox->deploy('dev', $next));
        self::assertStringContainsString('closed for maintenance (rollback in progress)', $sandbox->lastOutput);
        self::assertSame(0, $sandbox->run($sandbox->layout->releaseDir('dev', $second), ['command' => 'maintenance', 'environment' => 'dev', '--off' => true]));
    }

    public function testOperationsDoNotLiftAClosureMadeByHand(): void
    {
        [$sandbox, [$first, $second]] = $this->deployedTwice();
        $live = $sandbox->layout->releaseDir('dev', $second);
        self::assertSame(0, $sandbox->run($live, ['command' => 'maintenance', 'environment' => 'dev', '--on' => true]));

        self::assertSame(0, $sandbox->run($live, ['command' => 'rollback', 'environment' => 'dev', '--with-db' => true]), $sandbox->lastOutput);

        self::assertSame($first, basename((string) readlink($sandbox->layout->currentLink('dev'))));
        self::assertFileExists($sandbox->layout->maintenanceFile('dev'));
        self::assertStringContainsString('closed by hand', (string) file_get_contents($sandbox->layout->maintenanceFile('dev')));
        self::assertStringContainsString('stays closed', $sandbox->lastOutput);
    }

    public function testRollbackToANamedReleaseAndRefusalWhenThereIsNone(): void
    {
        [$sandbox, [$first, $second]] = $this->deployedTwice();
        $live = $sandbox->layout->releaseDir('dev', $second);

        self::assertSame(1, $sandbox->run($live, ['command' => 'rollback', 'environment' => 'dev', '--to' => '20200101-000000-abcdef0']));
        self::assertStringContainsString('No earlier release', $sandbox->lastOutput);
        self::assertSame(0, $sandbox->run($live, ['command' => 'rollback', 'environment' => 'dev', '--to' => $first]), $sandbox->lastOutput);
        self::assertSame($first, basename((string) readlink($sandbox->layout->currentLink('dev'))));
    }

    public function testVersionIsWrittenIntoTheReleaseAndStaysThereOnRollback(): void
    {
        [$sandbox, [$first, $second]] = $this->deployedTwice();
        $live = $sandbox->layout->releaseDir('dev', $second);
        $file = $live . '/.release.json';
        file_put_contents($file, '{"release": "' . $second . '", "commit": "abc"}');
        // The next release may share the file as a hard link.
        link($file, $this->tempDir() . '/shared.json');
        $rebuilds = static fn (): int => count(array_keys($sandbox->drCommands(), 'dev:cache:rebuild', true));
        $before = $rebuilds();
        $set = static fn (string $release, string $version): int => $sandbox->run($live, ['command' => 'release:version', 'environment' => 'dev', 'release' => $release, 'version' => $version]);

        self::assertSame(0, $set($second, 'v1.4.2'), $sandbox->lastOutput);
        self::assertEquals(['release' => $second, 'commit' => 'abc', 'version' => 'v1.4.2'], json_decode((string) file_get_contents($file), true));
        self::assertStringNotContainsString('v1.4.2', (string) file_get_contents($this->tempDir() . '/shared.json'));
        self::assertSame($before + 1, $rebuilds());

        // A release that is not live gets its version, and the site is left alone.
        self::assertSame(0, $set($first, 'v1.4.1'), $sandbox->lastOutput);
        self::assertStringContainsString('v1.4.1', (string) file_get_contents($sandbox->layout->releaseDir('dev', $first) . '/.release.json'));
        self::assertSame($before + 1, $rebuilds());

        self::assertSame(1, $set($second, '<b>1</b>'));
        self::assertSame(1, $set('20200101-000000-abcdef0', 'v1.0.0'));
        self::assertDirectoryDoesNotExist($sandbox->layout->releaseDir('dev', '20200101-000000-abcdef0'));
    }

    public function testDestroyRemovesTheEnvironmentAndItsRoute(): void
    {
        [$sandbox, [, $second]] = $this->deployedTwice();
        $preview = $sandbox->upload('pr-3');
        self::assertSame(0, $sandbox->deploy('pr-3', $preview), $sandbox->lastOutput);
        $db = EnvFile::read($sandbox->layout->envFile('pr-3'))['database'];
        $live = $sandbox->layout->releaseDir('dev', $second);

        self::assertSame(1, $sandbox->run($live, ['command' => 'env:destroy', 'environment' => 'pr-3']));
        self::assertDirectoryExists($sandbox->layout->envDir('pr-3'));

        self::assertSame(0, $sandbox->run($live, ['command' => 'env:destroy', 'environment' => 'pr-3', '--yes' => true]), $sandbox->lastOutput);
        self::assertDirectoryDoesNotExist($sandbox->layout->envDir('pr-3'));
        self::assertFalse(is_link($sandbox->home . '/example.com/sub/pr-3'));
        self::assertSame([], $sandbox->database->tables($db));
        // Other environments are untouched, and repeating the command is harmless.
        self::assertTrue(is_link($sandbox->home . '/example.com/sub/dev'));
        self::assertSame(0, $sandbox->run($live, ['command' => 'env:destroy', 'environment' => 'pr-3', '--yes' => true]));
    }

    public function testProductionIsNotDestroyedWithoutForce(): void
    {
        $sandbox = new HostSandbox($this->tempDir());
        $release = $sandbox->upload('prod');
        $sandbox->deploy('prod', $release);

        $code = $sandbox->run($sandbox->layout->releaseDir('prod', $release), ['command' => 'env:destroy', 'environment' => 'prod', '--yes' => true]);

        self::assertSame(1, $code);
        self::assertStringContainsString('Refusing to destroy the production environment', $sandbox->lastOutput);
        self::assertDirectoryExists($sandbox->layout->envDir('prod'));
    }

    public function testStatusReportsEveryEnvironment(): void
    {
        [$sandbox, [, $second]] = $this->deployedTwice();
        $live = $sandbox->layout->releaseDir('dev', $second);

        self::assertSame(0, $sandbox->run($live, ['command' => 'status', '--json' => true]), $sandbox->lastOutput);
        $report = json_decode($sandbox->lastOutput, true);
        self::assertSame('demo', $report['project']);
        // The scratch environment, used to sanitize copies of production, is listed too.
        self::assertSame(['dev', 'scratch'], array_column($report['environments'], 'name'));
        self::assertSame($second, $report['environments'][0]['release']);
        self::assertSame('ok', $report['environments'][0]['result']);
        self::assertSame('https://dev.example.com', $report['environments'][0]['url']);
        self::assertTrue($report['environments'][0]['protected']);
        // No secret may leave through the report.
        self::assertStringNotContainsString('pw-demo_dev', $sandbox->lastOutput);
        self::assertStringNotContainsString(EnvFile::read($sandbox->layout->envFile('dev'))['protect']['password'], $sandbox->lastOutput);

        self::assertSame(0, $sandbox->run($live, ['command' => 'status']), $sandbox->lastOutput);
        self::assertStringContainsString($second, $sandbox->lastOutput);
    }

    public function testPreflightTellsWhatIsMissing(): void
    {
        [$sandbox, [, $second]] = $this->deployedTwice(['previews' => ['max' => 1]]);
        $live = $sandbox->layout->releaseDir('dev', $second);

        $sandbox->run($live, ['command' => 'env:preflight', 'environment' => 'dev']);
        self::assertSame(['exists' => true, 'allowed' => true, 'reason' => '', 'database' => null, 'scratch_database' => null, 'pending' => []], json_decode($sandbox->lastOutput, true));

        $sandbox->run($live, ['command' => 'env:preflight', 'environment' => 'prod']);
        self::assertSame(['exists' => false, 'allowed' => true, 'reason' => '', 'database' => 'demo_prod', 'scratch_database' => null, 'pending' => []], json_decode($sandbox->lastOutput, true));

        $sandbox->run($live, ['command' => 'env:preflight', 'environment' => 'pr-1']);
        self::assertSame('demo_preview_1', json_decode($sandbox->lastOutput, true)['database']);

        $sandbox->deploy('pr-1', $sandbox->upload('pr-1'));
        $sandbox->run($live, ['command' => 'env:preflight', 'environment' => 'pr-2']);
        $answer = json_decode($sandbox->lastOutput, true);
        self::assertFalse($answer['allowed']);
        self::assertNull($answer['database']);
        self::assertStringContainsString('pr-1', $answer['reason']);
    }

    public function testSecretsAreStoredWithoutBeingShown(): void
    {
        [$sandbox, [, $second]] = $this->deployedTwice();
        $live = $sandbox->layout->releaseDir('dev', $second);

        self::assertSame(0, $sandbox->run($live, ['command' => 'secret', 'environment' => 'dev', 'name' => 'SMTP_PASSWORD'], "s3cr3t value\n"), $sandbox->lastOutput);
        self::assertStringNotContainsString('s3cr3t', $sandbox->lastOutput);
        self::assertSame('s3cr3t value', EnvFile::read($sandbox->layout->envFile('dev'))['secrets']['SMTP_PASSWORD']);

        self::assertSame(0, $sandbox->run($live, ['command' => 'secret', 'environment' => 'dev']));
        self::assertSame("SMTP_PASSWORD\n", $sandbox->lastOutput);

        foreach (['lowercase', 'PATH', 'ACTIVE_DRUPAL_ENV_FILE', 'LD_PRELOAD', "A\nB"] as $name) {
            self::assertSame(1, $sandbox->run($live, ['command' => 'secret', 'environment' => 'dev', 'name' => $name], 'x'), $name);
        }
        self::assertSame(1, $sandbox->run($live, ['command' => 'secret', 'environment' => 'dev', 'name' => 'EMPTY'], ''));

        self::assertSame(0, $sandbox->run($live, ['command' => 'secret', 'environment' => 'dev', 'name' => 'SMTP_PASSWORD', '--unset' => true]));
        self::assertSame([], EnvFile::read($sandbox->layout->envFile('dev'))['secrets']);
        // A later deploy keeps the secrets and the credentials.
        $sandbox->run($live, ['command' => 'secret', 'environment' => 'dev', 'name' => 'API_TOKEN'], 'abc');
        self::assertSame(0, $sandbox->deploy('dev', $sandbox->upload('dev')), $sandbox->lastOutput);
        self::assertSame(['API_TOKEN' => 'abc'], EnvFile::read($sandbox->layout->envFile('dev'))['secrets']);
    }

    public function testCronRunsInLongLivedEnvironmentsOnly(): void
    {
        [$sandbox, [, $second]] = $this->deployedTwice();
        $sandbox->deploy('pr-1', $sandbox->upload('pr-1'));
        $before = count($sandbox->drLog());

        self::assertSame(0, $sandbox->run($sandbox->layout->releaseDir('dev', $second), ['command' => 'cron', '--all' => true]), $sandbox->lastOutput);

        self::assertSame(['dev:cron'], array_slice($sandbox->drCommands(), $before));
        self::assertStringContainsString('dev: cron ok', $sandbox->lastOutput);
    }

    public function testDrCommandPassesArgumentsAndExitCode(): void
    {
        [$sandbox, [, $second]] = $this->deployedTwice();
        $live = $sandbox->layout->releaseDir('dev', $second);

        self::assertSame(0, $sandbox->run($live, ['command' => 'dr', 'environment' => 'dev', 'arguments' => ['user:login', '--name=admin']]), $sandbox->lastOutput);
        $log = $sandbox->drLog();
        self::assertSame(['user:login', ['--name=admin']], [end($log)['command'], end($log)['arguments']]);

        file_put_contents($live . '/.fake-fail', 'status');
        self::assertSame(1, $sandbox->run($live, ['command' => 'dr', 'environment' => 'dev', 'arguments' => ['status']]));
    }

    public function testDrRefusesToEmptyProductionOnly(): void
    {
        $sandbox = new HostSandbox($this->tempDir());
        foreach (['prod' => 1, 'dev' => 0] as $env => $code) {
            $release = $sandbox->upload($env);
            self::assertSame(0, $sandbox->deploy($env, $release), $sandbox->lastOutput);
            $input = ['command' => 'dr', 'environment' => $env, 'arguments' => ['sql:drop']];
            self::assertSame($code, $sandbox->run($sandbox->layout->releaseDir($env, $release), $input), $sandbox->lastOutput);
            self::assertSame($code === 0, in_array($env . ':sql:drop', $sandbox->drCommands(), true));
        }
    }

    public function testProjectExcludePatternsKeepTheirLeadingDot(): void
    {
        $sandbox = new HostSandbox($this->tempDir());
        $release = $sandbox->upload('dev', [], ['build' => ['exclude' => ['.env.local', './notes', '/private-keys', '..hidden-notes'], 'slim' => false]]);
        $directory = $sandbox->layout->releaseDir('dev', $release);

        // "..hidden-notes" is refused: patterns must not contain "..".
        self::assertSame(1, $sandbox->run($directory, ['command' => 'release:plan', 'environment' => 'dev', '--commit' => '0123456']));

        $release = $sandbox->upload('dev', [], ['build' => ['exclude' => ['.env.local', './notes', '/private-keys'], 'slim' => false]]);
        self::assertSame(0, $sandbox->run($sandbox->layout->releaseDir('dev', $release), ['command' => 'release:plan', 'environment' => 'dev', '--commit' => '0123456']), $sandbox->lastOutput);
        $excludes = json_decode($sandbox->lastOutput, true)['excludes'];
        self::assertContains('./.env.local', $excludes);
        self::assertContains('./notes', $excludes);
        self::assertContains('./private-keys', $excludes);
        self::assertNotContains('./env.local', $excludes);
        self::assertNotContains('./web/core/tests', $excludes);
    }

    public function testMaintenanceCanBeSwitchedByHand(): void
    {
        [$sandbox, [, $second]] = $this->deployedTwice();
        $live = $sandbox->layout->releaseDir('dev', $second);

        self::assertSame(0, $sandbox->run($live, ['command' => 'maintenance', 'environment' => 'dev']));
        self::assertStringContainsString('"dev" is open', $sandbox->lastOutput);
        self::assertSame(0, $sandbox->run($live, ['command' => 'maintenance', 'environment' => 'dev', '--on' => true]));
        self::assertFileExists($sandbox->layout->maintenanceFile('dev'));
        $sandbox->run($live, ['command' => 'status', '--json' => true]);
        self::assertTrue(json_decode($sandbox->lastOutput, true)['environments'][0]['maintenance']);
        self::assertSame(0, $sandbox->run($live, ['command' => 'maintenance', 'environment' => 'dev', '--off' => true]));
        self::assertFileDoesNotExist($sandbox->layout->maintenanceFile('dev'));
        self::assertSame(1, $sandbox->run($live, ['command' => 'maintenance', 'environment' => 'pr-9', '--on' => true]));
    }

    public function testReleasePlanDescribesTheDeployment(): void
    {
        [$sandbox, [, $second]] = $this->deployedTwice();
        $live = $sandbox->layout->releaseDir('dev', $second);

        $code = $sandbox->run($live, ['command' => 'release:plan', 'environment' => 'pr-12', '--commit' => '0123456789abcdef0123456789abcdef01234567', '--ref' => 'feature/x; rm -rf ~']);

        self::assertSame(0, $code, $sandbox->lastOutput);
        $plan = json_decode($sandbox->lastOutput, true);
        self::assertSame('pr-12', $plan['environment']);
        self::assertSame('preview', $plan['type']);
        self::assertMatchesRegularExpression('/^\d{8}-\d{6}-0123456$/', $plan['release']);
        self::assertSame('feature/xrm-rf', $plan['ref']);
        self::assertSame('https://pr-12.example.com', $plan['url']);
        self::assertSame('active-drupal/demo/envs/pr-12/releases/' . $plan['release'], $plan['paths']['release_dir']);
        self::assertSame(['../../current', '../../../prod/current', '../../../dev/current'], $plan['link_dest']);
        self::assertSame(['provision' => 'active24', 'prefix' => 'demo', 'host' => 'db.example.com', 'port' => 3306, 'type' => 'mariadb114'], $plan['database']);
        self::assertTrue($plan['protect']);
        self::assertContains('./.git', $plan['excludes']);
        self::assertSame(['enabled' => true, 'max' => 3, 'ttl_days' => 14], $plan['previews']);
        self::assertSame('prod', $plan['production']);
        self::assertSame('https://example.com', $plan['production_url']);
        self::assertSame('dev', $plan['development']);
        self::assertFalse($plan['refresh']);
        self::assertFalse($plan['visual']['enabled']);
        self::assertSame(['enabled' => false, 'auto_merge' => false, 'major' => true, 'deploy' => []], $plan['updates']);

        // Without a commit the plan describes the environment only.
        self::assertSame(0, $sandbox->run($live, ['command' => 'release:plan', 'environment' => 'pr-12']), $sandbox->lastOutput);
        $plan = json_decode($sandbox->lastOutput, true);
        self::assertNull($plan['release']);
        self::assertNull($plan['paths']['release_dir']);
        self::assertSame('demo', $plan['database']['prefix']);

        self::assertSame(1, $sandbox->run($live, ['command' => 'release:plan', 'environment' => 'scratch', '--commit' => '0123456']));
        self::assertSame(1, $sandbox->run($live, ['command' => 'release:plan', 'environment' => 'Bad Name', '--commit' => '0123456']));
        self::assertSame(1, $sandbox->run($live, ['command' => 'release:plan', 'environment' => 'dev', '--commit' => 'not-a-hash']));
    }
}
