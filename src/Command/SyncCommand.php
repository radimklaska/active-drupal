<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Service\Sanitizer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'sync', description: 'Replace the data of a non-production environment with a sanitized copy of production')]
final class SyncCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('environment', InputArgument::REQUIRED, 'Environment to overwrite, e.g. dev')
            ->addOption('fresh', null, InputOption::VALUE_NONE, 'Make a new sanitized copy first instead of using the latest one')
            ->addOption('files', null, InputOption::VALUE_NONE, 'Also copy the public uploaded files from production')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Do not ask for confirmation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $env = (string) $input->getArgument('environment');
        if (!$this->confirmed($input, $output, sprintf('replace the database of "%s" with a sanitized copy of production', $env))) {
            return self::FAILURE;
        }
        (new Sanitizer($this->context($output)))->sync($env, (bool) $input->getOption('fresh'), (bool) $input->getOption('files'));

        return self::SUCCESS;
    }
}
