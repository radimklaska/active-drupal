<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Service\BackupManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'restore', description: 'Restore the database and uploaded files of an environment from a backup')]
final class RestoreCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('environment', InputArgument::REQUIRED, 'Environment name')
            ->addOption('backup', null, InputOption::VALUE_REQUIRED, 'Backup id from "backup:list", or "latest"', 'latest')
            ->addOption('no-files', null, InputOption::VALUE_NONE, 'Restore the database only')
            ->addOption('offsite', null, InputOption::VALUE_NONE, 'Read from the off-site repository')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Do not ask for confirmation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $env = (string) $input->getArgument('environment');
        if (!$this->confirmed($input, $output, sprintf('replace the database%s of "%s" with a backup', $input->getOption('no-files') ? '' : ' and uploaded files', $env))) {
            return self::FAILURE;
        }
        (new BackupManager($this->context($output)))->restore(
            $env,
            (string) $input->getOption('backup'),
            !$input->getOption('no-files'),
            (bool) $input->getOption('offsite')
        );

        return self::SUCCESS;
    }
}
