<?php

declare(strict_types=1);

namespace ActiveDrupal\Host;

use ActiveDrupal\Config\EnvironmentName;
use ActiveDrupal\Config\ProjectConfig;

/**
 * Every path the toolkit uses on the host, in one place.
 *
 * <root>/<project>/
 *   bin/                      wrapper script and helper binaries
 *   shared/                   data shared by all environments
 *   envs/<env>/
 *     env.php                 settings and secrets of the environment
 *     releases/<id>/          one directory per release
 *     current -> releases/<id>
 *     files/public, files/private, tmp, backups
 *     state.json, deploy.lock
 */
final class Layout
{
    public readonly string $projectRoot;

    public function __construct(string $projectRoot)
    {
        if ($projectRoot === '' || $projectRoot[0] !== '/') {
            throw new \InvalidArgumentException('The project root must be an absolute path.');
        }
        $this->projectRoot = rtrim($projectRoot, '/');
    }

    /**
     * Builds the layout from the configuration and the home directory of the host user.
     */
    public static function forProject(ProjectConfig $config, string $home): self
    {
        $root = $config->hostRoot[0] === '/' ? $config->hostRoot : rtrim($home, '/') . '/' . $config->hostRoot;

        return new self($root . '/' . $config->project);
    }

    /**
     * Detects the layout from a path inside <root>/<project>/envs/<env>/releases/<id>.
     */
    public static function fromReleasePath(string $path): ?self
    {
        if (preg_match('#^(/.+)/envs/[^/]+/releases/[^/]+(/.*)?$#D', $path, $matches) === 1) {
            return new self($matches[1]);
        }

        return null;
    }

    public function envsDir(): string
    {
        return $this->projectRoot . '/envs';
    }

    public function envDir(string $env): string
    {
        return $this->envsDir() . '/' . EnvironmentName::assertValid($env);
    }

    public function releasesDir(string $env): string
    {
        return $this->envDir($env) . '/releases';
    }

    public function releaseDir(string $env, string $release): string
    {
        return $this->releasesDir($env) . '/' . ReleaseId::assertValid($release);
    }

    public function currentLink(string $env): string
    {
        return $this->envDir($env) . '/current';
    }

    public function envFile(string $env): string
    {
        return $this->envDir($env) . '/env.php';
    }

    public function publicFilesDir(string $env): string
    {
        return $this->envDir($env) . '/files/public';
    }

    public function privateFilesDir(string $env): string
    {
        return $this->envDir($env) . '/files/private';
    }

    public function tmpDir(string $env): string
    {
        return $this->envDir($env) . '/tmp';
    }

    public function backupsDir(string $env): string
    {
        return $this->envDir($env) . '/backups';
    }

    public function stateFile(string $env): string
    {
        return $this->envDir($env) . '/state.json';
    }

    public function maintenanceFile(string $env): string
    {
        return $this->envDir($env) . '/maintenance';
    }

    public function lockFile(string $env): string
    {
        return $this->envDir($env) . '/deploy.lock';
    }

    public function sharedDir(): string
    {
        return $this->projectRoot . '/shared';
    }

    public function sanitizedDump(): string
    {
        return $this->sharedDir() . '/sanitized/latest.sql.gz';
    }

    public function sanitizedMeta(): string
    {
        return $this->sharedDir() . '/sanitized/latest.json';
    }

    public function resticRepository(): string
    {
        return $this->sharedDir() . '/restic';
    }

    public function databasePoolFile(): string
    {
        return $this->sharedDir() . '/databases.php';
    }

    public function backupSecretsFile(): string
    {
        return $this->sharedDir() . '/backup.php';
    }

    public function binDir(): string
    {
        return $this->projectRoot . '/bin';
    }

    public function wrapper(): string
    {
        return $this->binDir() . '/active-drupal';
    }

    public function resticBinary(): string
    {
        return $this->binDir() . '/restic';
    }

    /**
     * Returns the path of $target relative to the directory $fromDir.
     *
     * Both arguments must be absolute. Used for symlinks, which have to stay
     * valid when the same directory tree is mounted under another prefix.
     */
    public static function relativePath(string $fromDir, string $target): string
    {
        if ($fromDir === '' || $target === '' || $fromDir[0] !== '/' || $target[0] !== '/') {
            throw new \InvalidArgumentException('relativePath() needs two absolute paths.');
        }
        $from = array_values(array_filter(explode('/', $fromDir), static fn (string $part): bool => $part !== ''));
        $to = array_values(array_filter(explode('/', $target), static fn (string $part): bool => $part !== ''));
        $common = 0;
        while (isset($from[$common], $to[$common]) && $from[$common] === $to[$common]) {
            $common++;
        }
        $parts = array_merge(array_fill(0, count($from) - $common, '..'), array_slice($to, $common));

        return $parts === [] ? '.' : implode('/', $parts);
    }
}
