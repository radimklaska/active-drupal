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
    public function __construct(private readonly Shell $shell, private readonly string $php)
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
        $command = [$this->php, $releaseDir . '/vendor/bin/drush', '--root=' . $releaseDir . '/web', '--no-interaction'];
        if ($uri !== null) {
            $command[] = '--uri=' . $uri;
        }

        return array_merge($command, $arguments);
    }

    /**
     * @return array<string, string>
     */
    private function environment(string $envFile): array
    {
        return ['ACTIVE_DRUPAL_ENV_FILE' => $envFile, 'COLUMNS' => '160'];
    }
}
