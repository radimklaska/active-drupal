<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Service\HostSetup;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'host:setup', description: 'Prepare the hosting account: directories, wrapper script, backup tool, scheduled jobs')]
final class HostSetupCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->addOption('no-tools', null, InputOption::VALUE_NONE, 'Do not download the backup tool');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $context = $this->context($output);
        (new HostSetup($context))->run($context->config(), !$input->getOption('no-tools'));
        $context->step('The host is set up in ' . $context->layout()->projectRoot);

        return self::SUCCESS;
    }
}
