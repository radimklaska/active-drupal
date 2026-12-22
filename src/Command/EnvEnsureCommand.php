<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Service\EnvironmentManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'env:ensure', description: 'Create or refresh an environment (directories and settings file)')]
final class EnvEnsureCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('environment', InputArgument::REQUIRED, 'Environment name, e.g. prod, dev, pr-12 or scratch')
            ->addOption('stdin', null, InputOption::VALUE_NONE, 'Read {"database": {...}, "protect": {...}} as JSON from standard input')
            ->setHelp('Database credentials are read from standard input so that they never show up in process lists or logs.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $context = $this->context($output);
        $config = $context->config();
        $environment = $config->environment((string) $input->getArgument('environment'));
        $created = (new EnvironmentManager($context))->ensure($config, $environment, $input->getOption('stdin') ? $this->readJsonFromStdin() : []);
        $context->step(sprintf('Environment "%s" %s', $environment->name, $created ? 'created' : 'is up to date'));

        return self::SUCCESS;
    }
}
