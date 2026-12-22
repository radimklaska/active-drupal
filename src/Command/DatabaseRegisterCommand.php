<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Config\EnvironmentName;
use ActiveDrupal\Host\DatabaseBusyException;
use ActiveDrupal\Host\DatabasePool;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'database:register', description: 'Store the credentials of a database the project may use (JSON on standard input)')]
final class DatabaseRegisterCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->addOption('pending', null, InputOption::VALUE_NONE, 'Only write the credentials down; "database:confirm" makes them usable once the database exists');
        $this->addOption('owner', null, InputOption::VALUE_REQUIRED, 'With --pending: a name for this run. Credentials written down by another run are not replaced while that run may still be using them', '');
        $this->setHelp(<<<'HELP'
            Reads {"name": "...", "user": "...", "password": "..."} from standard input; "host" and "port"
            default to the project configuration. The name decides what the database is for:

              <prefix>_<environment>     that environment, e.g. <prefix>_prod
              <prefix>_preview_<number>  one of the databases shared by preview environments
              <prefix>_scratch           the scratch database used to sanitize copies of production

            The deploy workflow stores the credentials with --pending before it asks the provider for
            the database, and confirms them after. Use the command without the option for a database
            made in the hosting panel.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $context = $this->context($output);
        $config = $context->config();
        $settings = $this->readJsonFromStdin();
        $name = (string) ($settings['name'] ?? '');
        $prefix = $config->databasePrefix . '_';
        if (!str_starts_with($name, $prefix)) {
            throw new \RuntimeException(sprintf('Database names of this project start with "%s".', $prefix));
        }
        $rest = substr($name, strlen($prefix));
        if (in_array($name, DatabasePool::previewNames($config->databasePrefix, $config->previewsMax), true)) {
            $kind = DatabasePool::KIND_PREVIEW;
        } elseif ($rest === EnvironmentName::SCRATCH) {
            $kind = DatabasePool::KIND_SCRATCH;
        } elseif (in_array($rest, array_map(static fn (string $env): string => str_replace('-', '_', $env), $config->declaredEnvironments()), true)) {
            $kind = DatabasePool::KIND_ENVIRONMENT;
        } else {
            throw new \RuntimeException(sprintf('"%s" matches no environment, preview slot or the scratch database of this project.', $name));
        }
        $pending = (bool) $input->getOption('pending');
        $owner = (string) $input->getOption('owner');
        if (preg_match('/^[A-Za-z0-9._-]{0,80}$/D', $owner) !== 1) {
            throw new \RuntimeException('--owner may contain letters, digits, dots, dashes and underscores only.');
        }
        $pool = $context->databasePool();
        try {
            $this->store($pool, $settings, $config->databaseHost, $config->databasePort, $name, $kind, $pending, $owner);
        } catch (DatabaseBusyException $e) {
            $context->warn($e->getMessage());

            return DatabaseBusyException::EXIT_CODE;
        }
        $context->step(sprintf($pending ? 'Credentials for database %s are stored' : 'Database %s is registered', $name));

        return self::SUCCESS;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function store(DatabasePool $pool, array $settings, string $host, int $port, string $name, string $kind, bool $pending, string $owner): void
    {
        $pool->locked(static fn () => $pool->put([
            'host' => (string) ($settings['host'] ?? $host),
            'port' => (int) ($settings['port'] ?? $port),
            'name' => $name,
            'user' => (string) ($settings['user'] ?? $name),
            'password' => (string) ($settings['password'] ?? ''),
        ], $kind, $pending, $owner));
    }
}
