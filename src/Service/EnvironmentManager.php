<?php

declare(strict_types=1);

namespace ActiveDrupal\Service;

use ActiveDrupal\Config\ConfigException;
use ActiveDrupal\Config\Environment;
use ActiveDrupal\Config\EnvironmentName;
use ActiveDrupal\Config\ProjectConfig;
use ActiveDrupal\Context;
use ActiveDrupal\Drupal\Database;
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
     * Whether a new environment may be created, with the reason when not.
     *
     * @return array{exists: bool, allowed: bool, reason: string}
     */
    public function preflight(ProjectConfig $config, Environment $environment): array
    {
        if ($this->exists($environment->name)) {
            return ['exists' => true, 'allowed' => true, 'reason' => ''];
        }
        if ($environment->type === Environment::TYPE_PREVIEW) {
            // Count the previews that are set up; an uploaded release alone does not make one.
            $previews = array_values(array_filter(
                $this->names(),
                fn (string $name): bool => $name !== $environment->name && EnvironmentName::previewNumber($name) !== null && $this->exists($name)
            ));
            if (count($previews) >= $config->previewsMax) {
                return ['exists' => false, 'allowed' => false, 'reason' => sprintf(
                    'The limit of %d preview environments is reached (%s). Close a pull request or raise "previews.max".',
                    $config->previewsMax,
                    implode(', ', $previews)
                )];
            }
        }

        return ['exists' => false, 'allowed' => true, 'reason' => ''];
    }

    /**
     * Creates the directories and the settings file of an environment, or refreshes them.
     *
     * @param array<string, mixed> $input optional "database" and "protect" values, e.g. read from standard input
     *
     * @return bool true when the environment was created by this call
     */
    public function ensure(ProjectConfig $config, Environment $environment, array $input = []): bool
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

        foreach ([$layout->releasesDir($env), $layout->publicFilesDir($env), $layout->privateFilesDir($env), $layout->tmpDir($env), $layout->backupsDir($env)] as $directory) {
            if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new \RuntimeException(sprintf('Cannot create %s', $directory));
            }
        }
        foreach ([$layout->privateFilesDir($env), $layout->tmpDir($env), $layout->backupsDir($env)] as $private) {
            chmod($private, 0700);
        }

        $data = $created ? [] : EnvFile::read($layout->envFile($env));
        $database = $input['database'] ?? null;
        if (is_array($database)) {
            $data['database'] = [
                'host' => (string) ($database['host'] ?? $config->databaseHost),
                'port' => (int) ($database['port'] ?? $config->databasePort),
                'name' => (string) ($database['name'] ?? $environment->databaseName),
                'user' => (string) ($database['user'] ?? $environment->databaseName),
                'password' => (string) ($database['password'] ?? ''),
            ];
        }
        if (!isset($data['database']) || !is_array($data['database'])) {
            throw new \RuntimeException(sprintf(
                'Environment "%s" has no database settings yet. Pass them as JSON on standard input, e.g. {"database":{"name":"...","user":"...","password":"..."}}.',
                $env
            ));
        }
        Database::assertComplete($data['database']);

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
     * Removes an environment: its route, releases, files, backups and settings.
     *
     * The database itself is removed by whoever created it (for Active24, the workflow through the API).
     */
    public function destroy(ProjectConfig $config, Environment $environment, bool $force = false): void
    {
        if ($environment->isProduction() && !$force) {
            throw new ConfigException('Refusing to destroy the production environment without --force.');
        }
        $layout = $this->context->layout();
        $this->context->info($this->context->adapter($config)->unlinkRoute($environment));
        if ($this->exists($environment->name)) {
            try {
                $dropped = $this->context->database($environment->name)->dropAllTables($this->context->envData($environment->name)['database'] ?? []);
                $this->context->info(sprintf('Dropped %d database tables.', $dropped));
            } catch (\Throwable $e) {
                $this->context->warn('Could not empty the database: ' . $e->getMessage());
            }
        }
        $this->context->releases()->removeTree($layout->envDir($environment->name));
    }
}
