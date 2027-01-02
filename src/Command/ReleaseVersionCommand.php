<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'release:version', description: 'Tell a release which version it got, so that the site can show it')]
final class ReleaseVersionCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('environment', InputArgument::REQUIRED, 'Environment name')
            ->addArgument('release', InputArgument::REQUIRED, 'Release id')
            ->addArgument('version', InputArgument::REQUIRED, 'Version, e.g. v1.4.2')
            ->setHelp('The deploy workflow runs it once the version tag exists. The site finds the version in $settings[\'active_drupal\'][\'version\'].');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->deployer($this->context($output))->setVersion(
            (string) $input->getArgument('environment'),
            (string) $input->getArgument('release'),
            (string) $input->getArgument('version')
        );

        return self::SUCCESS;
    }
}
