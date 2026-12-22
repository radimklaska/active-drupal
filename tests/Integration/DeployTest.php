<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Integration;

use ActiveDrupal\Host\EnvFile;
use ActiveDrupal\Tests\Support\HostSandbox;
use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\TestCase;

final class DeployTest extends TestCase
{
    use TempDirTrait;

    private function sandbox(array $config = []): HostSandbox
    {
        return new HostSandbox($this->tempDir(), $config);
    }

    public function testFirstDeployInstallsTheSiteBeforeItBecomesReachable(): void
    {
        $sandbox = $this->sandbox();
        $layout = $sandbox->layout;
        $release = $sandbox->upload('dev');

        $code = $sandbox->deploy('dev', $release, $sandbox->newEnvironmentInput('dev'));

        self::assertSame(0, $code, $sandbox->lastOutput);
        self::assertSame($release, basename((string) readlink($layout->currentLink('dev'))));
        // The route is a relative link from the domain's directory to the live release.
        $route = $sandbox->home . '/example.com/sub/dev';
        self::assertTrue(is_link($route));
        self::assertSame('../../active-drupal/demo/envs/dev/current/web', readlink($route));
        self::assertFileExists($route . '/index.php');

        // The settings file is private and holds what the release needs.
        self::assertSame('0600', substr(sprintf('%o', fileperms($layout->envFile('dev'))), -4));
        $env = EnvFile::read($layout->envFile('dev'));
        self::assertSame('development', $env['type']);
        self::assertSame('https://dev.example.com', $env['url']);
        self::assertSame(['dev.example.com'], $env['hosts']);
        self::assertSame('https://example.com', $env['production_url']);
        self::assertSame('pw-dev', $env['database']['password']);
        self::assertSame('db.example.com', $env['database']['host']);
        self::assertGreaterThanOrEqual(40, strlen($env['hash_salt']));
        self::assertSame('demo', $env['protect']['user']);
        self::assertGreaterThanOrEqual(20, strlen($env['protect']['password']));
        self::assertTrue($env['reverse_proxy']);

        // Install, replace the first password, rebuild; nothing ran against a live address before that.
        self::assertSame(['dev:site:install', 'dev:php:eval', 'dev:cache:rebuild'], $sandbox->drushCommands());
        $log = $sandbox->drushLog();
        self::assertContains('--existing-config', $log[0]['arguments']);
        self::assertTrue($log[1]['new_password_in_environment']);
        $password = null;
        foreach ($log[0]['arguments'] as $argument) {
            if (str_starts_with($argument, '--account-pass=')) {
                $password = substr($argument, 15);
            }
        }
        self::assertNotNull($password);
        self::assertStringNotContainsString((string) $password, $sandbox->lastOutput);
        self::assertStringNotContainsString('pw-dev', $sandbox->lastOutput);

        // The smoke test used the environment's own credentials.
        self::assertCount(1, $sandbox->smoke->calls);
        self::assertStringStartsWith('https://dev.example.com/?active-drupal-check=', $sandbox->smoke->calls[0]['url']);
        self::assertSame($env['protect'], $sandbox->smoke->calls[0]['auth']);

        $deployments = $sandbox->context($layout->releaseDir('dev', $release))->state('dev')->deployments();
        self::assertSame('ok', $deployments[0]['result']);
        self::assertSame('install', $deployments[0]['mode']);

        // The host was prepared on the way: wrapper script and scheduled jobs.
        self::assertFileExists($layout->wrapper());
        self::assertStringContainsString('cron --all', $sandbox->crontab());
        self::assertStringContainsString('backup prod --label=scheduled --if-ready', $sandbox->crontab());
        self::assertStringContainsString('# BEGIN active-drupal demo', $sandbox->crontab());
    }

    public function testSecondDeployUpdatesAndKeepsASnapshot(): void
    {
        $sandbox = $this->sandbox();
        $first = $sandbox->upload('dev');
        self::assertSame(0, $sandbox->deploy('dev', $first, $sandbox->newEnvironmentInput('dev')), $sandbox->lastOutput);
        $second = $sandbox->upload('dev');

        self::assertSame(0, $sandbox->deploy('dev', $second), $sandbox->lastOutput);

        self::assertSame($second, basename((string) readlink($sandbox->layout->currentLink('dev'))));
        self::assertFileExists($sandbox->layout->backupsDir('dev') . '/predeploy-' . $second . '.sql.gz');
        self::assertSame('dev:deploy', $sandbox->drushCommands()[3]);
        $db = EnvFile::read($sandbox->layout->envFile('dev'))['database'];
        self::assertContains('deployed ' . $second, $sandbox->database->content($db)['log']);
        // The credentials of an existing environment are kept as they are.
        self::assertSame('pw-dev', $db['password']);
    }

