<?php

declare(strict_types=1);

namespace ActiveDrupal\Service;

use ActiveDrupal\Config\ProjectConfig;
use ActiveDrupal\Context;
use ActiveDrupal\Host\EnvFile;
use ActiveDrupal\Host\Lock;
use ActiveDrupal\Host\ShellException;
use ActiveDrupal\Host\ShellResult;
use ActiveDrupal\Host\State;

/**
 * Backups with restic: the database and the uploaded files of an environment,
 * kept in a repository on the host and, when enabled, copied to S3-compatible storage.
 */
final class BackupManager
{
    /** How long the question "is there a repository?" may take. */
    private const REPOSITORY_CHECK_SECONDS = 60.0;

    private const KINDS = ['db', 'files'];

    public function __construct(private readonly Context $context)
    {
    }

    /**
     * The backup secrets (repository password, off-site credentials), created on first use.
     *
     * @return array<string, mixed>
     */
    public function secrets(): array
    {
        $file = $this->context->layout()->backupSecretsFile();
        if (is_file($file)) {
            return EnvFile::read($file);
        }
        $secrets = ['restic_password' => Secrets::token(48), 'offsite' => []];
        EnvFile::write($file, $secrets);
        $this->context->warn(sprintf(
            'A new backup encryption key was written to %s. Keep a copy somewhere safe: without it the backups cannot be read.',
            $file
        ));

        return $secrets;
    }

    /**
     * Stores the access keys of the off-site storage.
     *
     * @param array<string, string> $credentials environment variables for restic, e.g. AWS_ACCESS_KEY_ID
     */
    public function setOffsiteCredentials(array $credentials): void
    {
        foreach ($credentials as $name => $value) {
            if (preg_match('/^[A-Z][A-Z0-9_]{1,60}$/D', (string) $name) !== 1 || !is_string($value) || $value === '') {
                throw new \RuntimeException('Off-site credentials must be a JSON object of environment variable names (upper case) and non-empty values.');
            }
        }
        $secrets = $this->secrets();
        $secrets['offsite'] = $credentials;
        EnvFile::write($this->context->layout()->backupSecretsFile(), $secrets);
    }

    public function offsiteEnabled(ProjectConfig $config): bool
    {
        return (bool) $config->get('backup.offsite.enabled', false);
    }

