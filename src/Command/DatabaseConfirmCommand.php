<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Config\EnvironmentName;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'database:confirm', description: 'Make stored credentials usable once their database exists')]
final class DatabaseConfirmCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('name', InputArgument::REQUIRED, 'Database name')
            ->addOption('wait', null, InputOption::VALUE_REQUIRED, 'Seconds to wait for the database to accept the credentials', '180')
            ->setHelp('Logs in to the database with the credentials stored by "database:register --pending". Only when that works are they marked as usable: a new database takes a moment to appear, and credentials that do not open it must never be given to an environment.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $context = $this->context($output);
        $name = (string) $input->getArgument('name');
        $pool = $context->databasePool();
        if ($pool->get($name) !== null) {
            $context->info(sprintf('Database %s is registered already.', $name));

            return self::SUCCESS;
        }
        $settings = $pool->pending()[$name] ?? null;
        if ($settings === null) {
            throw new \RuntimeException(sprintf('No credentials are stored for database "%s".', $name));
        }
        $context->database(EnvironmentName::SCRATCH)->waitUntilReachable($settings, max(0, min(900, (int) $input->getOption('wait'))));
        $pool->locked(static fn () => $pool->confirm($name));
        $context->step(sprintf('Database %s is registered', $name));

        return self::SUCCESS;
    }
}
