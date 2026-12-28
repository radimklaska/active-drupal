<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Integration;

use ActiveDrupal\Host\EnvFile;
use ActiveDrupal\Tests\Support\HostSandbox;
use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\TestCase;

final class BackupAndSanitizeTest extends TestCase
{
    use TempDirTrait;

    /**
     * @return array{HostSandbox, string} the sandbox and the directory of the live production release
     */
    private function production(array $config = []): array
    {
        $sandbox = new HostSandbox($this->tempDir(), $config);
        $release = $sandbox->upload('prod');
        self::assertSame(0, $sandbox->deploy('prod', $release), $sandbox->lastOutput);

        return [$sandbox, $sandbox->layout->releaseDir('prod', $release)];
    }

    private function requireRestic(): void
    {
        exec('command -v restic', $output, $code);
        if ($code !== 0) {
            self::markTestSkipped('restic is not installed on this machine.');
        }
    }

    public function testBackupAndRestoreOfDatabaseAndFiles(): void
    {
        $this->requireRestic();
        [$sandbox, $live] = $this->production();
        $layout = $sandbox->layout;
        $db = EnvFile::read($layout->envFile('prod'))['database'];
        file_put_contents($layout->publicFilesDir('prod') . '/logo.txt', 'original logo');
        mkdir($layout->privateFilesDir('prod') . '/invoices');
        file_put_contents($layout->privateFilesDir('prod') . '/invoices/1.txt', 'invoice one');
        $original = $sandbox->database->content($db);

        self::assertSame(0, $sandbox->run($live, ['command' => 'backup', 'environment' => 'prod', '--label' => 'before-change']), $sandbox->lastOutput);

        // The key that encrypts the backups was created, privately, and announced once.
        self::assertStringContainsString('backup encryption key', $sandbox->lastOutput);
        self::assertSame('0600', substr(sprintf('%o', fileperms($layout->backupSecretsFile())), -4));
        self::assertStringNotContainsString(EnvFile::read($layout->backupSecretsFile())['restic_password'], $sandbox->lastOutput);

        self::assertSame(0, $sandbox->run($live, ['command' => 'backup:list', 'environment' => 'prod', '--json' => true]), $sandbox->lastOutput);
        $backups = json_decode($sandbox->lastOutput, true);
        self::assertCount(1, $backups);
        self::assertSame('before-change', $backups[0]['label']);
        self::assertEqualsCanonicalizing(['db', 'files'], $backups[0]['kinds']);
        // Times are in UTC whatever the time zone of the host: the id is made from the same moment.
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $backups[0]['time']);
        $fromId = \DateTimeImmutable::createFromFormat('Ymd-His', substr($backups[0]['id'], 0, 15), new \DateTimeZone('UTC'));
        self::assertLessThan(120, abs((new \DateTimeImmutable($backups[0]['time']))->getTimestamp() - $fromId->getTimestamp()));

        // Damage the site, then restore.
        $sandbox->database->put($db, ['tables' => ['config'], 'log' => ['broken']]);
        file_put_contents($layout->publicFilesDir('prod') . '/logo.txt', 'defaced');
        unlink($layout->privateFilesDir('prod') . '/invoices/1.txt');
        file_put_contents($layout->publicFilesDir('prod') . '/malware.php', '<?php');

        self::assertSame(1, $sandbox->run($live, ['command' => 'restore', 'environment' => 'prod']), 'Restoring must ask for --yes');
        self::assertSame(0, $sandbox->run($live, ['command' => 'restore', 'environment' => 'prod', '--yes' => true]), $sandbox->lastOutput);

