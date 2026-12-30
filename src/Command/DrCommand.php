<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Drupal\ProductionGuard;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'dr', description: 'Run a "dr" command in an environment\'s live release, e.g. "dr dev -- status"', aliases: ['drush'])]
final class DrCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('environment', InputArgument::REQUIRED, 'Environment name')
            ->addArgument('arguments', InputArgument::IS_ARRAY, 'The command and its arguments (put them after "--")')
            ->addOption('attach', null, InputOption::VALUE_NONE, 'Connect the command to this terminal and its input, so that it can ask questions and read a file')
            ->setHelp('Commands that empty the database are refused on production.');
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
        $arguments = $arguments === [] ? ['status'] : $arguments;
        if ($config->environment($env)->isProduction() && ($refusal = ProductionGuard::refusal($arguments)) !== null) {
            throw new \RuntimeException($refusal);
        }
        $dr = $context->dr($config);
        if ($input->getOption('attach')) {
            return $dr->attach($context->layout()->releaseDir($env, $release), $context->layout()->envFile($env), $config->environment($env)->url(), $arguments);
        }
        $result = $dr->run(
            $context->layout()->releaseDir($env, $release),
            $context->layout()->envFile($env),
            $config->environment($env)->url(),
            $arguments,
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
