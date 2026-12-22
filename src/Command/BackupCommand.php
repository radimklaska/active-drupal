<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Service\BackupManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'backup', description: 'Back up the database and uploaded files of an environment')]
final class BackupCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('environment', InputArgument::REQUIRED, 'Environment name')
            ->addOption('label', null, InputOption::VALUE_REQUIRED, 'Short label stored with the backup', 'manual')
            ->addOption('if-ready', null, InputOption::VALUE_NONE, 'Do nothing, without an error, while the environment has no live release (for scheduled runs)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $context = $this->context($output);
        $env = (string) $input->getArgument('environment');
        if ($input->getOption('if-ready')) {
            $output->writeln(sprintf('[%s] backup %s', gmdate('Y-m-d H:i:s\Z'), $env));
            if ($context->releases()->current($env) === null) {
                $output->writeln('Nothing to back up yet: the environment has no live release.');

                return self::SUCCESS;
            }
        }
        (new BackupManager($context))->backup($env, (string) $input->getOption('label'));

        return self::SUCCESS;
    }
}
