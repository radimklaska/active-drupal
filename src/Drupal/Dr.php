<?php

declare(strict_types=1);

namespace ActiveDrupal\Drupal;

use ActiveDrupal\Host\Shell;
use ActiveDrupal\Host\ShellResult;

/**
 * Runs "dr", the command line tool of Drupal core, from a given release against a given environment.
 *
 * Core alone has few commands so far. The others that a deploy needs come from Drush 15,
 * which has no program of its own and adds its commands to "dr".
 */
class Dr
{
    private const LAUNCHER = '/vendor/bin/dr';

    /**
     * @param string $php command or path of the PHP to run "dr" with
     * @param string|null $pathDir directory this class may keep a "php" command in, see pathWithPhp()
     * @param string|null $installer script that installs a site; tests replace it
     */
    public function __construct(private readonly Shell $shell, private readonly string $php, private readonly ?string $pathDir = null, private readonly ?string $installer = null)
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
     * Like run(), but the command reads the input and writes to the terminal of this process, and may ask questions.
     *
     * @param list<string> $arguments
     *
     * @return int exit code
     */
    public function attach(string $releaseDir, ?string $envFile, ?string $uri, array $arguments): int
    {
        return $this->shell->attach($this->command($releaseDir, $uri, $arguments, true), $releaseDir, $this->environment($envFile));
    }

    /**
     * @param list<string> $arguments
     *
     * @return list<string>
     */
    private function command(string $releaseDir, ?string $uri, array $arguments, bool $interactive = false): array
    {
        // Core brings this one, so a rollback can use it whatever Drush the older release has.
        $problem = ($arguments[0] ?? '') === 'cache:rebuild' ? $this->launcherProblem($releaseDir) : $this->problem($releaseDir);
        if ($problem !== null) {
            throw new \RuntimeException($problem);
        }
        $url = $uri === null ? [] : ['--url=' . $uri];
        if (($arguments[0] ?? '') === 'site:install') {
            // "dr install" of core knows neither exported configuration nor the database of settings.php.
            return array_merge(
                [$this->php, $this->installer ?? dirname(__DIR__, 2) . '/drupal/install-site.php', '--root=' . $releaseDir . '/web'],
                $url,
                array_slice($arguments, 1),
            );
        }
        $script = $arguments[1] ?? '';
        if (($arguments[0] ?? '') === 'php:script' && !str_starts_with($script, '/') && is_file($releaseDir . '/' . $script)) {
            // "dr" works from the web root, so a path relative to the project would lead nowhere.
            $arguments[1] = $releaseDir . '/' . $script;
        }

        return array_merge([$this->php, $releaseDir . self::LAUNCHER], $interactive ? [] : ['--no-interaction'], $url, $arguments);
    }

    /**
     * Why "dr" cannot do the work in a release, or null when it can.
     */
    public function problem(string $releaseDir): ?string
    {
        if (is_file($releaseDir . '/vendor/drush/drush/drush.php')) {
            return 'This release has an old Drush. active-drupal needs Drush 15, which adds its commands to "dr": composer require -W drush/drush:^15.0';
        }
        if (!is_dir($releaseDir . '/vendor/drush/drush')) {
            return 'This release has no Drush, and "dr" of Drupal core alone lacks the commands of a deploy. Add it to the project: composer require drush/drush:^15.0';
        }

        return $this->launcherProblem($releaseDir);
    }

    private function launcherProblem(string $releaseDir): ?string
    {
        $launcher = $releaseDir . self::LAUNCHER;
        // Nothing but a PHP file is accepted: PHP would print a shell script and report success.
        if (!is_file($launcher) || !str_contains((string) file_get_contents($launcher, false, null, 0, 200), '<?php')) {
            return 'This release has no vendor/bin/dr. It comes with Drupal 11.5 and later.';
        }
        if (!is_file($releaseDir . '/vendor/autoload_runtime.php')) {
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
     * A PATH on which "php" is the PHP this class runs "dr" with.
     *
     * Commands may start further PHP processes, with whatever "php" the PATH offers. On a
     * host with several PHP versions that can be another one than the web server runs.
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
