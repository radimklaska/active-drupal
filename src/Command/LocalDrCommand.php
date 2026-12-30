<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Drupal\Dr;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'dr:local', description: 'Run a "dr" command in this checkout of the project, e.g. "dr:local -- deploy"', aliases: ['drush:local'])]
final class LocalDrCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('arguments', InputArgument::IS_ARRAY, 'The command and its arguments (put them after "--")')
            ->setHelp('Knows one command more than "dr" itself: site:install, which installs the site from its exported configuration or a profile.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $context = $this->context($output);
        $arguments = array_values(array_map('strval', (array) $input->getArgument('arguments')));
        // DDEV sets the first one, "dr" reads the second one.
        $uri = getenv('DRUSH_OPTIONS_URI') ?: getenv('DRUPAL_URI') ?: null;
        $result = (new Dr($context->shell(), PHP_BINARY))->run($context->projectDir, null, $uri, $arguments === [] ? ['status'] : $arguments, false);
        $output->write($result->output, false, OutputInterface::OUTPUT_RAW);
        if ($result->errorOutput !== '') {
            $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $error->write($result->errorOutput, false, OutputInterface::OUTPUT_RAW);
        }

        return $result->exitCode;
    }
}
