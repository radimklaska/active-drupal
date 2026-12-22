<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Config\Environment;
use ActiveDrupal\Host\Lock;
use ActiveDrupal\Host\LockException;
use ActiveDrupal\Service\EnvironmentManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'cron', description: 'Run Drupal cron in one environment, or in all long-lived ones')]
final class CronCommand extends BaseCommand
{
    private const LOG_LIMIT = 2_000_000;
    private const LOG_KEEP = 400_000;

    protected function configure(): void
    {
        $this
            ->addArgument('environment', InputArgument::OPTIONAL, 'Environment name')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Every production and development environment that has a live release');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $context = $this->context($output);
        $layout = $context->layout();
        $names = [];
        if ($input->getOption('all')) {
            $this->trimLog($layout->sharedDir() . '/logs/cron.log');
            foreach ((new EnvironmentManager($context))->names() as $name) {
                $type = is_file($layout->envFile($name)) ? ($context->envData($name)['type'] ?? '') : '';
                if (in_array($type, [Environment::TYPE_PRODUCTION, Environment::TYPE_DEVELOPMENT], true)) {
                    $names[] = $name;
                }
            }
        } elseif (is_string($input->getArgument('environment'))) {
            $names[] = $input->getArgument('environment');
        } else {
            throw new \RuntimeException('Name an environment or pass --all.');
        }

        $failed = 0;
        foreach ($names as $name) {
            $release = $context->releases()->current($name);
            if ($release === null) {
                continue;
            }
            $config = $context->configFor($name);
            try {
                $lock = Lock::acquire($layout->lockFile($name), 0, 'cron');
            } catch (LockException) {
                $output->writeln(sprintf('[%s] %s: skipped, another operation is running', gmdate('Y-m-d H:i:s\Z'), $name));
                continue;
            }
            try {
                $result = $context->drush($config)->run($layout->releaseDir($name, $release), $layout->envFile($name), $config->environment($name)->url(), ['cron'], false, 900.0);
            } finally {
                $lock->release();
            }
            if ($result->successful()) {
                $output->writeln(sprintf('[%s] %s: cron ok', gmdate('Y-m-d H:i:s\Z'), $name));
            } else {
                $failed++;
                $output->writeln(sprintf('[%s] %s: cron FAILED (exit %d): %s', gmdate('Y-m-d H:i:s\Z'), $name, $result->exitCode, substr(trim($result->errorOutput . ' ' . $result->output), -600)));
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function trimLog(string $file): void
    {
        if (is_file($file) && filesize($file) > self::LOG_LIMIT) {
            $tail = (string) file_get_contents($file, false, null, filesize($file) - self::LOG_KEEP);
            file_put_contents($file, substr($tail, (int) strpos($tail, "\n") + 1));
        }
    }
}
