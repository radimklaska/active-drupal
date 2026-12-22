<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Host\Lock;
use ActiveDrupal\Service\EnvironmentManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'env:destroy', description: 'Remove an environment: route, releases, files, backups and settings')]
final class EnvDestroyCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('environment', InputArgument::REQUIRED, 'Environment name')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Do not ask for confirmation')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Allow destroying the production environment');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $context = $this->context($output);
        $name = (string) $input->getArgument('environment');
        $config = $context->configFor($name);
        $environment = $config->environment($name);
        if (!is_dir($context->layout()->envDir($name))) {
            $context->info(sprintf('Environment "%s" does not exist; nothing to do.', $name));

            return self::SUCCESS;
        }
        if (!$this->confirmed($input, $output, sprintf('delete environment "%s" with its files and backups', $name))) {
            return self::FAILURE;
        }
        // Wait for a running deploy to finish; the lock file disappears together with the environment.
        $lock = Lock::acquire($context->layout()->lockFile($name), 900, 'destroy');
        try {
            (new EnvironmentManager($context))->destroy($config, $environment, (bool) $input->getOption('force'));
        } finally {
            $lock->release();
        }
        $context->step(sprintf('Environment "%s" is removed', $name));

        return self::SUCCESS;
    }
}
