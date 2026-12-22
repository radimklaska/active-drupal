<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Config\EnvironmentName;
use ActiveDrupal\Service\Sanitizer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'sanitize', description: 'Write a sanitized copy of the production database for other environments')]
final class SanitizeCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->addOption('if-ready', null, InputOption::VALUE_NONE, 'Do nothing, without an error, while production or the scratch database is missing (for scheduled runs)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $context = $this->context($output);
        if ($input->getOption('if-ready')) {
            $output->writeln(sprintf('[%s] sanitize', gmdate('Y-m-d H:i:s\Z')));
            $production = $context->config()->productionEnvironment();
            if ($production === null || $context->releases()->current($production) === null || !is_file($context->layout()->envFile(EnvironmentName::SCRATCH))) {
                $output->writeln('Nothing to sanitize yet: production or the scratch database is not set up.');

                return self::SUCCESS;
            }
        }
        (new Sanitizer($context))->sanitize();

        return self::SUCCESS;
    }
}
