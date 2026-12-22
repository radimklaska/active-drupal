<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Service\EnvironmentManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'env:preflight', description: 'Tell (as JSON) whether an environment exists and may be created')]
final class EnvPreflightCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->addArgument('environment', InputArgument::REQUIRED, 'Environment name');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $context = $this->context($output);
        $config = $context->config();
        $manager = new EnvironmentManager($context);
        $result = $manager->preflight($config, $config->environment((string) $input->getArgument('environment')));
        $result['scratch_exists'] = $manager->exists('scratch');
        $output->writeln((string) json_encode($result), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