    /**
     * @return array{id: string, offsite: bool}
     */
    public function backup(string $env, string $label = 'manual'): array
    {
        $context = $this->context;
        $layout = $context->layout();
        $config = $context->configFor($env);
        $config->environment($env);
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,30}$/D', $label) !== 1) {
            throw new \RuntimeException('The label may contain lower-case letters, digits and dashes only.');
        }
        $data = $context->envData($env);
        $lock = Lock::acquire($layout->lockFile($env), 900, 'backup');
        try {
            $local = $this->localRepository();
            $this->ensureRepository($local);
            $id = gmdate('Ymd-His') . '-' . $env;
            $tags = ['--host', $config->project, '--tag', sprintf('project=%s,env=%s,id=%s,label=%s', $config->project, $env, $id, $label)];

            $context->step(sprintf('Backing up the database of "%s"', $env));
            $dump = $context->database($env)->dumpCommand($data['database']);
            try {
                $this->restic(array_merge(
                    ['backup', '--quiet', '--stdin-from-command', '--stdin-filename', 'db.sql', '--tag', 'kind=db'],
                    $tags,
                    ['--'],
                    $dump['command']
                ), $local);
            } finally {
                $dump['cleanup']();
            }

            $context->step(sprintf('Backing up the uploaded files of "%s"', $env));
            $this->restic(array_merge(['backup', '--quiet', '--tag', 'kind=files'], $tags, ['files']), $local, $layout->envDir($env));

            $this->applyRetention($config, $env, $local);

            $offsite = false;
            if ($this->offsiteEnabled($config)) {
                $context->step('Copying the backup to the off-site storage');
                $remote = $this->offsiteRepository($config);
                $this->ensureRepository($remote, $local);
                $this->restic(['copy', '--quiet', '--tag', 'env=' . $env], $remote + $this->fromRepository($local));
                $this->applyRetention($config, $env, $remote);
                $offsite = true;
            }

            $context->state($env)->set('last_backup', ['id' => $id, 'at' => State::now(), 'label' => $label, 'offsite' => $offsite])->save();
            $context->step(sprintf('Backup %s is complete%s', $id, $offsite ? ' (local and off-site)' : ''));

            return ['id' => $id, 'offsite' => $offsite];
        } finally {
            $lock->release();
        }
    }

    /**
     * Restic reports times in the time zone of the host. Everything this tool shows is in UTC.
     */
    private static function utc(string $time): string
    {
        try {
            // Restic writes nanoseconds, more digits than PHP reads.
            return (new \DateTimeImmutable((string) preg_replace('/\.\d+/', '', $time, 1)))
                ->setTimezone(new \DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s\Z');
        } catch (\Exception) {
            return $time;
        }
    }

    /**
     * @return list<array{id: string, env: string, label: string, time: string, kinds: list<string>}> newest first, times in UTC
     */
    public function listBackups(?string $env = null, bool $offsite = false): array
    {
        $config = $env === null ? $this->context->config() : $this->context->configFor($env);
        $repository = $offsite ? $this->offsiteRepository($config) : $this->localRepository();
        if (!$offsite && !is_file($repository['RESTIC_REPOSITORY'] . '/config')) {
            return [];
        }
        $arguments = ['snapshots', '--json'];
        if ($env !== null) {
            $arguments[] = '--tag';
            $arguments[] = 'env=' . $env;
        }
        $snapshots = json_decode($this->restic($arguments, $repository)->output, true);
        $backups = [];
        foreach (is_array($snapshots) ? $snapshots : [] as $snapshot) {
            $tags = [];
            foreach ($snapshot['tags'] ?? [] as $tag) {
                [$name, $value] = array_pad(explode('=', (string) $tag, 2), 2, '');
                $tags[$name] = $value;
            }
            if (!isset($tags['id'], $tags['kind'])) {
                continue;
            }
            $backups[$tags['id']] ??= ['id' => $tags['id'], 'env' => $tags['env'] ?? '', 'label' => $tags['label'] ?? '', 'time' => self::utc((string) ($snapshot['time'] ?? '')), 'kinds' => [], 'snapshots' => []];
            $backups[$tags['id']]['kinds'][] = $tags['kind'];
            $backups[$tags['id']]['snapshots'][$tags['kind']] = (string) ($snapshot['id'] ?? '');
        }
        $list = array_values($backups);
        usort($list, static fn (array $a, array $b): int => strcmp($b['id'], $a['id']));

        return $list;
    }

    /**
     * Restores the database, and optionally the files, of an environment from a backup.
     *
     * @return string the id of the restored backup
     */
    public function restore(string $env, string $backupId = 'latest', bool $withFiles = true, bool $fromOffsite = false): string
    {
        $context = $this->context;
        $layout = $context->layout();
        $config = $context->configFor($env);
        $environment = $config->environment($env);
        $backups = $this->listBackups($env, $fromOffsite);
        $backup = null;
        foreach ($backups as $candidate) {
            if (($backupId === 'latest' || $candidate['id'] === $backupId) && isset($candidate['snapshots']['db'])) {
                $backup = $candidate;
                break;
            }
        }
        if ($backup === null) {
            throw new \RuntimeException(sprintf(
                'No backup "%s" found for "%s". Available: %s.',
                $backupId,
                $env,
                $backups === [] ? 'none' : implode(', ', array_column($backups, 'id'))
            ));
        }
        $repository = $fromOffsite ? $this->offsiteRepository($config) : $this->localRepository();
        $data = $context->envData($env);
        $lock = Lock::acquire($layout->lockFile($env), 900, 'restore');
        try {
            $database = $context->database($env);
            $maintenance = $context->maintenance();
            $context->step(sprintf('Restoring backup %s into "%s"', $backup['id'], $env));
            $safety = null;
            if ($database->tables($data['database']) !== []) {
                $safety = $layout->backupsDir($env) . '/prerestore-' . gmdate('Ymd-His') . '.sql.gz';
                $database->dump($data['database'], $safety);
                $context->info('The current database was saved to ' . basename($safety) . ' first.');
                $this->rotate($layout->backupsDir($env), 'prerestore-', 2);
            }
            // Nobody may reach the site while its database is empty or half loaded.
            $closedHere = $maintenance->enable($env, 'restore in progress');
            try {
                $database->dropAllTables($data['database']);
                $database->importStream(
                    $data['database'],
                    [$layout->resticBinary(), 'dump', '--no-cache', '--quiet', $backup['snapshots']['db'], '/db.sql'],
                    $this->resticEnvironment($repository)
                );
                if (!$database->hasDrupal($data['database'])) {
                    throw new \RuntimeException('The backup did not restore a complete Drupal database.');
                }
            } catch (\Throwable $e) {
                // Put back what was there. When that works the site can be served again.
                if ($safety !== null) {
                    try {
                        $database->dropAllTables($data['database']);
                        $database->import($data['database'], $safety);
                        // Reopen only a closure made here, and only over a database that is a site again.
                        if ($closedHere && $database->hasDrupal($data['database'])) {
                            $maintenance->disable($env);
                        }
                        $context->warn('The restore failed; the database from before the restore is back in place.');
                    } catch (\Throwable) {
                        // Reported below: the environment stays closed.
                    }
                }
                if ($maintenance->active($env)) {
                    $context->output->writeln(sprintf(
                        '<error>"%1$s" stays closed to visitors (503). Check its database, then run "active-drupal maintenance %1$s --off".</error>',
                        $env
                    ));
                }

                throw $e;
            }

            if ($withFiles && isset($backup['snapshots']['files'])) {
                $context->step('Restoring the uploaded files');
                $staging = $layout->envDir($env) . '/files.restore-' . bin2hex(random_bytes(4));
                $releases = $context->releases();
                try {
                    $this->restic(['restore', '--quiet', $backup['snapshots']['files'], '--target', $staging], $repository);
                    if (!is_dir($staging . '/files')) {
                        throw new \RuntimeException('The backup holds no files directory.');
                    }
                    $old = $layout->envDir($env) . '/files.old-' . bin2hex(random_bytes(4));
                    rename($layout->envDir($env) . '/files', $old);
                    rename($staging . '/files', $layout->envDir($env) . '/files');
                    $releases->removeTree($old);
                } finally {
                    $releases->removeTree($staging);
                }
            }

            $current = $context->releases()->current($env);
            if ($current !== null) {
                $context->drush($config)->mustRun($layout->releaseDir($env, $current), $layout->envFile($env), $environment->url(), ['cache:rebuild']);
            }
            if ($closedHere) {
                $maintenance->disable($env);
            } else {
                $context->warn(sprintf('"%1$s" was closed for maintenance before the restore and stays closed: reopen it with "active-drupal maintenance %1$s --off".', $env));
            }
            $context->state($env)->set('last_restore', ['id' => $backup['id'], 'at' => State::now()])->save();
            $context->step(sprintf('Backup %s is restored', $backup['id']));

            return $backup['id'];
        } finally {
            $lock->release();
        }
    }

    /**
     * Checks the repository for damage (reads the structure, not every data blob).
     */
    public function check(bool $offsite = false): void
    {
        $this->restic(['check', '--quiet'], $offsite ? $this->offsiteRepository($this->context->config()) : $this->localRepository());
    }

    /**
     * @param array<string, string> $repository
     */
    private function applyRetention(ProjectConfig $config, string $env, array $repository): void
    {
        foreach (self::KINDS as $kind) {
            $this->restic([
                'forget', '--quiet', '--group-by', '', '--tag', sprintf('env=%s,kind=%s', $env, $kind),
                '--keep-last', (string) $config->int('backup.retention.last', 3, 1, 1000),
                '--keep-daily', (string) $config->int('backup.retention.daily', 7, 0, 1000),
                '--keep-weekly', (string) $config->int('backup.retention.weekly', 4, 0, 1000),
                '--keep-monthly', (string) $config->int('backup.retention.monthly', 6, 0, 1000),
            ], $repository);
        }
        $this->restic(['prune', '--quiet'], $repository);
    }

    /**
     * @return array<string, string>
     */
    private function localRepository(): array
    {
        return ['RESTIC_REPOSITORY' => $this->context->layout()->resticRepository(), 'RESTIC_PASSWORD' => (string) $this->secrets()['restic_password']];
    }

    /**
     * @return array<string, string>
     */
    private function offsiteRepository(ProjectConfig $config): array
    {
        $repository = (string) $config->get('backup.offsite.repository', '');
        if (preg_match('#^(s3|b2|sftp|rest|azure|gs|swift|rclone):[A-Za-z0-9@:/._~+-]+$#D', $repository) !== 1) {
            throw new \RuntimeException('"backup.offsite.repository" must be a restic repository such as s3:https://s3.eu-central-003.backblazeb2.com/my-bucket/my-site.');
        }
        $secrets = $this->secrets();
        $credentials = is_array($secrets['offsite'] ?? null) ? $secrets['offsite'] : [];
        if ($credentials === []) {
            throw new \RuntimeException('Off-site backups are enabled but no storage credentials are stored on the host. Run "active-drupal backup:offsite-credentials" (see the documentation).');
        }

        return array_map('strval', $credentials) + ['RESTIC_REPOSITORY' => $repository, 'RESTIC_PASSWORD' => (string) $secrets['restic_password']];
    }

    /**
     * @param array<string, string> $repository
     *
     * @return array<string, string>
     */
    private function fromRepository(array $repository): array
    {
        return ['RESTIC_FROM_REPOSITORY' => $repository['RESTIC_REPOSITORY'], 'RESTIC_FROM_PASSWORD' => $repository['RESTIC_PASSWORD']];
    }

    /**
     * Creates the repository when it does not exist yet.
     *
     * @param array<string, string> $repository
     * @param array<string, string>|null $like repository whose chunking parameters to share, so copies deduplicate
     */
    private function ensureRepository(array $repository, ?array $like = null): void
    {
        // Storage that has no such bucket yet may keep the backup tool retrying for
        // many minutes, so the question gets a time limit of its own.
        if ($this->restic(['cat', 'config', '--quiet'], $repository, null, false, self::REPOSITORY_CHECK_SECONDS)->successful()) {
            return;
        }
        $arguments = ['init', '--quiet'];
        $env = $repository;
        if ($like !== null) {
            $arguments[] = '--copy-chunker-params';
            $env += $this->fromRepository($like);
        }
        try {
            $this->restic($arguments, $env, null, true, 300.0);
        } catch (ShellException $e) {
            throw new \RuntimeException(
                "The backup repository could not be opened or created. Check that the storage (for example the bucket) exists and that the stored credentials may use it.\n" . $e->getMessage(),
                0,
                $e,
            );
        }
    }

    /**
     * @param array<string, string> $repository
     *
     * @return array<string, string>
     */
    private function resticEnvironment(array $repository): array
    {
        return $repository + ['GOMAXPROCS' => '2', 'RESTIC_PROGRESS_FPS' => '0.0001'];
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $repository
     */
    private function restic(array $arguments, array $repository, ?string $cwd = null, bool $must = true, float $timeout = 7200.0): ShellResult
    {
        $binary = $this->context->layout()->resticBinary();
        if (!is_executable($binary)) {
            throw new \RuntimeException(sprintf('The backup tool is not installed (%s). Run "active-drupal host:setup".', $binary));
        }
        $command = array_merge([$binary, '--no-cache'], $arguments);
        $shell = $this->context->shell();

        return $must
            ? $shell->mustRun($command, $cwd, $this->resticEnvironment($repository), null, $timeout)
            : $shell->run($command, $cwd, $this->resticEnvironment($repository), null, $timeout);
    }

    private function rotate(string $directory, string $prefix, int $keep): void
    {
        $files = glob($directory . '/' . $prefix . '*') ?: [];
        sort($files);
        foreach (array_slice($files, 0, max(0, count($files) - $keep)) as $file) {
            @unlink($file);
        }
    }
}
