<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Application;
use ActiveDrupal\Config\ProjectConfig;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'init', description: 'Add the active-drupal files to a Drupal project: configuration, workflows, DDEV commands')]
final class InitCommand extends BaseCommand
{
    private const SETTINGS_SNIPPET = <<<'PHP'

        // Environment settings on hosts managed by active-drupal.
        $active_drupal_settings = $app_root . '/../vendor/radimklaska/active-drupal/drupal/settings.php';
        if (file_exists($active_drupal_settings)) {
          include $active_drupal_settings;
        }

        PHP;

    protected function configure(): void
    {
        $this
            ->addOption('project', null, InputOption::VALUE_REQUIRED, 'Short project name: lower-case letters, digits and dashes')
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Domain of the production site, e.g. example.com')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Overwrite files that already exist')
            ->setHelp('Run it in the root of a Composer-based Drupal project. Existing files are left alone unless --force is given.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $projectDir = Application::projectDir();
        $project = (string) ($input->getOption('project') ?? basename($projectDir));
        $project = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($project)), '-');
        $domain = strtolower((string) ($input->getOption('domain') ?? 'example.com'));
        // Reject values the configuration would refuse later.
        ProjectConfig::fromArray(['project' => $project, 'domain' => $domain]);

        $templates = dirname(__DIR__, 2) . '/templates/project';
        $written = [];
        $skipped = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($templates, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            $relative = substr($file->getPathname(), strlen($templates) + 1);
            $target = $projectDir . '/' . $relative;
            if (file_exists($target) && !$input->getOption('force')) {
                $skipped[] = $relative;
                continue;
            }
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0755, true);
            }
            $content = strtr((string) file_get_contents($file->getPathname()), ['__PROJECT__' => $project, '__DOMAIN__' => $domain]);
            file_put_contents($target, $content);
            chmod($target, $file->getPerms() & 0777);
            $written[] = $relative;
        }
        foreach ($written as $relative) {
            $output->writeln('  <info>created</info>  ' . $relative);
        }
        foreach ($skipped as $relative) {
            $output->writeln('  <comment>kept</comment>     ' . $relative);
        }

        $settings = $projectDir . '/web/sites/default/settings.php';
        if (is_file($settings) && !str_contains((string) file_get_contents($settings), 'active-drupal/drupal/settings.php')) {
            file_put_contents($settings, self::SETTINGS_SNIPPET, FILE_APPEND);
            $output->writeln('  <info>updated</info>  web/sites/default/settings.php (settings include added at the end)');
        } elseif (!is_file($settings)) {
            $output->writeln('  <comment>note</comment>     web/sites/default/settings.php does not exist yet: create it from default.settings.php and run "init" again.');
        }

        $output->writeln('');
        $output->writeln('Next steps:');
        $output->writeln('  1. Review <info>active-drupal.yml</info>.');
        $output->writeln('  2. Allow the scaffold change in composer.json: add "radimklaska/active-drupal" to');
        $output->writeln('     extra.drupal-scaffold.allowed-packages, then run "composer install".');
        $output->writeln('  3. Commit settings.php and the exported configuration, add the repository secrets and push.');
        $output->writeln('See https://github.com/radimklaska/active-drupal/wiki/Getting-started');

        return self::SUCCESS;
    }
}
