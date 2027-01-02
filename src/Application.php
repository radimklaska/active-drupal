<?php

declare(strict_types=1);

namespace ActiveDrupal;

use Composer\InstalledVersions;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The active-drupal command line application.
 */
final class Application extends ConsoleApplication
{
    public const VERSION = '0.1.0-dev';
    public const PACKAGE = 'radimklaska/active-drupal';

    /** @var (\Closure(OutputInterface): Context)|null */
    private ?\Closure $contextFactory = null;
    private ?string $stdin = null;

    public function __construct()
    {
        parent::__construct('active-drupal', self::VERSION);
        $this->addCommands([
            new Command\InitCommand(),
            new Command\SetupCommand(),
            new Command\RotateKeyCommand(),
            new Command\ReleasePlanCommand(),
            new Command\ReleaseVersionCommand(),
            new Command\UpdatePackagesCommand(),
            new Command\HostSetupCommand(),
            new Command\EnvEnsureCommand(),
            new Command\EnvPreflightCommand(),
            new Command\EnvDestroyCommand(),
            new Command\StatusCommand(),
            new Command\DeployCommand(),
            new Command\RollbackCommand(),
            new Command\BackupCommand(),
            new Command\BackupListCommand(),
            new Command\BackupOffsiteCredentialsCommand(),
            new Command\RestoreCommand(),
            new Command\SanitizeCommand(),
            new Command\SyncCommand(),
            new Command\CronCommand(),
            new Command\DrCommand(),
            new Command\LocalDrCommand(),
            new Command\SecretCommand(),
            new Command\MaintenanceCommand(),
            new Command\DatabaseRegisterCommand(),
            new Command\DatabaseConfirmCommand(),
            new Command\DatabaseListCommand(),
            new Command\DatabaseExportCommand(),
        ]);
    }

    public function context(OutputInterface $output): Context
    {
        if ($this->contextFactory !== null) {
            return ($this->contextFactory)($output);
        }
        $home = getenv('HOME');
        if (!is_string($home) || $home === '') {
            $home = function_exists('posix_getpwuid') ? (string) (posix_getpwuid(posix_geteuid())['dir'] ?? '/') : '/';
        }
        $projectRoot = getenv('ACTIVE_DRUPAL_PROJECT_ROOT');

        return new Context(self::projectDir(), $output, $home, is_string($projectRoot) && $projectRoot !== '' ? $projectRoot : null);
    }

    /**
     * Replaces how the context is built. Meant for tests.
     *
     * @param \Closure(OutputInterface): Context $factory
     */
    public function setContextFactory(\Closure $factory): void
    {
        $this->contextFactory = $factory;
    }

    public function readStdin(): string
    {
        return $this->stdin ?? (string) stream_get_contents(STDIN);
    }

    /**
     * Supplies the content of standard input. Meant for tests.
     */
    public function setStdin(string $content): void
    {
        $this->stdin = $content;
    }

    /**
     * The directory of the project the tool works for: where active-drupal.yml lives.
     */
    public static function projectDir(): string
    {
        $override = getenv('ACTIVE_DRUPAL_PROJECT_DIR');
        if (is_string($override) && $override !== '') {
            return rtrim($override, '/');
        }
        if (class_exists(InstalledVersions::class)) {
            $root = InstalledVersions::getRootPackage();
            $path = realpath((string) $root['install_path']);
            if ($root['name'] !== self::PACKAGE && $path !== false) {
                return $path;
            }
        }

        return (string) getcwd();
    }
}
