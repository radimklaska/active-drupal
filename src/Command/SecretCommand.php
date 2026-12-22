<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Application;
use ActiveDrupal\Host\EnvFile;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'secret', description: 'Set, remove or list the secret values of an environment')]
final class SecretCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('environment', InputArgument::REQUIRED, 'Environment name')
            ->addArgument('name', InputArgument::OPTIONAL, 'Name of the secret, e.g. SMTP_PASSWORD. Without a name the stored names are listed')
            ->addOption('unset', null, InputOption::VALUE_NONE, 'Remove the secret')
            ->setHelp(<<<'HELP'
                The value is read from standard input, so it never appears in arguments or logs:

                  printf '%s' "$VALUE" | active-drupal secret prod SMTP_PASSWORD

                In Drupal the value is available as getenv('SMTP_PASSWORD'). Values are never printed.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $context = $this->context($output);
        $env = (string) $input->getArgument('environment');
        $file = $context->layout()->envFile($env);
        $data = EnvFile::read($file);
        $secrets = is_array($data['secrets'] ?? null) ? $data['secrets'] : [];
        $name = $input->getArgument('name');
        if (!is_string($name)) {
            $output->writeln($secrets === [] ? 'No secrets are stored.' : implode("\n", array_keys($secrets)));

            return self::SUCCESS;
        }
        if (preg_match('/^[A-Z][A-Z0-9_]{0,63}$/D', $name) !== 1) {
            throw new \RuntimeException('Secret names use upper-case letters, digits and underscores, and start with a letter.');
        }
        if (str_starts_with($name, 'ACTIVE_DRUPAL_') || in_array($name, ['PATH', 'HOME', 'USER', 'SHELL', 'TMPDIR', 'LD_PRELOAD', 'LD_LIBRARY_PATH', 'PHPRC', 'PHP_INI_SCAN_DIR'], true)) {
            throw new \RuntimeException(sprintf('"%s" is reserved and cannot be used as a secret name.', $name));
        }
        if ($input->getOption('unset')) {
            unset($secrets[$name]);
        } else {
            $application = $this->getApplication();
            $value = $application instanceof Application ? $application->readStdin() : (string) stream_get_contents(STDIN);
            $value = rtrim($value, "\r\n");
            if ($value === '') {
                throw new \RuntimeException('No value received on standard input.');
            }
            $secrets[$name] = $value;
        }
        ksort($secrets);
        $data['secrets'] = $secrets;
        EnvFile::write($file, $data);
        $context->step(sprintf('Secret %s %s for "%s"', $name, $input->getOption('unset') ? 'removed' : 'stored', $env));

        return self::SUCCESS;
    }
}
