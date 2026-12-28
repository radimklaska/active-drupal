<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Application;
use ActiveDrupal\Config\ProjectConfig;
use ActiveDrupal\Host\Shell;
use ActiveDrupal\Service\BranchProtection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ExceptionInterface;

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
            ->addOption('no-github', null, InputOption::VALUE_NONE, 'Do not change the settings of the GitHub repository')
            ->setHelp('Run it in the root of a Composer-based Drupal project. Existing files are left alone unless --force is given. With the gh tool signed in as an administrator of the repository, it also lets GitHub Actions open pull requests, which the automatic updates need, protects the branches of the environments and makes the development branch the default one.');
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
            if ($relative === 'gitignore') {
                // Handled below: lines are added to a file the project may already have.
                continue;
            }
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

        $this->ignoreFiles($projectDir, (string) file_get_contents($templates . '/gitignore'), $output);

        $settings = $projectDir . '/web/sites/default/settings.php';
        if (is_file($settings) && !str_contains((string) file_get_contents($settings), 'active-drupal/drupal/settings.php')) {
            file_put_contents($settings, self::SETTINGS_SNIPPET, FILE_APPEND);
            $output->writeln('  <info>updated</info>  web/sites/default/settings.php (settings include added at the end)');
        } elseif (!is_file($settings)) {
            $output->writeln('  <comment>note</comment>     web/sites/default/settings.php does not exist yet: create it from default.settings.php and run "init" again.');
        }
        if (is_file($settings) && preg_match('/^\s*\$settings\[\'config_sync_directory\'\]\s*=/m', (string) file_get_contents($settings)) !== 1) {
            $output->writeln('  <comment>note</comment>     settings.php names no configuration directory. Add this line above the includes, so that');
            $output->writeln("           every machine uses the same one:  \$settings['config_sync_directory'] = '../config/sync';");
        }

        $config = ProjectConfig::load($projectDir . '/' . ProjectConfig::FILE_NAME);
        if (!$input->getOption('no-github')) {
            if ($config->updates()['enabled']) {
                $this->allowPullRequests($projectDir, $output);
            }
            $this->protectBranches($config, $projectDir, $output);
        }

        $output->writeln('');
        $output->writeln('Next steps:');
        $output->writeln('  1. Review <info>active-drupal.yml</info>.');
        $output->writeln('  2. Allow the scaffold change in composer.json: add "radimklaska/active-drupal" to');
        $output->writeln('     extra.drupal-scaffold.allowed-packages, then run "composer install".');
        $output->writeln('  3. Commit settings.php and the exported configuration and add the repository secrets.');
        $output->writeln('     Pushing <info>dev</info> deploys development, pushing <info>main</info> deploys production. Start with dev,');
        $output->writeln('     then run "init" again: it protects both branches on GitHub and makes dev the default one.');
        $output->writeln('  4. Add Playwright tests of your own to <info>tests/playwright/specs</info>. Automatic updates stay');
        $output->writeln('     inactive until there are some; starter.spec.ts does not count.');
        $output->writeln('See https://github.com/radimklaska/active-drupal/wiki/Getting-started');

        return self::SUCCESS;
    }

    /**
     * Turns on the repository setting that lets the update workflow open pull requests.
     *
     * It uses the GitHub sign-in of the person who runs the command. When that is not
     * possible, for example because the repository does not exist yet, it says what to do.
     */
    private function allowPullRequests(string $projectDir, OutputInterface $output): void
    {
        $shell = new Shell();
        // The gh tool fills in {owner} and {repo} from the Git remote of the directory.
        $gh = static fn (string ...$arguments): ?string => self::output($shell, ['gh', 'api', 'repos/{owner}/{repo}/actions/permissions/workflow', ...$arguments], $projectDir);
        $isOn = static function (?string $answer): bool {
            $settings = json_decode((string) $answer, true);

            return is_array($settings) && ($settings['can_approve_pull_request_reviews'] ?? false) === true;
        };

        $before = json_decode((string) $gh(), true);
        if (is_array($before) && isset($before['can_approve_pull_request_reviews'])) {
            if ($before['can_approve_pull_request_reviews'] === true) {
                $output->writeln('  <comment>kept</comment>     GitHub setting: GitHub Actions may create pull requests');

                return;
            }
            $arguments = ['--method', 'PUT', '--field', 'can_approve_pull_request_reviews=true'];
            if (is_string($before['default_workflow_permissions'] ?? null)) {
                // Sent along so that it stays what it is.
                array_push($arguments, '--raw-field', 'default_workflow_permissions=' . $before['default_workflow_permissions']);
            }
            if ($gh(...$arguments) !== null && $isOn($gh())) {
                $output->writeln('  <info>updated</info>  GitHub setting: GitHub Actions may now create pull requests (for the automatic updates)');

                return;
            }
        }
        $output->writeln('  <comment>note</comment>     The automatic updates need a GitHub setting that could not be turned on from here. In the');
        $output->writeln('           repository, under Settings > Actions > General > Workflow permissions, turn on "Allow GitHub');
        $output->writeln('           Actions to create and approve pull requests". Or sign in with "gh auth login" as an');
        $output->writeln('           administrator of the repository and run "init" again.');
    }

    /**
     * Protects the branches that are environments, and sends new pull requests to development.
     */
    private function protectBranches(ProjectConfig $config, string $projectDir, OutputInterface $output): void
    {
        $protection = new BranchProtection(new Shell(), $projectDir);
        $results = $protection->protect($config);
        $production = $config->branches()[$config->productionEnvironment() ?? ''] ?? null;
        foreach ($results as $branch => $result) {
            $output->writeln(match ($result) {
                'kept' => sprintf('  <comment>kept</comment>     GitHub setting: the branch "%s" is protected', $branch),
                'updated' => sprintf('  <info>updated</info>  GitHub setting: the branch "%s" is now protected', $branch),
                'absent' => sprintf('  <comment>note</comment>     The branch "%s" was not found on GitHub. Push it, then run "init" again to protect it.', $branch),
                'failed' => sprintf('  <comment>note</comment>     The branch "%s" could not be protected from here. Under Settings > Rules > Rulesets, add a', $branch)
                    . "\n           branch ruleset for it that restricts deletions and blocks force pushes"
                    . ($branch === $production ? ", and that requires a\n           pull request with \"Merge\" as the only merge method." : '.'),
            });
        }
        $development = $config->updateFlow()['development'];
        if ($production === null || $development === null || !in_array($results[$development] ?? '', ['kept', 'updated'], true)) {
            return;
        }
        $output->writeln(match ($protection->makeDefault($development, $production)) {
            'kept' => '  <comment>kept</comment>     GitHub setting: the default branch',
            'updated' => sprintf('  <info>updated</info>  GitHub setting: "%s" is now the default branch, so that pull requests go there', $development),
            'failed' => sprintf('  <comment>note</comment>     Make "%s" the default branch under Settings > General, so that pull requests go there.', $development),
        });
    }

    /**
     * @param list<string> $command
     */
    private static function output(Shell $shell, array $command, string $directory): ?string
    {
        try {
            $result = $shell->run($command, $directory, ['GH_PROMPT_DISABLED' => '1'], null, 30.0);
        } catch (ExceptionInterface) {
            return null;
        }

        return $result->successful() ? $result->output : null;
    }

    /**
     * Adds the lines of the template to the project's .gitignore that it does not have yet.
     */
    private function ignoreFiles(string $projectDir, string $template, OutputInterface $output): void
    {
        $file = $projectDir . '/.gitignore';
        if (!is_file($file)) {
            file_put_contents($file, $template);
            $output->writeln('  <info>created</info>  .gitignore');

            return;
        }
        $existing = (string) file_get_contents($file);
        $present = array_map('trim', preg_split('/\R/', $existing) ?: []);
        $missing = [];
        foreach (preg_split('/\R/', $template) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && $line[0] !== '#' && !in_array($line, $present, true) && !in_array(ltrim($line, '/'), $present, true)) {
                $missing[] = $line;
            }
        }
        if ($missing === []) {
            $output->writeln('  <comment>kept</comment>     .gitignore');

            return;
        }
        file_put_contents($file, rtrim($existing, "\n") . "\n\n# Added by active-drupal.\n" . implode("\n", $missing) . "\n");
        $output->writeln(sprintf('  <info>updated</info>  .gitignore (%d lines added)', count($missing)));
    }
}
