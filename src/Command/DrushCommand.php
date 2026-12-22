<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'drush', description: 'Run a Drush command in an environment\'s live release, e.g. "drush dev -- status"')]
final class DrushCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('environment', InputArgument::REQUIRED, 'Environment name')
            ->addArgument('arguments', InputArgument::IS_ARRAY, 'The Drush command and its arguments (put them after "--")');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $context = $this->context($output);
        $env = (string) $input->getArgument('environment');
        $config = $context->configFor($env);
        $release = $context->releases()->current($env);
        if ($release === null) {
            throw new \RuntimeException(sprintf('Environment "%s" has no live release.', $env));
        }
        $arguments = array_values(array_map('strval', (array) $input->getArgument('arguments')));
        $result = $context->drush($config)->run(
            $context->layout()->releaseDir($env, $release),
            $context->layout()->envFile($env),
            $config->environment($env)->url(),
            $arguments === [] ? ['status'] : $arguments,
            false
        );
        $output->write($result->output, false, OutputInterface::OUTPUT_RAW);
        if ($result->errorOutput !== '') {
            $error = $output instanceof \Symfony\Component\Console\Output\ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $error->write($result->errorOutput, false, OutputInterface::OUTPUT_RAW);
        }

        return $result->exitCode;
    }
}
