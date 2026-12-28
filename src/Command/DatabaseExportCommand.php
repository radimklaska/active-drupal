<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Host\Lock;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'database:export', description: 'Write the database of a non-production environment to standard output (SQL, gzip)')]
final class DatabaseExportCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('environment', InputArgument::REQUIRED, 'Environment name, e.g. dev')
            ->setHelp('Sessions, caches and logs are left out. Production is refused: use its sanitized copy.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $context = $this->context($output);
        $env = (string) $input->getArgument('environment');
        if ($context->configFor($env)->environment($env)->isProduction()) {
            throw new \RuntimeException('Refusing to export the production database: it is not sanitized.');
        }
        if ($context->releases()->current($env) === null) {
            throw new \RuntimeException(sprintf('"%s" has no live release yet.', $env));
        }
        $layout = $context->layout();
        // Waits for a deploy or a sync that is running, so that the copy is not taken half-way.
        $lock = Lock::acquire($layout->lockFile($env), 900, 'export');
        $file = $layout->tmpDir($env) . '/export-' . bin2hex(random_bytes(6)) . '.sql.gz';
        try {
            if (($reason = $context->maintenance()->reason($env)) !== null) {
                throw new \RuntimeException(sprintf('"%s" is closed for maintenance (%s).', $env, $reason));
            }
            $context->database($env)->dump($context->envData($env)['database'], $file);
            $handle = fopen($file, 'rb');
            if ($handle === false) {
                throw new \RuntimeException('The export cannot be read.');
            }
            while (!feof($handle)) {
                $output->write((string) fread($handle, 1 << 20), false, OutputInterface::OUTPUT_RAW);
            }
            fclose($handle);
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
            $lock->release();
        }

        return self::SUCCESS;
    }
}
