<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Service\BackupManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'backup:list', description: 'List backups, newest first')]
final class BackupListCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('environment', InputArgument::OPTIONAL, 'Only backups of this environment')
            ->addOption('offsite', null, InputOption::VALUE_NONE, 'List the off-site repository instead of the one on the host')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $env = $input->getArgument('environment');
        $backups = (new BackupManager($this->context($output)))->listBackups(is_string($env) ? $env : null, (bool) $input->getOption('offsite'));
        if ($input->getOption('json')) {
            $output->writeln((string) json_encode(array_map(static fn (array $b): array => array_diff_key($b, ['snapshots' => 1]), $backups)), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }
        $table = new Table($output);
        $table->setHeaders(['Backup', 'Environment', 'Label', 'Taken (UTC)', 'Contains']);
        foreach ($backups as $backup) {
            $table->addRow([$backup['id'], $backup['env'], $backup['label'], substr(str_replace('T', ' ', $backup['time']), 0, 19), implode(' + ', $backup['kinds'])]);
        }
        $table->render();

        return self::SUCCESS;
    }
}
