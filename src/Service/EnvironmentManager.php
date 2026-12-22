<?php

declare(strict_types=1);

namespace ActiveDrupal\Service;

use ActiveDrupal\Config\ConfigException;
use ActiveDrupal\Config\Environment;
use ActiveDrupal\Config\EnvironmentName;
use ActiveDrupal\Config\ProjectConfig;
use ActiveDrupal\Context;
use ActiveDrupal\Drupal\Database;
use ActiveDrupal\Host\DatabasePool;
use ActiveDrupal\Host\EnvFile;

/**
 * Creates, describes and removes environments on the host.
 */
final class EnvironmentManager
{
    public function __construct(private readonly Context $context)
    {
    }

    public function exists(string $env): bool
    {
        return is_file($this->context->layout()->envFile($env));
    }

    /**
     * Names of all environments present on the host.
     *
     * @return list<string>
     */
    public function names(): array
    {
        $directory = $this->context->layout()->envsDir();
        if (!is_dir($directory)) {
            return [];
        }
        $names = array_values(array_filter(
            scandir($directory) ?: [],
            fn (string $entry): bool => EnvironmentName::isValid($entry) && is_dir($directory . '/' . $entry)
        ));
        sort($names);

        return $names;
    }

    /**
     * Whether a new environment may be created, and which database has to be made for it first.
     *
     * @return array{exists: bool, allowed: bool, reason: string, database: ?string, scratch_database: ?string}
     *         "database" and "scratch_database" name databases that do not exist yet
     */
    public function preflight(ProjectConfig $config, Environment $environment): array
    {
        $pool = $this->context->databasePool();
        $result = ['exists' => $this->exists($environment->name), 'allowed' => true, 'reason' => '', 'database' => null, 'scratch_database' => null, 'pending' => []];

        $scratch = $config->environment(EnvironmentName::SCRATCH);
        $wantsScratch = (bool) $config->get('sanitize.enabled', true) && $config->productionEnvironment() !== null;
        if ($wantsScratch && !$this->exists($scratch->name) && $pool->get($scratch->databaseName) === null) {
            $result['scratch_database'] = $scratch->databaseName;
        }
        if ($result['exists']) {
            return $this->withPending($result, $pool);
        }

        if ($environment->type === Environment::TYPE_PREVIEW) {
            // Count the previews that are set up; an uploaded release alone does not make one.
            $previews = array_values(array_filter(
                $this->names(),
                fn (string $name): bool => $name !== $environment->name && EnvironmentName::previewNumber($name) !== null && $this->exists($name)
            ));
            if (count($previews) >= $config->previewsMax) {
                $result['allowed'] = false;
                $result['reason'] = sprintf(
                    'The limit of %d preview environments is reached (%s). Close a pull request or raise "previews.max".',
                    $config->previewsMax,
                    implode(', ', $previews)
                );

                return $result;
            }
            if ($pool->freePreview($config->databasePrefix, $config->previewsMax) === null) {
                $result['database'] = $pool->nextPreviewName($config->databasePrefix, $config->previewsMax);
                if ($result['database'] === null) {
                    $result['allowed'] = false;
                    $result['reason'] = 'Every preview database is in use. Close a pull request or raise "previews.max".';
                }
            }
        } elseif ($pool->get($environment->databaseName) === null) {
            $result['database'] = $environment->databaseName;
        }

        return $this->withPending($result, $pool);
    }

    /**
     * Tells which of the databases asked for have credentials waiting for them already.
     *
     * @param array<string, mixed> $result
     *
     * @return array<string, mixed>
     */
    private function withPending(array $result, DatabasePool $pool): array
    {
        $waiting = array_keys($pool->pending());
        $result['pending'] = array_values(array_intersect(
            array_filter([$result['database'], $result['scratch_database']], 'is_string'),
            $waiting,
        ));

        return $result;
    }

    /**
     * Creates the directories and the settings file of an environment, or refreshes them.
     *
     * A new environment takes its database from the pool of registered databases.
     *
     * @param array<string, mixed> $input optional "database" (registered first) and "protect" values
     *
     * @return bool true when the environment was created by this call
     */
    public function ensure(ProjectConfig $config, Environment $environment, array $input = []): bool
    {
        // From choosing a database until the choice is written down, nobody else may choose one:
        // two previews set up at the same moment must not end up sharing a database.
        $pool = $this->context->databasePool();

        return $pool->locked(fn (): bool => $this->ensureLocked($pool, $config, $environment, $input));
    }

