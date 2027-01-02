<?php

declare(strict_types=1);

namespace ActiveDrupal\Service;

use ActiveDrupal\Config\Environment;
use ActiveDrupal\Config\ProjectConfig;
use ActiveDrupal\Context;
use ActiveDrupal\Drupal\Dr;
use ActiveDrupal\Host\Layout;
use ActiveDrupal\Host\Lock;
use ActiveDrupal\Host\ReleaseId;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Puts an uploaded release live, and takes it back when that goes wrong.
 */
final class Deployer
{
    private const SETTINGS_MARKER = 'active-drupal/drupal/settings.php';

    public function __construct(
        private readonly Context $context,
        private readonly EnvironmentManager $environments,
        private readonly SmokeTest $smokeTest,
    ) {
    }

    /**
     * @param array<string, mixed> $input optional "database" and "protect" values for a new environment
     *
     * @throws DeployFailedException when the release did not go live; the previous release is back in place
     */
    public function deploy(string $env, string $release, array $input = []): void
    {
        $context = $this->context;
        $layout = $context->layout();
        $releaseDir = $layout->releaseDir($env, ReleaseId::assertValid($release));
        $configFile = $releaseDir . '/' . ProjectConfig::FILE_NAME;
        if (!is_file($configFile)) {
            throw new DeployFailedException(sprintf('Release %s was not uploaded to %s (no %s found).', $release, $releaseDir, ProjectConfig::FILE_NAME));
        }
        $config = ProjectConfig::load($configFile);
        $environment = $config->environment($env);
        if (!$environment->hasRoute()) {
            throw new DeployFailedException(sprintf('"%s" is an internal environment and cannot be deployed to.', $env));
        }

        $lock = Lock::acquire($layout->lockFile($env), 900, 'deploy ' . $release);
        try {
            if (($reason = $context->maintenance()->reason($env)) !== null) {
                throw new DeployFailedException(sprintf(
                    '"%1$s" is closed for maintenance (%2$s). Check it, reopen it with "active-drupal maintenance %1$s --off", then deploy again.',
                    $env,
                    $reason
                ));
            }
            $context->step(sprintf('Deploying release %s to "%s" (%s)', $release, $env, (string) $environment->url()));
            if ($this->environments->ensure($config, $environment, $input)) {
                $context->info(sprintf('Created environment "%s".', $env));
            }
            $releases = $context->releases();
            if (($problems = $releases->problems($env, $release)) !== []) {
                throw new DeployFailedException(implode("\n", $problems));
            }
            $this->prepareRelease($env, $releaseDir);

            $data = $context->envData($env);
            $db = $data['database'];
            $database = $context->database($env);
            $database->waitUntilReachable($db);
            $dr = $context->dr($config);
            if (($problem = $dr->problem($releaseDir)) !== null) {
                throw new DeployFailedException($problem);
            }
            $envFile = $layout->envFile($env);
            $previous = $releases->current($env);
            $state = $context->state($env);
            $snapshot = null;
            $before = null;
            $changes = null;

            if ($database->hasDrupal($db)) {
                $mode = 'update';
                $snapshot = $layout->backupsDir($env) . '/predeploy-' . $release . '.sql.gz';
                $context->step('Saving a database snapshot before the deploy');
                $database->dump($db, $snapshot);
                $this->rotate($layout->backupsDir($env), 'predeploy-', $config->int('backup.keep_predeploy', 3, 1, 20));
            } else {
                if ($database->tables($db) !== []) {
                    $context->warn('The database holds tables but no complete Drupal site; starting from an empty database.');
                    $database->dropAllTables($db);
                }
                $seed = $layout->sanitizedDump();
                if (!$environment->isProduction() && is_file($seed) && (bool) $config->get('deploy.seed', true)) {
                    $mode = 'seed';
                    $context->step('New environment: loading the sanitized copy of production');
                    $database->import($db, $seed);
                } else {
                    $mode = 'install';
                }
            }

            // A new environment is built completely before its address points at it: a site with an
            // empty database would offer Drupal's installer to whoever finds the address first.
            $activated = false;
            if ($mode === 'update') {
                $before = $this->fingerprint($database, $db);
            }
            try {
                if ($mode === 'install') {
                    $this->install($config, $environment, $releaseDir, $envFile);
                } elseif ($mode === 'seed') {
                    $context->step('Applying this release to the copied data (dr deploy)');
                    $this->applyRelease($dr, $environment, $releaseDir, $envFile);
                }
                $context->step('Switching the live release');
                $releases->activate($env, $release);
                $activated = true;
                $context->info($context->adapter($config)->linkRoute($environment, $layout->currentLink($env) . '/web'));
                if ($mode === 'update') {
                    $context->step('Running database updates and importing configuration (dr deploy)');
                    $this->applyRelease($dr, $environment, $releaseDir, $envFile);
                    $after = $this->fingerprint($database, $db);
                    if ($before !== null && $after !== null) {
                        $changes = [
                            'updates' => $before['updates'] !== $after['updates'],
                            'configuration' => $before['configuration'] !== $after['configuration'],
                        ];
                    }
                }
                $this->smoke($config, $environment, $data, $release);
            } catch (\Throwable $e) {
                $context->output->writeln('<error>The deploy failed: ' . $this->firstLine($e->getMessage()) . '</error>');
                $restored = $this->recover($config, $environment, $previous, $snapshot, $mode, $activated);
                $state->addDeployment([
                    'release' => $release,
                    'result' => $restored ? 'rolled-back' : 'failed',
                    'mode' => $mode,
                    'previous' => $previous,
                    'error' => $this->firstLine($e->getMessage()),
                ])->save();

                throw new DeployFailedException(
                    $e->getMessage() . "\n" . match (true) {
                        $restored => sprintf('Rolled back: "%s" is serving release %s again.', $env, (string) $previous),
                        $previous === null => 'Nothing was live before, so the environment was taken offline and its database emptied.',
                        default => sprintf('The automatic rollback to release %s did not complete: check "%s" by hand.', $previous, $env),
                    },
                    0,
                    $e
                );
            }

            $state->addDeployment(['release' => $release, 'result' => 'ok', 'mode' => $mode, 'previous' => $previous, 'changes' => $changes] + $this->releaseInfo($releaseDir))
                ->set('last_activity', \ActiveDrupal\Host\State::now())
                ->save();
            $removed = $releases->prune($env, $config->int('deploy.keep_releases', 3, 1, 20), [$previous]);
            if ($removed !== []) {
                $context->info('Removed old releases: ' . implode(', ', $removed));
            }
            $context->step(sprintf('Release %s is live on %s', $release, (string) $environment->url()));
        } finally {
            $lock->release();
        }
    }