    public function testFailingUpdateRollsBackCodeAndDatabase(): void
    {
        $sandbox = $this->sandbox();
        $first = $sandbox->upload('dev');
        $sandbox->deploy('dev', $first, $sandbox->newEnvironmentInput('dev'));
        $db = EnvFile::read($sandbox->layout->envFile('dev'))['database'];
        $before = $sandbox->database->content($db);
        $broken = $sandbox->upload('dev', ['deploy']);

        $code = $sandbox->deploy('dev', $broken);

        self::assertSame(1, $code);
        self::assertStringContainsString('Rolled back: "dev" is serving release ' . $first . ' again.', $sandbox->lastOutput);
        self::assertSame($first, basename((string) readlink($sandbox->layout->currentLink('dev'))));
        self::assertSame($before, $sandbox->database->content($db));
        $deployments = $sandbox->context($sandbox->layout->releaseDir('dev', $first))->state('dev')->deployments();
        self::assertSame('rolled-back', end($deployments)['result']);
        self::assertSame($broken, end($deployments)['release']);
        // The release that works again had its caches rebuilt.
        $last = $sandbox->drushLog();
        self::assertSame(['release' => $first, 'command' => 'cache:rebuild'], ['release' => end($last)['release'], 'command' => end($last)['command']]);
    }

    public function testFailingSmokeTestRollsBack(): void
    {
        $sandbox = $this->sandbox();
        $first = $sandbox->upload('dev');
        $sandbox->deploy('dev', $first, $sandbox->newEnvironmentInput('dev'));
        $db = EnvFile::read($sandbox->layout->envFile('dev'))['database'];
        $before = $sandbox->database->content($db);
        $second = $sandbox->upload('dev');
        $sandbox->smoke->results = ['https://dev.example.com/ answered with HTTP 500, expected 200.'];

        $code = $sandbox->deploy('dev', $second);

        self::assertSame(1, $code);
        self::assertStringContainsString('HTTP 500', $sandbox->lastOutput);
        self::assertSame($first, basename((string) readlink($sandbox->layout->currentLink('dev'))));
        // "drush deploy" of the broken release had changed the database; the snapshot undid that.
        self::assertSame($before, $sandbox->database->content($db));
        // The site was closed only while its database was replaced.
        self::assertFileDoesNotExist($sandbox->layout->maintenanceFile('dev'));
    }

    public function testFailingFirstInstallNeverGoesLive(): void
    {
        $sandbox = $this->sandbox();
        $release = $sandbox->upload('dev', ['site:install']);

        $code = $sandbox->deploy('dev', $release, $sandbox->newEnvironmentInput('dev'));

        self::assertSame(1, $code);
        self::assertFalse(is_link($sandbox->layout->currentLink('dev')));
        self::assertFalse(file_exists($sandbox->home . '/example.com/sub/dev'));
        $db = EnvFile::read($sandbox->layout->envFile('dev'))['database'];
        self::assertSame([], $sandbox->database->tables($db));
        $deployments = $sandbox->context($sandbox->layout->releaseDir('dev', $release))->state('dev')->deployments();
        self::assertSame('failed', end($deployments)['result']);

        // A fixed release can be deployed afterwards.
        $fixed = $sandbox->upload('dev');
        self::assertSame(0, $sandbox->deploy('dev', $fixed), $sandbox->lastOutput);
        self::assertSame($fixed, basename((string) readlink($sandbox->layout->currentLink('dev'))));
    }

    public function testFirstInstallThatFailsItsSmokeTestIsTakenOffline(): void
    {
        $sandbox = $this->sandbox();
        $release = $sandbox->upload('dev');
        $sandbox->smoke->results = ['No answer'];

        self::assertSame(1, $sandbox->deploy('dev', $release, $sandbox->newEnvironmentInput('dev')));

        self::assertFalse(is_link($sandbox->layout->currentLink('dev')));
        self::assertFalse(is_link($sandbox->home . '/example.com/sub/dev'));
        self::assertStringContainsString('taken offline', $sandbox->lastOutput);
    }

    public function testProductionIsServedFromTheDomainAndIsNotProtected(): void
    {
        $sandbox = $this->sandbox();
        $release = $sandbox->upload('prod');

        self::assertSame(0, $sandbox->deploy('prod', $release, $sandbox->newEnvironmentInput('prod')), $sandbox->lastOutput);

        $route = $sandbox->home . '/example.com/web';
        self::assertSame('../active-drupal/demo/envs/prod/current/web', readlink($route));
        // The placeholder page that was there is kept next to the link.
        self::assertCount(1, glob($sandbox->home . '/example.com/web.before-active-drupal-*') ?: []);
        $env = EnvFile::read($sandbox->layout->envFile('prod'));
        self::assertSame('production', $env['type']);
        self::assertArrayNotHasKey('protect', $env);
        self::assertNull($sandbox->smoke->calls[0]['auth']);
    }

