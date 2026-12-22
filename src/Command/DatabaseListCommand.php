<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'database:list', description: 'List the databases of the project and which environment uses each')]
final class DatabaseListCommand extends BaseCommand
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $pool = $this->context($output)->databasePool();
        $usage = $pool->usage();
        $table = new Table($output);
        $table->setHeaders(['Database', 'Kind', 'Host', 'Used by']);
        foreach ($pool->all() as $name => $settings) {
            $table->addRow([$name, $settings['kind'] ?? '', $settings['host'] ?? '', $usage[$name] ?? '(free)']);
        }
        foreach ($pool->pending() as $name => $settings) {
            $table->addRow([$name, $settings['kind'] ?? '', $settings['host'] ?? '', '(not confirmed: credentials stored, database not seen yet)']);
        }
        $table->render();

        return self::SUCCESS;
    }
}