    /**
     * Switches an environment back to an earlier release.
     */
    public function rollback(string $env, ?string $to = null, bool $withDatabase = false): string
    {
        $context = $this->context;
        $layout = $context->layout();
        $config = $context->configFor($env);
        $environment = $config->environment($env);
        $lock = Lock::acquire($layout->lockFile($env), 900, 'rollback');
        try {
            $releases = $context->releases();
            $current = $releases->current($env);
            if ($current === null) {
                throw new \RuntimeException(sprintf('Environment "%s" has no live release.', $env));
            }
            $state = $context->state($env);
            $target = $to !== null ? ReleaseId::assertValid($to) : $state->previousSuccessful($current);
            if ($target === null) {
                $older = array_values(array_filter($releases->all($env), static fn (string $id): bool => strcmp($id, $current) < 0));
                $target = $older === [] ? null : end($older);
            }
            if ($target === null || $target === $current || !is_dir($layout->releaseDir($env, $target))) {
                throw new \RuntimeException(sprintf('No earlier release to roll back to. Available: %s.', implode(', ', $releases->all($env))));
            }
            $data = $context->envData($env);
            $context->step(sprintf('Rolling "%s" back from %s to %s', $env, $current, $target));
            if ($withDatabase) {
                $snapshot = $layout->backupsDir($env) . '/predeploy-' . $current . '.sql.gz';
                if (!is_file($snapshot)) {
                    throw new \RuntimeException(sprintf('No database snapshot from before release %s was found, so the database cannot be taken back.', $current));
                }
                $database = $context->database($env);
                $database->dump($data['database'], $layout->backupsDir($env) . '/prerollback-' . gmdate('Ymd-His') . '.sql.gz');
                $this->rotate($layout->backupsDir($env), 'prerollback-', 2);
                // Nobody may reach the site while its database is empty or half loaded. When the
                // import fails the environment stays closed until someone has looked at it.
                $closedHere = $context->maintenance()->enable($env, 'rollback in progress');
                $releases->activate($env, $target);
                $context->step('Restoring the database snapshot taken before the newer release');
                $database->dropAllTables($data['database']);
                $database->import($data['database'], $snapshot);
                $this->assertDrupal($database, $data['database']);
                // A closure that was there before, for example one made by hand, is not ours to lift.
                if ($closedHere) {
                    $context->maintenance()->disable($env);
                }
            } else {
                $releases->activate($env, $target);
            }
            $context->dr($config)->mustRun($layout->releaseDir($env, $target), $layout->envFile($env), $environment->url(), ['cache:rebuild']);
            if ($context->maintenance()->active($env)) {
                $context->warn(sprintf('"%1$s" was closed for maintenance before and stays closed: reopen it with "active-drupal maintenance %1$s --off".', $env));
            } else {
                $this->smoke($config, $environment, $data, $target);
            }
            $state->addDeployment(['release' => $target, 'result' => 'ok', 'mode' => 'rollback', 'previous' => $current])->save();
            $context->step(sprintf('"%s" is serving release %s', $env, $target));

            return $target;
        } finally {
            $lock->release();
        }
    }