        self::assertSame($original, $sandbox->database->content($db));
        self::assertSame('original logo', file_get_contents($layout->publicFilesDir('prod') . '/logo.txt'));
        self::assertSame('invoice one', file_get_contents($layout->privateFilesDir('prod') . '/invoices/1.txt'));
        self::assertFileDoesNotExist($layout->publicFilesDir('prod') . '/malware.php');
        // The damaged state was saved before it was replaced.
        self::assertCount(1, glob($layout->backupsDir('prod') . '/prerestore-*') ?: []);
        // The release still reaches its files.
        self::assertSame('original logo', file_get_contents($live . '/web/sites/default/files/logo.txt'));
        self::assertFileDoesNotExist($layout->maintenanceFile('prod'));
    }

    public function testRestoreThatFailsPutsThePreviousDatabaseBack(): void
    {
        $this->requireRestic();
        [$sandbox, $live] = $this->production();
        $layout = $sandbox->layout;
        $db = EnvFile::read($layout->envFile('prod'))['database'];
        // A backup of something that is not a Drupal site.
        $sandbox->database->put($db, ['tables' => ['junk'], 'log' => ['not a site']]);
        self::assertSame(0, $sandbox->run($live, ['command' => 'backup', 'environment' => 'prod']), $sandbox->lastOutput);
        $good = ['tables' => ['config', 'key_value', 'users_field_data'], 'log' => ['the site as it is now']];
        $sandbox->database->put($db, $good);

        self::assertSame(1, $sandbox->run($live, ['command' => 'restore', 'environment' => 'prod', '--no-files' => true, '--yes' => true]));

        self::assertStringContainsString('did not restore a complete Drupal database', $sandbox->lastOutput);
        self::assertSame($good, $sandbox->database->content($db));
        self::assertFileDoesNotExist($layout->maintenanceFile('prod'));
    }

    public function testRestoreOfANamedBackupAndRetention(): void
    {
        $this->requireRestic();
        [$sandbox, $live] = $this->production(['backup' => ['retention' => ['last' => 2, 'daily' => 0, 'weekly' => 0, 'monthly' => 0]]]);
        $db = EnvFile::read($sandbox->layout->envFile('prod'))['database'];
        $ids = [];
        foreach (['one', 'two', 'three'] as $label) {
            $sandbox->database->put($db, ['tables' => ['config', 'key_value', 'users_field_data'], 'log' => [$label]]);
            self::assertSame(0, $sandbox->run($live, ['command' => 'backup', 'environment' => 'prod', '--label' => $label]), $sandbox->lastOutput);
            $sandbox->run($live, ['command' => 'backup:list', 'environment' => 'prod', '--json' => true]);
            $ids[$label] = json_decode($sandbox->lastOutput, true)[0]['id'];
            sleep(1);
        }

        $sandbox->run($live, ['command' => 'backup:list', 'environment' => 'prod', '--json' => true]);
        self::assertSame(['three', 'two'], array_column(json_decode($sandbox->lastOutput, true), 'label'));

        self::assertSame(0, $sandbox->run($live, ['command' => 'restore', 'environment' => 'prod', '--backup' => $ids['two'], '--no-files' => true, '--yes' => true]), $sandbox->lastOutput);
        self::assertSame(['two'], $sandbox->database->content($db)['log']);

        self::assertSame(1, $sandbox->run($live, ['command' => 'restore', 'environment' => 'prod', '--backup' => $ids['one'], '--yes' => true]));
        self::assertStringContainsString('No backup', $sandbox->lastOutput);
    }

    public function testOffsiteCopyToASecondRepository(): void
    {
        $this->requireRestic();
        $offsite = $this->tempDir() . '/offsite-bucket';
        [$sandbox, $live] = $this->production(['backup' => ['offsite' => ['enabled' => true, 'repository' => 'rclone:unused']]]);

        // Enabled without credentials: a clear refusal, and nothing half-done is reported as a backup.
        self::assertSame(1, $sandbox->run($live, ['command' => 'backup', 'environment' => 'prod']));
        self::assertStringContainsString('no storage credentials', $sandbox->lastOutput);

        self::assertSame(1, $sandbox->run($live, ['command' => 'backup:offsite-credentials'], '{"lower": "x"}'));
        self::assertSame(0, $sandbox->run($live, ['command' => 'backup:offsite-credentials'], '{"AWS_ACCESS_KEY_ID": "key-id", "AWS_SECRET_ACCESS_KEY": "key-secret"}'), $sandbox->lastOutput);
        self::assertStringNotContainsString('key-secret', $sandbox->lastOutput);
        self::assertSame('key-secret', EnvFile::read($sandbox->layout->backupSecretsFile())['offsite']['AWS_SECRET_ACCESS_KEY']);
    }

    public function testBackupsAreCopiedToS3CompatibleStorageAndRestoredFromThere(): void
    {
        $this->requireRestic();
        $repository = getenv('ACTIVE_DRUPAL_TEST_S3_REPOSITORY');
        if (!is_string($repository) || $repository === '') {
            self::markTestSkipped('No S3-compatible test storage configured.');
        }
        // A fresh path in the bucket for every run.
        $repository .= '-' . bin2hex(random_bytes(4));
        [$sandbox, $live] = $this->production(['backup' => ['offsite' => ['enabled' => true, 'repository' => $repository]]]);
        $layout = $sandbox->layout;
        $db = EnvFile::read($layout->envFile('prod'))['database'];
        file_put_contents($layout->publicFilesDir('prod') . '/logo.txt', 'original logo');
        $original = $sandbox->database->content($db);
        $credentials = (string) json_encode(['AWS_ACCESS_KEY_ID' => getenv('ACTIVE_DRUPAL_TEST_S3_KEY'), 'AWS_SECRET_ACCESS_KEY' => getenv('ACTIVE_DRUPAL_TEST_S3_SECRET')]);
        self::assertSame(0, $sandbox->run($live, ['command' => 'backup:offsite-credentials'], $credentials), $sandbox->lastOutput);

        self::assertSame(0, $sandbox->run($live, ['command' => 'backup', 'environment' => 'prod', '--label' => 'offsite-test']), $sandbox->lastOutput);
        self::assertStringContainsString('local and off-site', $sandbox->lastOutput);
        self::assertStringNotContainsString((string) getenv('ACTIVE_DRUPAL_TEST_S3_SECRET'), $sandbox->lastOutput);
        self::assertSame(0, $sandbox->run($live, ['command' => 'backup:list', 'environment' => 'prod', '--offsite' => true, '--json' => true]), $sandbox->lastOutput);
        self::assertSame(['offsite-test'], array_column(json_decode($sandbox->lastOutput, true), 'label'));

        // The host loses everything it had, the backups on it included.
        (new \Symfony\Component\Filesystem\Filesystem())->remove($layout->resticRepository());
        $sandbox->database->put($db, ['tables' => [], 'log' => []]);
        unlink($layout->publicFilesDir('prod') . '/logo.txt');

        self::assertSame(0, $sandbox->run($live, ['command' => 'restore', 'environment' => 'prod', '--offsite' => true, '--yes' => true]), $sandbox->lastOutput);
        self::assertSame($original, $sandbox->database->content($db));
        self::assertSame('original logo', file_get_contents($layout->publicFilesDir('prod') . '/logo.txt'));
    }

    public function testSanitizedCopyNeverLeavesProductionDataBehind(): void
    {
        [$sandbox, $live] = $this->production(['sanitize' => ['sql' => ["UPDATE webform_submission_data SET value = 'x'"]]]);
        $layout = $sandbox->layout;
        $scratch = EnvFile::read($layout->envFile('scratch'))['database'];
        $production = EnvFile::read($layout->envFile('prod'))['database'];
        $before = $sandbox->database->content($production);

        self::assertSame(0, $sandbox->run($live, ['command' => 'sanitize']), $sandbox->lastOutput);

        $dump = json_decode((string) gzdecode((string) file_get_contents($layout->sanitizedDump())), true);
        self::assertContains('sanitized', $dump['log']);
        self::assertContains('sql: UPDATE users_field_data SET pass = NULL', $dump['log']);
        self::assertContains("sql: UPDATE webform_submission_data SET value = 'x'", $dump['log']);
        self::assertSame('0600', substr(sprintf('%o', fileperms($layout->sanitizedDump())), -4));
        // Production itself is untouched and the scratch database is empty again.
        self::assertSame($before, $sandbox->database->content($production));
        self::assertSame([], $sandbox->database->tables($scratch));
        self::assertSame([], glob($layout->tmpDir('scratch') . '/production-*') ?: []);
        $meta = json_decode((string) file_get_contents($layout->sanitizedMeta()), true);
        self::assertSame('prod', $meta['source']);
        // Drush sanitized the scratch copy, addressed through the scratch settings file.
        $log = $sandbox->drushLog();
        self::assertSame(['scratch', 'sql:sanitize'], [end($log)['env'], end($log)['command']]);
    }

    public function testFailedSanitizingEmptiesTheScratchDatabase(): void
    {
        [$sandbox, $live] = $this->production();
        file_put_contents($live . '/.fake-fail', 'sql:sanitize');
        $scratch = EnvFile::read($sandbox->layout->envFile('scratch'))['database'];

        self::assertSame(1, $sandbox->run($live, ['command' => 'sanitize']));

        self::assertSame([], $sandbox->database->tables($scratch));
        self::assertFileDoesNotExist($sandbox->layout->sanitizedDump());
    }

    public function testSyncReplacesDataOfLowerEnvironmentsOnly(): void
    {
        [$sandbox, $live] = $this->production();
        $layout = $sandbox->layout;
        $dev = $sandbox->upload('dev');
        self::assertSame(0, $sandbox->deploy('dev', $dev), $sandbox->lastOutput);
        file_put_contents($layout->publicFilesDir('prod') . '/photo.txt', 'photo');
        mkdir($layout->publicFilesDir('prod') . '/css');
        file_put_contents($layout->publicFilesDir('prod') . '/css/aggregated.css', 'generated');

        self::assertSame(1, $sandbox->run($live, ['command' => 'sync', 'environment' => 'dev']), 'Sync must ask for --yes');
        self::assertSame(1, $sandbox->run($live, ['command' => 'sync', 'environment' => 'prod', '--yes' => true]));
        self::assertStringContainsString('Refusing to overwrite the production database', $sandbox->lastOutput);

        self::assertSame(0, $sandbox->run($live, ['command' => 'sync', 'environment' => 'dev', '--yes' => true, '--files' => true]), $sandbox->lastOutput);

        $log = $sandbox->database->content(EnvFile::read($layout->envFile('dev'))['database'])['log'];
        self::assertContains('sanitized', $log);
        self::assertSame('deployed ' . $dev, end($log));
        self::assertSame('photo', file_get_contents($layout->publicFilesDir('dev') . '/photo.txt'));
        self::assertFileDoesNotExist($layout->maintenanceFile('dev'));
        self::assertFileDoesNotExist($layout->publicFilesDir('dev') . '/css/aggregated.css');
    }

    public function testSyncReopensWhatAFailedSyncLeftClosed(): void
    {
        [$sandbox, $live] = $this->production();
        $layout = $sandbox->layout;
        $dev = $sandbox->upload('dev');
        self::assertSame(0, $sandbox->deploy('dev', $dev), $sandbox->lastOutput);
        $sync = ['command' => 'sync', 'environment' => 'dev', '--yes' => true];

        file_put_contents($layout->releaseDir('dev', $dev) . '/.fake-fail', 'deploy');
        self::assertSame(1, $sandbox->run($live, $sync));
        self::assertFileExists($layout->maintenanceFile('dev'));

        unlink($layout->releaseDir('dev', $dev) . '/.fake-fail');
        self::assertSame(0, $sandbox->run($live, $sync), $sandbox->lastOutput);
        self::assertFileDoesNotExist($layout->maintenanceFile('dev'));

        // A closure made by hand stays.
        self::assertSame(0, $sandbox->run($live, ['command' => 'maintenance', 'environment' => 'dev', '--on' => true]), $sandbox->lastOutput);
        self::assertSame(0, $sandbox->run($live, $sync), $sandbox->lastOutput);
        self::assertFileExists($layout->maintenanceFile('dev'));
    }

    public function testDatabaseOfLowerEnvironmentsCanBeExported(): void
    {
        [$sandbox, $live] = $this->production();
        $layout = $sandbox->layout;
        $dev = $sandbox->upload('dev');
        self::assertSame(0, $sandbox->deploy('dev', $dev), $sandbox->lastOutput);

        self::assertSame(1, $sandbox->run($live, ['command' => 'database:export', 'environment' => 'prod']));
        self::assertStringContainsString('Refusing to export the production database', $sandbox->lastOutput);

        // Nothing but the dump may be written: the caller stores the output as a file.
        self::assertSame(0, $sandbox->run($live, ['command' => 'database:export', 'environment' => 'dev']), $sandbox->lastOutput);
        self::assertSame(
            $sandbox->database->content(EnvFile::read($layout->envFile('dev'))['database']),
            json_decode((string) gzdecode($sandbox->lastOutput), true),
        );
        self::assertSame([], glob($layout->tmpDir('dev') . '/export-*') ?: []);

        // A database that is being replaced is not a copy of anything.
        touch($layout->maintenanceFile('dev'));
        self::assertSame(1, $sandbox->run($live, ['command' => 'database:export', 'environment' => 'dev']));
    }

    public function testScheduledRunsWaitUntilTheSiteExists(): void
    {
        $sandbox = new HostSandbox($this->tempDir());
        $dev = $sandbox->upload('dev');
        self::assertSame(0, $sandbox->deploy('dev', $dev), $sandbox->lastOutput);
        $live = $sandbox->layout->releaseDir('dev', $dev);

        self::assertSame(0, $sandbox->run($live, ['command' => 'backup', 'environment' => 'prod', '--label' => 'scheduled', '--if-ready' => true]), $sandbox->lastOutput);
        self::assertStringContainsString('Nothing to back up yet', $sandbox->lastOutput);
        self::assertSame(0, $sandbox->run($live, ['command' => 'sanitize', '--if-ready' => true]), $sandbox->lastOutput);
        self::assertStringContainsString('Nothing to sanitize yet', $sandbox->lastOutput);
    }
}
