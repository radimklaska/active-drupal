<?php

declare(strict_types=1);

namespace ActiveDrupal\Drupal;

use ActiveDrupal\Host\Shell;
use ActiveDrupal\Host\ShellResult;

/**
 * Runs Drush from a given release against a given environment.
 */
class Drush
{
    /**
     * @param string $php command or path of the PHP to run Drush with
     * @param string|null $pathDir directory this class may keep a "php" link in, see environment()
     */
    public function __construct(private readonly Shell $shell, private readonly string $php, private readonly ?string $pathDir = null)
    {
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env extra environment variables, the place for values that must not be arguments
     */
    public function run(
        string $releaseDir,
        string $envFile,
        ?string $uri,
        array $arguments,
        bool $stream = true,
        ?float $timeout = 1800.0,
        ?string $input = null,
        array $env = [],
    ): ShellResult {
        return $this->shell->run($this->command($releaseDir, $uri, $arguments), $releaseDir, $env + $this->environment($envFile), $input, $timeout, $stream);
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env extra environment variables, the place for values that must not be arguments
     */
    public function mustRun(
        string $releaseDir,
        string $envFile,
        ?string $uri,
        array $arguments,
        bool $stream = true,
        ?float $timeout = 1800.0,
        ?string $input = null,
        array $env = [],
    ): ShellResult {
        return $this->shell->mustRun($this->command($releaseDir, $uri, $arguments), $releaseDir, $env + $this->environment($envFile), $input, $timeout, $stream);
    }

    /**
     * @param list<string> $arguments
     *
     * @return list<string>
     */
    private function command(string $releaseDir, ?string $uri, array $arguments): array
    {
        $command = [$this->php, $this->launcher($releaseDir), '--root=' . $releaseDir . '/web', '--no-interaction'];
        if ($uri !== null) {
            $command[] = '--uri=' . $uri;
        }

        return array_merge($command, $arguments);
    }

    /**
     * The PHP file that starts Drush.
     *
     * Composer puts a shell script at vendor/bin/drush, which the chosen PHP cannot run.
     */
    private function launcher(string $releaseDir): string
    {
        foreach (['/vendor/bin/drush.php', '/vendor/drush/drush/drush.php', '/vendor/bin/drush'] as $candidate) {
            if (is_file($releaseDir . $candidate)) {
                return $releaseDir . $candidate;
            }
        }

        throw new \RuntimeException('Drush is not part of this release. Add it to the project: composer require drush/drush');
    }

    /**
     * @return array<string, string>
     */
    private function environment(string $envFile): array
    {
        $environment = ['ACTIVE_DRUPAL_ENV_FILE' => $envFile, 'COLUMNS' => '160'];
        $path = $this->pathWithPhp();
        if ($path !== null) {
            $environment['PATH'] = $path;
        }

        return $environment;
    }

    /**
     * A PATH on which "php" is the PHP this class runs Drush with.
     *
     * Drush does part of its work in further Drush processes ("drush deploy" starts one per
     * step) and starts them with whatever "php" the PATH offers. On a host with several PHP
     * versions that can be another one than the web server runs.
     */
    private function pathWithPhp(): ?string
    {
        if ($this->pathDir === null) {
            return null;
        }
        $php = $this->resolve($this->php);
        if ($php === null) {
            return null;
        }
        $link = $this->pathDir . '/php';
        if (@readlink($link) !== $php) {
            if (!is_dir($this->pathDir)) {
                mkdir($this->pathDir, 0700, true);
            }
            // Replace the link in one step: another deploy may be using it right now.
            $temporary = $link . '.' . bin2hex(random_bytes(4));
            symlink($php, $temporary);
            rename($temporary, $link);
        }

        return $this->pathDir . PATH_SEPARATOR . (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin');
    }

    private function resolve(string $command): ?string
    {
        if (str_contains($command, '/')) {
            return is_executable($command) ? (realpath($command) ?: $command) : null;
        }
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            if ($directory !== '' && is_executable($directory . '/' . $command) && !is_dir($directory . '/' . $command)) {
                return $directory . '/' . $command;
            }
        }

        return null;
    }
}