    public function testNewEnvironmentStartsFromTheSanitizedCopyWhenThereIsOne(): void
    {
        $sandbox = $this->sandbox();
        $dump = $sandbox->layout->sanitizedDump();
        mkdir(dirname($dump), 0700, true);
        file_put_contents($dump, (string) gzencode((string) json_encode(['tables' => ['config', 'key_value', 'users_field_data'], 'log' => ['sanitized copy of production']])));

        $preview = $sandbox->upload('pr-7');
        self::assertSame(0, $sandbox->deploy('pr-7', $preview, $sandbox->newEnvironmentInput('pr-7')), $sandbox->lastOutput);

        $db = EnvFile::read($sandbox->layout->envFile('pr-7'))['database'];
        self::assertSame(['sanitized copy of production', 'deployed ' . $preview], $sandbox->database->content($db)['log']);
        self::assertSame(['pr-7:deploy'], $sandbox->drushCommands());
        self::assertSame('preview', EnvFile::read($sandbox->layout->envFile('pr-7'))['type']);
        self::assertTrue(is_link($sandbox->home . '/example.com/sub/pr-7'));

        // Production never starts from a copy.
        $production = $sandbox->upload('prod');
        self::assertSame(0, $sandbox->deploy('prod', $production, $sandbox->newEnvironmentInput('prod')), $sandbox->lastOutput);
        self::assertContains('prod:site:install', $sandbox->drushCommands());
    }

    public function testPreviewLimitIsEnforced(): void
    {
        $sandbox = $this->sandbox(['previews' => ['max' => 2]]);
        foreach (['pr-1', 'pr-2'] as $env) {
            self::assertSame(0, $sandbox->deploy($env, $sandbox->upload($env), $sandbox->newEnvironmentInput($env)), $sandbox->lastOutput);
        }

        $third = $sandbox->upload('pr-3');
        self::assertSame(1, $sandbox->deploy('pr-3', $third, $sandbox->newEnvironmentInput('pr-3')));
        self::assertStringContainsString('limit of 2 preview environments', $sandbox->lastOutput);
        self::assertFalse(is_file($sandbox->layout->envFile('pr-3')));

        // An existing preview can still be updated.
        self::assertSame(0, $sandbox->deploy('pr-2', $sandbox->upload('pr-2')), $sandbox->lastOutput);
    }

    public function testOldReleasesArePruned(): void
    {
        $sandbox = $this->sandbox(['deploy' => ['keep_releases' => 2]]);
        $releases = [];
        foreach (range(1, 4) as $i) {
            $releases[] = $release = $sandbox->upload('dev');
            self::assertSame(0, $sandbox->deploy('dev', $release, $i === 1 ? $sandbox->newEnvironmentInput('dev') : null), $sandbox->lastOutput);
        }

        $kept = array_values(array_diff(scandir($sandbox->layout->releasesDir('dev')) ?: [], ['.', '..']));
        self::assertSame([$releases[2], $releases[3]], $kept);
        // Snapshots taken before deploys are rotated too (three are kept by default).
        self::assertCount(3, glob($sandbox->layout->backupsDir('dev') . '/predeploy-*') ?: []);
    }

    public function testReleaseWithoutSettingsIncludeIsRefused(): void
    {
        $sandbox = $this->sandbox();
        $release = $sandbox->upload('dev');
        file_put_contents($sandbox->layout->releaseDir('dev', $release) . '/web/sites/default/settings.php', "<?php\n");

        self::assertSame(1, $sandbox->deploy('dev', $release, $sandbox->newEnvironmentInput('dev')));
        self::assertStringContainsString('must include the active-drupal settings', $sandbox->lastOutput);
        self::assertSame([], $sandbox->drushCommands());
    }

    public function testNewEnvironmentWithoutDatabaseSettingsIsRefused(): void
    {
        $sandbox = $this->sandbox();
        $release = $sandbox->upload('dev');

        self::assertSame(1, $sandbox->deploy('dev', $release));
        self::assertStringContainsString('has no database settings yet', $sandbox->lastOutput);
    }

    public function testScratchEnvironmentIsCreatedAlongTheWay(): void
    {
        $sandbox = $this->sandbox();
        $release = $sandbox->upload('prod');
        $settings = $sandbox->newEnvironmentInput('prod') + ['scratch' => $sandbox->newEnvironmentInput('scratch')];

        self::assertSame(0, $sandbox->deploy('prod', $release, $settings), $sandbox->lastOutput);

        $scratch = EnvFile::read($sandbox->layout->envFile('scratch'));
        self::assertSame('scratch', $scratch['type']);
        self::assertSame('demo_scratch', $scratch['database']['name']);
        self::assertNull($scratch['url']);
        self::assertFalse(file_exists($sandbox->home . '/example.com/sub/scratch'));
    }
}
