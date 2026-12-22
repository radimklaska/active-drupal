<?php

declare(strict_types=1);

namespace ActiveDrupal;

use ActiveDrupal\Adapter\Active24Adapter;
use ActiveDrupal\Adapter\GenericAdapter;
use ActiveDrupal\Adapter\HostAdapter;
use ActiveDrupal\Config\ProjectConfig;
use ActiveDrupal\Drupal\Database;
use ActiveDrupal\Drupal\Drush;
use ActiveDrupal\Host\EnvFile;
use ActiveDrupal\Host\Layout;
use ActiveDrupal\Host\DatabasePool;
use ActiveDrupal\Host\Maintenance;
use ActiveDrupal\Host\Releases;
use ActiveDrupal\Host\Shell;
use ActiveDrupal\Host\State;
use ActiveDrupal\Service\SmokeTest;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Gives commands access to the configuration, the host layout and helpers.
 */
class Context
{
    private ?ProjectConfig $config = null;
    private ?Layout $layout = null;
    private ?Shell $shell = null;

    public function __construct(
        public readonly string $projectDir,
        public readonly OutputInterface $output,
        public readonly string $home,
        private readonly ?string $projectRoot = null,
    ) {
    }

    /**
     * The configuration next to the running code.
     */
    public function config(): ProjectConfig
    {
        return $this->config ??= ProjectConfig::load($this->projectDir . '/' . ProjectConfig::FILE_NAME);
    }

    /**
     * The configuration of the release that is live in an environment, when there is one.
     *
     * Operations on an environment follow the settings of the code deployed there.
     */
    public function configFor(string $env): ProjectConfig
    {
        $file = $this->layout()->currentLink($env) . '/' . ProjectConfig::FILE_NAME;

        return is_file($file) ? ProjectConfig::load($file) : $this->config();
    }

    public function layout(): Layout
    {
        if ($this->layout === null) {
            $this->layout = $this->projectRoot !== null
                ? new Layout($this->projectRoot)
                : (Layout::fromReleasePath($this->projectDir) ?? Layout::forProject($this->config(), $this->home));
        }

        return $this->layout;
    }

    public function shell(): Shell
    {
        return $this->shell ??= new Shell($this->output);
    }

    public function releases(): Releases
    {
        return new Releases($this->layout());
    }

    public function database(string $env): Database
    {
        return new Database($this->shell(), $this->layout()->tmpDir($env));
    }

    public function drush(ProjectConfig $config): Drush
    {
        return new Drush($this->shell(), $config->hostPhp, $this->layout()->binDir() . '/path');
    }

    public function adapter(ProjectConfig $config): HostAdapter
    {
        return match ($config->adapter) {
            'active24' => new Active24Adapter($config, $this->home),
            default => new GenericAdapter(),
        };
    }

    public function smokeTest(): SmokeTest
    {
        return new SmokeTest();
    }

    public function maintenance(): Maintenance
    {
        return new Maintenance($this->layout());
    }

    public function databasePool(): DatabasePool
    {
        return new DatabasePool($this->layout());
    }

    public function state(string $env): State
    {
        return new State($this->layout()->stateFile($env));
    }

    /**
     * @return array<string, mixed>
     */
    public function envData(string $env): array
    {
        return EnvFile::read($this->layout()->envFile($env));
    }

    public function info(string $message): void
    {
        $this->output->writeln($message);
    }

    public function step(string $message): void
    {
        $this->output->writeln('<info>==></info> ' . $message);
    }

    public function warn(string $message): void
    {
        $this->output->writeln('<comment>Warning:</comment> ' . $message);
    }
}
