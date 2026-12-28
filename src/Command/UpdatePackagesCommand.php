<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Service\PackageUpdater;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'update:packages', description: 'Write newer versions of the Composer packages to composer.lock, and print (as JSON) what was found')]
final class UpdatePackagesCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('kind', InputArgument::REQUIRED, 'compatible: all updates except new major versions; security: only what fixes known vulnerabilities; major: only new major versions')
            ->setHelp('Used by the Updates workflow. It installs nothing: run "composer install" afterwards. Messages go to standard error.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $messages = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : null;
        $updater = new PackageUpdater(
            $this->context($output)->projectDir,
            static function (string $message) use ($messages): void {
                $messages?->writeln($message, OutputInterface::OUTPUT_RAW);
            },
        );
        $result = $updater->update((string) $input->getArgument('kind'));
        $output->writeln(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