    /**
     * @param array<string, mixed> $input
     */
    private function ensureLocked(DatabasePool $pool, ProjectConfig $config, Environment $environment, array $input): bool
    {
        $layout = $this->context->layout();
        $env = $environment->name;
        $created = !$this->exists($env);
        if ($created) {
            $preflight = $this->preflight($config, $environment);
            if (!$preflight['allowed']) {
                throw new \RuntimeException($preflight['reason']);
            }
        }

        $data = $created ? [] : EnvFile::read($layout->envFile($env));
        $kind = match ($environment->type) {
            Environment::TYPE_PREVIEW => DatabasePool::KIND_PREVIEW,
            Environment::TYPE_SCRATCH => DatabasePool::KIND_SCRATCH,
            default => DatabasePool::KIND_ENVIRONMENT,
        };
        $given = $input['database'] ?? null;
        if (is_array($given)) {
            // Credentials handed over directly, for example for a database made in the hosting panel.
            $name = (string) ($given['name'] ?? ($data['database']['name'] ?? $environment->databaseName));
            $pool->put([
                'host' => (string) ($given['host'] ?? $config->databaseHost),
                'port' => (int) ($given['port'] ?? $config->databasePort),
                'name' => $name,
                'user' => (string) ($given['user'] ?? $name),
                'password' => (string) ($given['password'] ?? ''),
            ], $kind);
            $data['database'] = $this->forEnvironment((array) $pool->get($name));
        } elseif (!isset($data['database']) || !is_array($data['database'])) {
            $pooled = $environment->type === Environment::TYPE_PREVIEW
                ? $pool->freePreview($config->databasePrefix, $config->previewsMax)
                : $pool->get($environment->databaseName);
            if ($pooled === null || isset($pool->usage()[(string) $pooled['name']])) {
                throw new \RuntimeException(sprintf(
                    'There is no database for environment "%s" yet. Create one and register it with "active-drupal database:register" (the deploy workflow does both).',
                    $env
                ));
            }
            $data['database'] = $this->forEnvironment($pooled);
            if ($environment->type === Environment::TYPE_PREVIEW) {
                // The database served another preview before. Make sure nothing of it is left.
                $this->context->database($env)->dropAllTables($data['database']);
            }
        }
        Database::assertComplete($data['database']);

        foreach ([$layout->releasesDir($env), $layout->publicFilesDir($env), $layout->privateFilesDir($env), $layout->tmpDir($env), $layout->backupsDir($env)] as $directory) {
            if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new \RuntimeException(sprintf('Cannot create %s', $directory));
            }
        }
        foreach ([$layout->privateFilesDir($env), $layout->tmpDir($env), $layout->backupsDir($env)] as $private) {
            chmod($private, 0700);
        }

        $protect = $input['protect'] ?? null;
        if (!$environment->isProduction() && $environment->hasRoute() && (bool) $config->get('protect.enabled', true)) {
            if (is_array($protect) && ($protect['user'] ?? '') !== '' && ($protect['password'] ?? '') !== '') {
                $data['protect'] = ['user' => (string) $protect['user'], 'password' => (string) $protect['password']];
            } elseif (!isset($data['protect'])) {
                $data['protect'] = ['user' => $config->project, 'password' => Secrets::token(20)];
            }
        } else {
            unset($data['protect']);
        }

        $data['project'] = $config->project;
        $data['env'] = $env;
        $data['type'] = $environment->type;
        $data['url'] = $environment->url();
        $data['hosts'] = $environment->host === null ? [] : [$environment->host];
        $production = $config->productionEnvironment();
        $data['production_url'] = $production === null ? null : $config->environment($production)->url();
        $data['hash_salt'] ??= Secrets::salt();
        $data['secrets'] ??= [];
        $data = array_merge($this->context->adapter($config)->environmentDefaults(), $data);

        EnvFile::write($layout->envFile($env), $data);

        return $created;
    }

    /**
     * @return array<string, string> database name by environment name
     */
    private function databaseUsers(DatabasePool $pool): array
    {
        $users = [];
        foreach ($this->names() as $name) {
            if ($this->exists($name)) {
                $database = $this->context->envData($name)['database']['name'] ?? null;
                if (is_string($database)) {
                    $users[$name] = $database;
                }
            }
        }

        return $users;
    }

    /**
     * @param array<string, mixed> $pooled
     *
     * @return array{host: string, port: int, name: string, user: string, password: string}
     */
    private function forEnvironment(array $pooled): array
    {
        return [
            'host' => (string) $pooled['host'],
            'port' => (int) $pooled['port'],
            'name' => (string) $pooled['name'],
            'user' => (string) $pooled['user'],
            'password' => (string) $pooled['password'],
        ];
    }

    /**
     * Removes an environment: its route, releases, files, backups and settings.
     *
     * The database is emptied and stays registered, ready for the next environment that needs one.
     */
    public function destroy(ProjectConfig $config, Environment $environment, bool $force = false): void
    {
        if ($environment->isProduction() && !$force) {
            throw new ConfigException('Refusing to destroy the production environment without --force.');
        }
        $layout = $this->context->layout();
        $this->context->info($this->context->adapter($config)->unlinkRoute($environment));
        $pool = $this->context->databasePool();
        $pool->locked(function () use ($pool, $environment, $layout): void {
            if ($this->exists($environment->name)) {
                $database = $this->context->envData($environment->name)['database'] ?? [];
                // Empty the database only when it is this environment's alone.
                $users = array_keys(array_filter(
                    $this->databaseUsers($pool),
                    static fn (string $name): bool => $name === (string) ($database['name'] ?? ''),
                ));
                if ($users !== [$environment->name]) {
                    $this->context->warn('The database is used by another environment too and was left as it is.');
                } else {
                    try {
                        $dropped = $this->context->database($environment->name)->dropAllTables($database);
                        $this->context->info(sprintf('Dropped %d database tables.', $dropped));
                    } catch (\Throwable $e) {
                        $this->context->warn('Could not empty the database: ' . $e->getMessage());
                    }
                }
            }
            // Removing the settings file is what frees the database for the next environment.
            $this->context->releases()->removeTree($layout->envDir($environment->name));
        });
    }
}
