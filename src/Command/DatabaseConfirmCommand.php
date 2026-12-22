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
        $wait = max(0, min(900, (int) $input->getOption('wait')));
        // The stored credentials may be replaced while this command waits for the database. What
        // is marked as usable must be exactly what was used to log in, so look again if they changed.
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $settings = $pool->pending()[$name] ?? null;
            if ($settings === null) {
                if ($pool->get($name) !== null) {
                    break;
                }
                throw new \RuntimeException(sprintf('No credentials are stored for database "%s".', $name));
            }
            $context->database(EnvironmentName::SCRATCH)->waitUntilReachable($settings, $wait);
            if ($pool->locked(static fn (): bool => $pool->confirm($name, $settings))) {
                break;
            }
            if ($attempt === 3) {
                throw new \RuntimeException(sprintf('The credentials stored for database "%s" keep changing. Try again.', $name));
            }
        }
        $context->step(sprintf('Database %s is registered', $name));

        return self::SUCCESS;
    }
}
