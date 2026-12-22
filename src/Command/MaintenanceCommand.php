<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'maintenance', description: 'Show, or change with --on / --off, whether an environment is closed to visitors')]
final class MaintenanceCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('environment', InputArgument::REQUIRED, 'Environment name')
            ->addOption('on', null, InputOption::VALUE_NONE, 'Answer every web request with "503 Service Unavailable"')
            ->addOption('off', null, InputOption::VALUE_NONE, 'Serve the site again')
            ->setHelp(<<<'HELP'
                Restore, rollback with database and sync close the environment while they replace its
                database, and reopen it when they are done. When one of them fails half-way the
                environment stays closed: check the database, then reopen it with --off.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $context = $this->context($output);
        $env = (string) $input->getArgument('environment');
        $context->config()->environment($env);
        if (!is_dir($context->layout()->envDir($env))) {
            throw new \RuntimeException(sprintf('Environment "%s" does not exist.', $env));
        }
        $maintenance = $context->maintenance();
        if ($input->getOption('on')) {
            if (!$maintenance->enable($env, 'closed by hand')) {
                $context->info('It was closed already.');
            }
        } elseif ($input->getOption('off')) {
            $maintenance->disable($env);
        }
        $reason = $maintenance->reason($env);
        $output->writeln($reason === null ? sprintf('"%s" is open.', $env) : sprintf('"%s" is closed for maintenance (%s).', $env, $reason));

        return self::SUCCESS;
    }
}