    /**
     * Writes the version of a release into it. The version follows from what the deploy changed, so
     * it exists only when the release is live already. In the release, and not in the database, it
     * stays right after a rollback.
     */
    public function setVersion(string $env, string $release, string $version): void
    {
        if (preg_match('/^v\d{1,6}\.\d{1,6}\.\d{1,6}$/D', $version) !== 1) {
            throw new \RuntimeException('A version looks like v1.4.2.');
        }
        $context = $this->context;
        $layout = $context->layout();
        $file = $layout->releaseDir($env, ReleaseId::assertValid($release)) . '/.release.json';
        $lock = Lock::acquire($layout->lockFile($env), 900, 'version ' . $version);
        try {
            if (!is_dir(dirname($file))) {
                throw new \RuntimeException(sprintf('Release %s is not on the host any more.', $release));
            }
            $info = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            $info = ['version' => $version] + (is_array($info) ? $info : ['release' => $release]);
            // Replaced, not changed: releases share unchanged files as hard links.
            (new Filesystem())->dumpFile($file, json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
            if ($context->releases()->current($env) === $release) {
                $config = $context->configFor($env);
                // Pages were cached without the version since the release went live.
                $context->dr($config)->mustRun($layout->releaseDir($env, $release), $layout->envFile($env), $config->environment($env)->url(), ['cache:rebuild']);
            }
            $context->step(sprintf('Release %s is %s', $release, $version));
        } finally {
            $lock->release();
        }
    }

    /**
     * Only for the record, so a deploy never fails because of it.
     *
     * @param array<string, mixed> $db
     *
     * @return array{updates: string, configuration: string}|null
     */
    private function fingerprint(\ActiveDrupal\Drupal\Database $database, array $db): ?array
    {
        try {
            return $database->fingerprint($db);
        } catch (\Throwable $e) {
            $this->context->warn('Could not tell what the deploy changes in the database: ' . $this->firstLine($e->getMessage()));

            return null;
        }
    }

    private function prepareRelease(string $env, string $releaseDir): void
    {
        $layout = $this->context->layout();
        $default = $releaseDir . '/web/sites/default';
        if (!is_dir($default)) {
            throw new DeployFailedException('The release has no web/sites/default directory.');
        }
        @chmod($default, 0755);
        $settings = $default . '/settings.php';
        if (!is_file($settings) || !str_contains((string) file_get_contents($settings), self::SETTINGS_MARKER)) {
            throw new DeployFailedException(
                "web/sites/default/settings.php must be committed and must include the active-drupal settings. Add this at its end:\n\n"
                . "  \$active_drupal_settings = \$app_root . '/../vendor/radimklaska/" . self::SETTINGS_MARKER . "';\n"
                . "  if (file_exists(\$active_drupal_settings)) {\n    include \$active_drupal_settings;\n  }\n"
            );
        }
        // Drupal warns in its status report as long as the web server may change this file.
        if (!@chmod($settings, 0444)) {
            $this->context->warn('Could not make web/sites/default/settings.php read-only.');
        }
        if (!str_contains((string) file_get_contents($releaseDir . '/web/index.php'), 'active-drupal release handover')) {
            $this->context->warn(
                'web/index.php lacks the release handover block, so PHP may keep serving the previous release for some minutes. '
                . 'Add "radimklaska/active-drupal" to extra.drupal-scaffold.allowed-packages in composer.json.'
            );
        }
        $link = $default . '/files';
        $target = Layout::relativePath($default, $layout->publicFilesDir($env));
        if (is_link($link)) {
            if (readlink($link) === $target) {
                return;
            }
            unlink($link);
        } elseif (is_dir($link)) {
            $content = array_diff(scandir($link) ?: [], ['.', '..', '.htaccess', '.gitkeep', '.gitignore']);
            if ($content !== []) {
                throw new DeployFailedException('web/sites/default/files in the release is not empty. Uploaded files live outside releases; leave that directory out of the build.');
            }
            $this->context->releases()->removeTree($link);
        }
        if (!symlink($target, $link)) {
            throw new DeployFailedException(sprintf('Cannot link %s to the environment\'s files directory.', $link));
        }
    }

    private function install(ProjectConfig $config, Environment $environment, string $releaseDir, string $envFile): void
    {
        $context = $this->context;
        $dr = $context->dr($config);
        $arguments = $config->installArguments();
        $context->step('Empty database: installing the site (site:install ' . implode(' ', $arguments) . ')');
        // The installer takes the first password as an argument only. It is random, hidden in the output and
        // replaced straight away below, before the site is reachable. Log in with one-time links
        // (dr user:login).
        $context->shell()->mask($password = Secrets::token(32));
        $dr->mustRun($releaseDir, $envFile, $environment->url(), array_merge(
            ['site:install'],
            $arguments,
            ['--account-name=' . (string) $config->get('deploy.install.account', 'admin'), '--account-pass=' . $password]
        ));
        $this->scrambleAdministratorPassword($config, $environment, $releaseDir, $envFile);

        // A site installed from a profile is a different site than the one the configuration was
        // exported from, as far as Drupal can tell. Give it that site's identity, then bring it to
        // the state of the release the same way every later deploy does.
        $dr->mustRun($releaseDir, $envFile, $environment->url(), ['php:script', dirname(__DIR__, 2) . '/drupal/align-site-uuid.php']);
        $context->step('Applying the configuration of this release (dr deploy)');
        $dr->mustRun($releaseDir, $envFile, $environment->url(), ['deploy']);
        // Modules that change what is imported (Configuration Split) take part from the second import on.
        $dr->mustRun($releaseDir, $envFile, $environment->url(), ['config:import']);

        foreach ($config->installPostSteps() as $step) {
            $context->step('After install: dr ' . implode(' ', $step));
            $dr->mustRun($releaseDir, $envFile, $environment->url(), $step);
        }
        $dr->mustRun($releaseDir, $envFile, $environment->url(), ['cache:rebuild']);
    }

    /**
     * Brings an existing database to the code and configuration of a release.
     *
     * "dr" runs all steps of "deploy" in one process. When the import uninstalls a module, that
     * process still finds its classes and caches them again after its own cache rebuild, and every
     * page of the site then fails. A rebuild in a process of its own starts without them.
     */
    private function applyRelease(Dr $dr, Environment $environment, string $releaseDir, string $envFile): void
    {
        $dr->mustRun($releaseDir, $envFile, $environment->url(), ['deploy']);
        $dr->mustRun($releaseDir, $envFile, $environment->url(), ['cache:rebuild']);
    }

    /**
     * Gives the first account a password nobody has seen.
     *
     * The value travels in the environment of the "dr" process, which only the
     * account itself can read; command line arguments are visible more widely.
     */
    private function scrambleAdministratorPassword(ProjectConfig $config, Environment $environment, string $releaseDir, string $envFile): void
    {
        $this->context->dr($config)->mustRun(
            $releaseDir,
            $envFile,
            $environment->url(),
            ['php:eval', '$account = \\Drupal\\user\\Entity\\User::load(1); $account->setPassword(getenv("ACTIVE_DRUPAL_NEW_PASSWORD")); $account->save();'],
            false,
            300.0,
            null,
            ['ACTIVE_DRUPAL_NEW_PASSWORD' => Secrets::token(40)]
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function smoke(ProjectConfig $config, Environment $environment, array $data, string $release): void
    {
        if (!(bool) $config->get('deploy.smoke.enabled', true)) {
            return;
        }
        $path = (string) $config->get('deploy.smoke.path', '/');
        $url = $environment->url() . '/' . ltrim($path, '/');
        $url .= (str_contains($url, '?') ? '&' : '?') . 'active-drupal-check=' . substr($release, -7);
        $auth = isset($data['protect']['user'], $data['protect']['password'])
            ? ['user' => (string) $data['protect']['user'], 'password' => (string) $data['protect']['password']]
            : null;
        $this->context->step('Checking that the site answers');
        $problem = $this->smokeTest->check(
            $url,
            $auth,
            $config->int('deploy.smoke.status', 200, 100, 599),
            (string) $config->get('deploy.smoke.contains', ''),
            $config->int('deploy.smoke.attempts', 5, 1, 20),
            (bool) $config->get('deploy.smoke.verify_tls', true),
        );
        if ($problem !== null) {
            throw new \RuntimeException('Smoke test failed. ' . $problem);
        }
    }

    /**
     * @return bool true when an earlier release is live again
     */
    private function recover(ProjectConfig $config, Environment $environment, ?string $previous, ?string $snapshot, string $mode, bool $activated): bool
    {
        $context = $this->context;
        $layout = $context->layout();
        $env = $environment->name;
        try {
            $database = $context->database($env);
            $db = $context->envData($env)['database'];
            if ($previous === null) {
                // Nothing was live before. Take the half-made site off its address first, then empty
                // the database so that the next attempt starts clean.
                if ($activated) {
                    $context->info($context->adapter($config)->unlinkRoute($environment));
                    @unlink($layout->currentLink($env));
                }
                $database->dropAllTables($db);

                return false;
            }
            $context->step(sprintf('Rolling back to release %s', $previous));
            if ($activated) {
                $context->releases()->activate($env, $previous);
            }
            if ($snapshot !== null && is_file($snapshot)) {
                $context->step('Restoring the database snapshot taken before the deploy');
                $closedHere = $context->maintenance()->enable($env, 'rollback in progress');
                $database->dropAllTables($db);
                $database->import($db, $snapshot);
                $this->assertDrupal($database, $db);
                if ($closedHere) {
                    $context->maintenance()->disable($env);
                }
            } elseif ($mode !== 'update') {
                // The release that is live again had no usable database before this deploy either.
                $database->dropAllTables($db);
            }
            $context->dr($config)->run($layout->releaseDir($env, $previous), $layout->envFile($env), $environment->url(), ['cache:rebuild']);

            return true;
        } catch (\Throwable $e) {
            $context->output->writeln('<error>The rollback itself failed: ' . $this->firstLine($e->getMessage()) . '</error>');
            if ($context->maintenance()->active($env)) {
                $context->output->writeln(sprintf(
                    '<error>"%1$s" stays closed to visitors (503). Check its database, then run "active-drupal maintenance %1$s --off".</error>',
                    $env
                ));
            }

            return false;
        }
    }

    /**
     * @param array<string, mixed> $db
     */
    private function assertDrupal(\ActiveDrupal\Drupal\Database $database, array $db): void
    {
        if (!$database->hasDrupal($db)) {
            throw new \RuntimeException('The restored database does not hold a complete Drupal site.');
        }
    }

    /**
     * Keeps the newest $keep files with the given prefix and deletes the rest.
     */
    public function rotate(string $directory, string $prefix, int $keep): void
    {
        $files = glob($directory . '/' . $prefix . '*') ?: [];
        usort($files, static fn (string $a, string $b): int => (filemtime($a) <=> filemtime($b)) ?: strcmp($a, $b));
        foreach (array_slice($files, 0, max(0, count($files) - $keep)) as $file) {
            @unlink($file);
        }
    }

    /**
     * @return array<string, string>
     */
    private function releaseInfo(string $releaseDir): array
    {
        $file = $releaseDir . '/.release.json';
        $info = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $result = [];
        foreach (['commit', 'ref'] as $key) {
            if (is_array($info) && isset($info[$key]) && is_string($info[$key])) {
                $result[$key] = substr($info[$key], 0, 200);
            }
        }

        return $result;
    }

    private function firstLine(string $message): string
    {
        return substr(trim((string) strtok($message, "\n")), 0, 500);
    }
}
