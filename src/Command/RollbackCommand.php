<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'rollback', description: 'Switch an environment back to an earlier release')]
final class RollbackCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('environment', InputArgument::REQUIRED, 'Environment name')
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'Release id to go back to (default: the last successful one before the live release)')
            ->addOption('with-db', null, InputOption::VALUE_NONE, 'Also restore the database snapshot taken before the live release was deployed');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $to = $input->getOption('to');
        $this->deployer($this->context($output))->rollback(
            (string) $input->getArgument('environment'),
            is_string($to) && $to !== '' ? $to : null,
            (bool) $input->getOption('with-db')
        );

        return self::SUCCESS;
    }
}
