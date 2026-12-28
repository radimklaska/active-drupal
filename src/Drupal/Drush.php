<?php

declare(strict_types=1);

namespace ActiveDrupal\Drupal;

use ActiveDrupal\Host\Shell;
use ActiveDrupal\Host\ShellResult;

/**
 * Runs Drush from a given release against a given environment.
 *
 * Callers use the commands and options of Drush 13. Drush 15 has no program of its own:
 * it adds commands to "dr", which belongs to Drupal core. This class translates.
 */
class Drush
{
    /**
     * @param string $php command or path of the PHP to run Drush with
     * @param string|null $pathDir directory this class may keep a "php" command in, see pathWithPhp()
     */
    public function __construct(private readonly Shell $shell, private readonly string $php, private readonly ?string $pathDir = null)
    {
    }

    /**
     * @param string|null $envFile settings of the environment; without them the site uses its own settings.php
     * @param list<string> $arguments
     * @param array<string, string> $env extra environment variables, the place for values that must not be arguments
     */
    public function run(
        string $releaseDir,
        ?string $envFile,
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
     * @param string|null $envFile settings of the environment; without them the site uses its own settings.php
     * @param list<string> $arguments
     * @param array<string, string> $env extra environment variables, the place for values that must not be arguments
     */
    public function mustRun(
        string $releaseDir,
        ?string $envFile,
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
        $launcher = $this->launcher($releaseDir);
        if (basename($launcher) === 'dr') {
            return $this->commandForDr($launcher, $releaseDir, $uri, $arguments);
        }
        $command = [$this->php, $launcher, '--root=' . $releaseDir . '/web', '--no-interaction'];
        if ($uri !== null) {
            $command[] = '--uri=' . $uri;
        }

        return array_merge($command, $arguments);
    }

    /**
     * @param list<string> $arguments
     *
     * @return list<string>
     */
    private function commandForDr(string $launcher, string $releaseDir, ?string $uri, array $arguments): array
    {
        $translated = [];
        foreach ($arguments as $argument) {
            if (in_array($argument, ['--yes', '-y'], true) || str_starts_with($argument, '--root=')) {
                // Many commands refuse "--yes" now. "--no-interaction" gives the same answer.
                continue;
            }
            $translated[] = str_starts_with($argument, '--uri=') ? '--url=' . substr($argument, 6) : $argument;
        }
        if (in_array($translated[0] ?? '', ['site:install', 'site-install', 'si'], true)) {
            // Gone from Drush, and "dr install" knows neither exported configuration nor the database of settings.php.
            return array_merge(
                [$this->php, dirname(__DIR__, 2) . '/drupal/install-site.php', '--root=' . $releaseDir . '/web'],
                $uri === null ? [] : ['--url=' . $uri],
                array_slice($translated, 1),
            );
        }
        $script = $translated[1] ?? '';
        if (in_array($translated[0] ?? '', ['php:script', 'scr'], true) && !str_starts_with($script, '/') && is_file($releaseDir . '/' . $script)) {
            // "dr" works from the web root, so a path relative to the project would lead nowhere.
            $translated[1] = $releaseDir . '/' . $script;
        }

        return array_merge([$this->php, $launcher, '--no-interaction'], $uri === null ? [] : ['--url=' . $uri], $translated);
    }

    /**
     * The PHP file that starts Drush.
     *
     * Composer puts a shell script at vendor/bin/drush, which the chosen PHP cannot run: it
     * would print the script and report success. So nothing but a PHP file is accepted.
     */
    private function launcher(string $releaseDir): string
    {
        $candidates = ['/vendor/bin/drush.php', '/vendor/drush/drush/drush.php', '/vendor/bin/drush'];
        if (is_dir($releaseDir . '/vendor/drush/drush')) {
            // Drupal core has "dr" with every Drush, so it comes last. Alone it lacks most commands.
            $candidates[] = '/vendor/bin/dr';
        }
        foreach ($candidates as $candidate) {
            $file = $releaseDir . $candidate;
            if (is_file($file) && str_contains((string) file_get_contents($file, false, null, 0, 200), '<?php')) {
                return $file;
            }
        }

        throw new \RuntimeException('This release has no Drush that can be run. Add it to the project: composer require drush/drush');
    }

    /**
     * Why Drush cannot work in a release, or null when it can.
     */
    public function problem(string $releaseDir): ?string
    {
        try {
            $launcher = $this->launcher($releaseDir);
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
        if (basename($launcher) === 'dr' && !is_file($releaseDir . '/vendor/autoload_runtime.php')) {
            return 'vendor/autoload_runtime.php is missing, and "dr" needs it. Allow the Composer plugin symfony/runtime in composer.json (config.allow-plugins).';
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function environment(?string $envFile): array
    {
        $environment = ['COLUMNS' => '160'];
        if ($envFile !== null) {
            $environment['ACTIVE_DRUPAL_ENV_FILE'] = $envFile;
        }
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
        // A small script and not a link: hosts may forbid links to files of another owner.
        $wrapper = $this->pathDir . '/php';
        $script = "#!/bin/sh\nexec " . escapeshellarg($php) . ' "$@"' . "\n";
        if (is_link($wrapper) || !is_file($wrapper) || file_get_contents($wrapper) !== $script) {
            if (!is_dir($this->pathDir)) {
                mkdir($this->pathDir, 0700, true);
            }
            // Replace it in one step: another deploy may be using it right now.
            $temporary = $wrapper . '.' . bin2hex(random_bytes(4));
            file_put_contents($temporary, $script);
            chmod($temporary, 0700);
            rename($temporary, $wrapper);
        }

        return $this->pathDir . PATH_SEPARATOR . (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin');
    }

    private function resolve(string $command): ?string
    {
        if (str_contains($command, '/')) {
            if (!is_executable($command)) {
                return null;
            }

            return str_starts_with($command, '/') ? $command : (realpath($command) ?: null);
        }
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            if ($directory !== '' && is_executable($directory . '/' . $command) && !is_dir($directory . '/' . $command)) {
                return $directory . '/' . $command;
            }
        }

        return null;
    }
}
