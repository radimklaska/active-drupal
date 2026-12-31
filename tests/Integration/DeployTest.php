<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Integration;

use ActiveDrupal\Host\EnvFile;
use ActiveDrupal\Host\Lock;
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

        $code = $sandbox->deploy('dev', $release);

        self::assertSame(0, $code, $sandbox->lastOutput);
        self::assertSame($release, basename((string) readlink($layout->currentLink('dev'))));
        // The route is a relative link from the domain's directory to the live release.
        $route = $sandbox->home . '/example.com/sub/dev';
        self::assertTrue(is_link($route));
        self::assertSame('../../active-drupal/demo/envs/dev/current/web', readlink($route));
        self::assertFileExists($route . '/index.php');

        // Drupal's status report wants settings.php protected from changes.
        $settings = $layout->releaseDir('dev', $release) . '/web/sites/default/settings.php';
        self::assertSame('0444', substr(sprintf('%o', fileperms($settings)), -4));

        // The settings file is private and holds what the release needs.
        self::assertSame('0600', substr(sprintf('%o', fileperms($layout->envFile('dev'))), -4));
        $env = EnvFile::read($layout->envFile('dev'));
        self::assertSame('development', $env['type']);
        self::assertSame('https://dev.example.com', $env['url']);
        self::assertSame(['dev.example.com'], $env['hosts']);
        self::assertSame('https://example.com', $env['production_url']);
        self::assertSame('demo_dev', $env['database']['name']);
        self::assertSame('pw-demo_dev', $env['database']['password']);
        self::assertSame('db.example.com', $env['database']['host']);
        self::assertGreaterThanOrEqual(40, strlen($env['hash_salt']));
        self::assertSame('demo', $env['protect']['user']);
        self::assertGreaterThanOrEqual(20, strlen($env['protect']['password']));
        self::assertTrue($env['reverse_proxy']);

        // Install, replace the first password, apply the environment's configuration, rebuild;
        // nothing ran against a live address before that.
        self::assertSame(
            ['dev:site:install', 'dev:php:eval', 'dev:php:script', 'dev:deploy', 'dev:config:import', 'dev:cache:rebuild'],
            $sandbox->drCommands(),
        );
        $log = $sandbox->drLog();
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
        self::assertStringNotContainsString('pw-demo_dev', $sandbox->lastOutput);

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
        self::assertSame(0, $sandbox->deploy('dev', $first), $sandbox->lastOutput);
        $second = $sandbox->upload('dev');

        self::assertSame(0, $sandbox->deploy('dev', $second), $sandbox->lastOutput);

        self::assertSame($second, basename((string) readlink($sandbox->layout->currentLink('dev'))));
        self::assertFileExists($sandbox->layout->backupsDir('dev') . '/predeploy-' . $second . '.sql.gz');
        // The rebuild in a process of its own drops what "deploy" cached of uninstalled modules.
        self::assertSame(['dev:deploy', 'dev:cache:rebuild'], array_slice($sandbox->drCommands(), 6));
        $db = EnvFile::read($sandbox->layout->envFile('dev'))['database'];
        self::assertContains('deployed ' . $second, $sandbox->database->content($db)['log']);
        // The credentials of an existing environment are kept as they are.
        self::assertSame('pw-demo_dev', $db['password']);
    }

    public function testStatusTellsWhatTheLastDeployChangedInTheDatabase(): void
    {
        $sandbox = $this->sandbox();
        $expected = [
            [null, null],
            ['', ['updates' => false, 'configuration' => false]],
            ['updates', ['updates' => true, 'configuration' => false]],
            ["updates\nconfiguration", ['updates' => true, 'configuration' => true]],
        ];
        foreach ($expected as [$changes, $reported]) {
            $release = $sandbox->upload('prod');
            $directory = $sandbox->layout->releaseDir('prod', $release);
            file_put_contents($directory . '/.fake-changes', (string) $changes);
            self::assertSame(0, $sandbox->deploy('prod', $release), $sandbox->lastOutput);
            self::assertSame(0, $sandbox->run($directory, ['command' => 'status', '--json' => true]), $sandbox->lastOutput);
            $rows = array_column(json_decode($sandbox->lastOutput, true)['environments'], null, 'name');
            self::assertSame($release, $rows['prod']['release']);
            self::assertSame($reported, $rows['prod']['changes']);
        }
    }

    public function testFailingUpdateRollsBackCodeAndDatabase(): void
    {
        $sandbox = $this->sandbox();
        $first = $sandbox->upload('dev');
        $sandbox->deploy('dev', $first);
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
        $last = $sandbox->drLog();
        self::assertSame(['release' => $first, 'command' => 'cache:rebuild'], ['release' => end($last)['release'], 'command' => end($last)['command']]);
    }

    public function testFailingSmokeTestRollsBack(): void
    {
        $sandbox = $this->sandbox();
        $first = $sandbox->upload('dev');
        $sandbox->deploy('dev', $first);
        $db = EnvFile::read($sandbox->layout->envFile('dev'))['database'];
        $before = $sandbox->database->content($db);
        $second = $sandbox->upload('dev');
        $sandbox->smoke->results = ['https://dev.example.com/ answered with HTTP 500, expected 200.'];

        $code = $sandbox->deploy('dev', $second);

        self::assertSame(1, $code);
        self::assertStringContainsString('HTTP 500', $sandbox->lastOutput);
        self::assertSame($first, basename((string) readlink($sandbox->layout->currentLink('dev'))));
        // "dr deploy" of the broken release had changed the database; the snapshot undid that.
        self::assertSame($before, $sandbox->database->content($db));
        // The site was closed only while its database was replaced.
        self::assertFileDoesNotExist($sandbox->layout->maintenanceFile('dev'));
    }

    public function testFailingFirstInstallNeverGoesLive(): void
    {
        $sandbox = $this->sandbox();
        $release = $sandbox->upload('dev', ['site:install']);

        $code = $sandbox->deploy('dev', $release);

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

        self::assertSame(1, $sandbox->deploy('dev', $release));

        self::assertFalse(is_link($sandbox->layout->currentLink('dev')));
        self::assertFalse(is_link($sandbox->home . '/example.com/sub/dev'));
        self::assertStringContainsString('taken offline', $sandbox->lastOutput);
    }

    public function testProductionIsServedFromTheDomainAndIsNotProtected(): void
    {
        $sandbox = $this->sandbox();
        $release = $sandbox->upload('prod');

        self::assertSame(0, $sandbox->deploy('prod', $release), $sandbox->lastOutput);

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
        self::assertSame(0, $sandbox->deploy('pr-7', $preview), $sandbox->lastOutput);
        // Previews use numbered databases of their own, not one per pull request.
        self::assertSame('demo_preview_1', EnvFile::read($sandbox->layout->envFile('pr-7'))['database']['name']);

        $db = EnvFile::read($sandbox->layout->envFile('pr-7'))['database'];
        self::assertSame(['sanitized copy of production', 'deployed ' . $preview], $sandbox->database->content($db)['log']);
        self::assertSame(['pr-7:deploy', 'pr-7:cache:rebuild'], $sandbox->drCommands());
        self::assertSame('preview', EnvFile::read($sandbox->layout->envFile('pr-7'))['type']);
        self::assertTrue(is_link($sandbox->home . '/example.com/sub/pr-7'));

        // Production never starts from a copy.
        $production = $sandbox->upload('prod');
        self::assertSame(0, $sandbox->deploy('prod', $production), $sandbox->lastOutput);
        self::assertContains('prod:site:install', $sandbox->drCommands());
    }

    public function testPreviewLimitIsEnforced(): void
    {
        $sandbox = $this->sandbox(['previews' => ['max' => 2]]);
        foreach (['pr-1', 'pr-2'] as $env) {
            self::assertSame(0, $sandbox->deploy($env, $sandbox->upload($env)), $sandbox->lastOutput);
        }

        $third = $sandbox->upload('pr-3');
        self::assertSame(1, $sandbox->deploy('pr-3', $third));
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
            self::assertSame(0, $sandbox->deploy('dev', $release), $sandbox->lastOutput);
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

        self::assertSame(1, $sandbox->deploy('dev', $release));
        self::assertStringContainsString('must include the active-drupal settings', $sandbox->lastOutput);
        self::assertSame([], $sandbox->drCommands());
    }

    public function testNewEnvironmentWithoutADatabaseIsRefused(): void
    {
        $sandbox = $this->sandbox();
        $release = $sandbox->upload('dev');

        self::assertSame(1, $sandbox->deploy('dev', $release, null, false));
        self::assertStringContainsString('There is no database for environment "dev" yet', $sandbox->lastOutput);
        self::assertFalse(is_file($sandbox->layout->envFile('dev')));
    }

    public function testScratchEnvironmentIsCreatedAlongTheWay(): void
    {
        $sandbox = $this->sandbox();
        $release = $sandbox->upload('prod');
        self::assertSame(['demo_prod', 'demo_scratch'], $sandbox->provision('prod', $sandbox->layout->releaseDir('prod', $release)));

        self::assertSame(0, $sandbox->deploy('prod', $release, null, false), $sandbox->lastOutput);

        $scratch = EnvFile::read($sandbox->layout->envFile('scratch'));
        self::assertSame('scratch', $scratch['type']);
        self::assertSame('demo_scratch', $scratch['database']['name']);
        self::assertNull($scratch['url']);
        self::assertFalse(file_exists($sandbox->home . '/example.com/sub/scratch'));
        // Nothing is asked for twice.
        self::assertSame([], $sandbox->provision('prod', $sandbox->layout->releaseDir('prod', $release)));
    }

    public function testPreviewDatabasesAreReusedAndEmptiedBetweenPullRequests(): void
    {
        $sandbox = $this->sandbox(['previews' => ['max' => 2], 'sanitize' => ['enabled' => false]]);
        $first = $sandbox->upload('pr-1');
        self::assertSame(0, $sandbox->deploy('pr-1', $first), $sandbox->lastOutput);
        $live = $sandbox->layout->releaseDir('pr-1', $first);
        $second = $sandbox->upload('pr-2');
        self::assertSame(0, $sandbox->deploy('pr-2', $second), $sandbox->lastOutput);
        self::assertSame('demo_preview_1', EnvFile::read($sandbox->layout->envFile('pr-1'))['database']['name']);
        self::assertSame('demo_preview_2', EnvFile::read($sandbox->layout->envFile('pr-2'))['database']['name']);
        $database = EnvFile::read($sandbox->layout->envFile('pr-1'))['database'];

        // Pull request 1 is closed: its database is emptied and stays registered.
        self::assertSame(0, $sandbox->run($sandbox->layout->releaseDir('pr-2', $second), ['command' => 'env:destroy', 'environment' => 'pr-1', '--yes' => true]), $sandbox->lastOutput);
        self::assertSame([], $sandbox->database->tables($database));

        // The next pull request gets that database, and no new one is created for it.
        $third = $sandbox->upload('pr-9');
        self::assertSame([], $sandbox->provision('pr-9', $sandbox->layout->releaseDir('pr-9', $third)));
        $sandbox->database->put($database, ['tables' => ['leftover'], 'log' => ['from somebody else']]);
        self::assertSame(0, $sandbox->deploy('pr-9', $third), $sandbox->lastOutput);
        $env = EnvFile::read($sandbox->layout->envFile('pr-9'));
        self::assertSame('demo_preview_1', $env['database']['name']);
        self::assertNotContains('leftover', $sandbox->database->tables($env['database']));
        self::assertNotContains('from somebody else', $sandbox->database->content($env['database'])['log']);

        self::assertSame(0, $sandbox->run($sandbox->layout->releaseDir('pr-9', $third), ['command' => 'database:list']), $sandbox->lastOutput);
        self::assertMatchesRegularExpression('/demo_preview_1\s+\|\s+preview\s+\|\s+db\.example\.com\s+\|\s+pr-9/', $sandbox->lastOutput);
        self::assertStringNotContainsString('pw-demo_preview_1', $sandbox->lastOutput);
    }

    public function testNoDatabaseIsAssignedWhileAnotherAssignmentRuns(): void
    {
        $sandbox = $this->sandbox(['previews' => ['max' => 2], 'sanitize' => ['enabled' => false]]);
        $first = $sandbox->upload('pr-1');
        $directory = $sandbox->layout->releaseDir('pr-1', $first);
        $sandbox->provision('pr-1', $directory);

        // Somebody else is in the middle of choosing a database for their environment.
        $other = Lock::acquire($sandbox->layout->sharedDir() . '/databases.lock', 0, 'another deploy');
        try {
            self::assertSame(1, $sandbox->deploy('pr-1', $first, null, false));
            self::assertStringContainsString('assigning databases', $sandbox->lastOutput);
            self::assertFileDoesNotExist($sandbox->layout->envFile('pr-1'), 'Nothing was assigned in the meantime.');
            self::assertSame(1, $sandbox->run($directory, ['command' => 'database:register'], (string) json_encode(['name' => 'demo_preview_2', 'password' => 'x'])));
        } finally {
            $other->release();
        }

        self::assertSame(0, $sandbox->deploy('pr-1', $first, null, false), $sandbox->lastOutput);
        self::assertSame('demo_preview_1', EnvFile::read($sandbox->layout->envFile('pr-1'))['database']['name']);
    }

    public function testDestroyNeverEmptiesADatabaseAnotherEnvironmentUses(): void
    {
        $sandbox = $this->sandbox(['previews' => ['max' => 2], 'sanitize' => ['enabled' => false]]);
        $first = $sandbox->upload('pr-1');
        self::assertSame(0, $sandbox->deploy('pr-1', $first), $sandbox->lastOutput);
        $second = $sandbox->upload('pr-2');
        self::assertSame(0, $sandbox->deploy('pr-2', $second), $sandbox->lastOutput);
        $kept = EnvFile::read($sandbox->layout->envFile('pr-1'))['database'];
        $before = $sandbox->database->content($kept);
        self::assertNotSame([], $before['tables']);

        // Two environments point at one database, as after a mistake made by hand.
        $settings = EnvFile::read($sandbox->layout->envFile('pr-2'));
        $settings['database'] = $kept;
        EnvFile::write($sandbox->layout->envFile('pr-2'), $settings);

        self::assertSame(0, $sandbox->run($sandbox->layout->releaseDir('pr-1', $first), ['command' => 'env:destroy', 'environment' => 'pr-2', '--yes' => true]), $sandbox->lastOutput);
        self::assertStringContainsString('used by another environment', $sandbox->lastOutput);
        self::assertSame($before, $sandbox->database->content($kept));
        self::assertDirectoryDoesNotExist($sandbox->layout->envDir('pr-2'));
    }

    public function testCredentialsWrittenDownAheadAreNotUsedUntilConfirmed(): void
    {
        $sandbox = $this->sandbox(['sanitize' => ['enabled' => false]]);
        $release = $sandbox->upload('dev');
        $directory = $sandbox->layout->releaseDir('dev', $release);
        $credentials = (string) json_encode(['name' => 'demo_dev', 'user' => 'u1', 'password' => 'first-password']);

        // The workflow stores the credentials, then stops before the database is known to exist.
        self::assertSame(0, $sandbox->run($directory, ['command' => 'database:register', '--pending' => true], $credentials), $sandbox->lastOutput);
        self::assertSame(1, $sandbox->deploy('dev', $release, null, false), 'Nothing is deployed onto credentials that were never confirmed.');
        self::assertFileDoesNotExist($sandbox->layout->envFile('dev'));
        $sandbox->run($directory, ['command' => 'env:preflight', 'environment' => 'dev']);
        $answer = json_decode($sandbox->lastOutput, true);
        self::assertSame('demo_dev', $answer['database']);
        self::assertSame(['demo_dev'], $answer['pending']);
        self::assertSame(0, $sandbox->run($directory, ['command' => 'database:list']));
        self::assertStringContainsString('not confirmed', $sandbox->lastOutput);
        self::assertStringNotContainsString('first-password', $sandbox->lastOutput);

        // A later attempt may write other credentials down, as long as none were confirmed.
        $second = (string) json_encode(['name' => 'demo_dev', 'user' => 'u2', 'password' => 'second-password']);
        self::assertSame(0, $sandbox->run($directory, ['command' => 'database:register', '--pending' => true], $second), $sandbox->lastOutput);

        // But not while another run may be creating the database with what it wrote down.
        $third = (string) json_encode(['name' => 'demo_dev', 'user' => 'u3', 'password' => 'third-password']);
        self::assertSame(75, $sandbox->run($directory, ['command' => 'database:register', '--pending' => true, '--owner' => 'run-1'], $third));
        self::assertStringContainsString('Another run', $sandbox->lastOutput);
        self::assertSame(0, $sandbox->run($directory, ['command' => 'database:register', '--pending' => true], $second), 'The run itself may try again.');
        // A run that vanished does not block the database for ever.
        $pool = EnvFile::read($sandbox->layout->databasePoolFile());
        $pool['demo_dev']['reserved_at'] = time() - 3600;
        EnvFile::write($sandbox->layout->databasePoolFile(), $pool);
        self::assertSame(0, $sandbox->run($directory, ['command' => 'database:register', '--pending' => true, '--owner' => 'run-1'], $second), $sandbox->lastOutput);
        self::assertSame(75, $sandbox->run($directory, ['command' => 'database:register', '--pending' => true, '--owner' => 'run-2'], $third));

        self::assertSame(0, $sandbox->run($directory, ['command' => 'database:confirm', 'name' => 'demo_dev']), $sandbox->lastOutput);
        self::assertSame(0, $sandbox->run($directory, ['command' => 'database:confirm', 'name' => 'demo_dev']), 'Confirming twice is harmless.');
        self::assertSame(1, $sandbox->run($directory, ['command' => 'database:confirm', 'name' => 'demo_prod']), 'Nothing to confirm.');

        // Confirmed credentials are never replaced by ones that are only written down.
        self::assertSame(1, $sandbox->run($directory, ['command' => 'database:register', '--pending' => true], $credentials));
        self::assertSame(0, $sandbox->deploy('dev', $release, null, false), $sandbox->lastOutput);
        $database = EnvFile::read($sandbox->layout->envFile('dev'))['database'];
        self::assertSame('u2', $database['user']);
        self::assertSame('second-password', $database['password']);
        $sandbox->run($directory, ['command' => 'env:preflight', 'environment' => 'dev']);
        self::assertSame([], json_decode($sandbox->lastOutput, true)['pending']);
        // Nothing about the reservation is kept once it is confirmed.
        self::assertSame(
            ['added', 'host', 'kind', 'name', 'password', 'port', 'user'],
            (static function (array $entry): array { $keys = array_keys($entry); sort($keys); return $keys; })(EnvFile::read($sandbox->layout->databasePoolFile())['demo_dev']),
        );
    }

    public function testConfirmationCoversOnlyTheCredentialsThatWereTried(): void
    {
        $sandbox = $this->sandbox(['sanitize' => ['enabled' => false]]);
        $directory = $sandbox->layout->releaseDir('dev', $sandbox->upload('dev'));
        $first = ['host' => 'db.example.com', 'port' => 3306, 'name' => 'demo_dev', 'user' => 'u1', 'password' => 'first-password'];
        $sandbox->run($directory, ['command' => 'database:register', '--pending' => true], (string) json_encode($first));
        $pool = $sandbox->context($directory)->databasePool();

        // The credentials were replaced between the login and the confirmation.
        $sandbox->run($directory, ['command' => 'database:register', '--pending' => true], (string) json_encode(['password' => 'other-password'] + $first));
        self::assertFalse($pool->locked(static fn (): bool => $pool->confirm('demo_dev', $first)));
        self::assertNull($pool->get('demo_dev'));

        self::assertTrue($pool->locked(static fn (): bool => $pool->confirm('demo_dev', ['password' => 'other-password'] + $first)));
        self::assertSame('other-password', $pool->get('demo_dev')['password']);
    }

    public function testDatabaseNamesOutsideTheProjectAreNotRegistered(): void
    {
        $sandbox = $this->sandbox(['previews' => ['max' => 2]]);
        $directory = $sandbox->layout->releaseDir('dev', $sandbox->upload('dev'));

        foreach (['other_dev', 'demo_unknown', 'demo_preview_3', 'demo_dev; DROP', ''] as $name) {
            self::assertSame(1, $sandbox->run($directory, ['command' => 'database:register'], (string) json_encode(['name' => $name, 'password' => 'x'])), $name);
        }
        self::assertSame(1, $sandbox->run($directory, ['command' => 'database:register'], (string) json_encode(['name' => 'demo_dev'])), 'A password is required');
        self::assertSame(0, $sandbox->run($directory, ['command' => 'database:register'], (string) json_encode(['name' => 'demo_dev', 'password' => 'x'])), $sandbox->lastOutput);
        self::assertSame('0600', substr(sprintf('%o', fileperms($sandbox->layout->databasePoolFile())), -4));
    }
}
