<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Service\BackupManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'backup:offsite-credentials', description: 'Store the access keys of the off-site backup storage (JSON on standard input)')]
final class BackupOffsiteCredentialsCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setHelp(<<<'HELP'
            Reads a JSON object of environment variables for restic from standard input, for example for
            S3-compatible storage such as Backblaze B2:

              {"AWS_ACCESS_KEY_ID": "<key id>", "AWS_SECRET_ACCESS_KEY": "<application key>"}

            The values are stored on the host in a file only the account can read.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $context = $this->context($output);
        $credentials = $this->readJsonFromStdin();
        if ($credentials === []) {
            throw new \RuntimeException('No credentials received on standard input.');
        }
        (new BackupManager($context))->setOffsiteCredentials(array_map('strval', $credentials));
        $context->step(sprintf('Stored %d off-site credential values', count($credentials)));

        return self::SUCCESS;
    }
}
