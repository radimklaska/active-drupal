<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Application;
use ActiveDrupal\Context;
use ActiveDrupal\Service\Deployer;
use ActiveDrupal\Service\EnvironmentManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

abstract class BaseCommand extends Command
{
    protected function context(OutputInterface $output): Context
    {
        $application = $this->getApplication();
        if (!$application instanceof Application) {
            throw new \LogicException('Commands must run inside the active-drupal application.');
        }

        return $application->context($output);
    }

    protected function deployer(Context $context): Deployer
    {
        return new Deployer($context, new EnvironmentManager($context), $context->smokeTest());
    }

    /**
     * Reads a JSON object from standard input. Used for values that must not appear in arguments.
     *
     * @return array<string, mixed>
     */
    protected function readJsonFromStdin(): array
    {
        $application = $this->getApplication();
        $raw = $application instanceof Application ? $application->readStdin() : (string) stream_get_contents(STDIN);
        if (trim($raw) === '') {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \RuntimeException('Standard input must hold a JSON object.');
        }

        return $data;
    }

    /**
     * Destructive commands need --yes when nobody can answer a question.
     */
    protected function confirmed(InputInterface $input, OutputInterface $output, string $what): bool
    {
        if ($input->getOption('yes')) {
            return true;
        }
        $output->writeln(sprintf('<error>This would %s. Repeat the command with --yes to go ahead.</error>', $what));

        return false;
    }

    /**
     * Asks, unless --yes was given. For commands a person runs on their own computer.
     */
    protected function agreed(SymfonyStyle $io, InputInterface $input, string $question): bool
    {
        if ($input->getOption('yes')) {
            return true;
        }
        if (!$input->isInteractive()) {
            throw new \RuntimeException($question . ' Repeat the command with --yes to agree.');
        }

        return $io->confirm($question, false);
    }
}
