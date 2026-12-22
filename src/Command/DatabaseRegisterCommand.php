<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Config\EnvironmentName;
use ActiveDrupal\Host\DatabasePool;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'database:register', description: 'Store the credentials of a database the project may use (JSON on standard input)')]
final class DatabaseRegisterCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setHelp(<<<'HELP'
            Reads {"name": "...", "user": "...", "password": "..."} from standard input; "host" and "port"
            default to the project configuration. The name decides what the database is for:

              <prefix>_<environment>     that environment, e.g. <prefix>_prod
              <prefix>_preview_<number>  one of the databases shared by preview environments
              <prefix>_scratch           the scratch database used to sanitize copies of production

            The deploy workflow calls this right after it has created a database. Use it by hand for
            a database made in the hosting panel.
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
        $pool = $context->databasePool();
        $pool->locked(static fn () => $pool->put([
            'host' => (string) ($settings['host'] ?? $config->databaseHost),
            'port' => (int) ($settings['port'] ?? $config->databasePort),
            'name' => $name,
            'user' => (string) ($settings['user'] ?? $name),
            'password' => (string) ($settings['password'] ?? ''),
        ], $kind));
        $context->step(sprintf('Database %s is registered', $name));

        return self::SUCCESS;
    }
}
