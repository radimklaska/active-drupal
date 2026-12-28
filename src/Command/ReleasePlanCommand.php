<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Config\Environment;
use ActiveDrupal\Config\EnvironmentName;
use ActiveDrupal\Host\ReleaseId;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'release:plan', description: 'Describe (as JSON) where and how a release of this project is deployed')]
final class ReleasePlanCommand extends BaseCommand
{
    /** Left out of every release. Patterns are relative to the project root. */
    private const ALWAYS_EXCLUDED = [
        './.git', './.github', './.ddev', './.idea', './.vscode', './node_modules', './private', './.env',
        './web/sites/*/files', './web/sites/simpletest', './tests/playwright', './*.sql', './*.sql.gz', './release.tar.gz', './release-plan.json',
    ];

    /** Test code of Drupal core: large and never used on a running site. */
    private const SLIM_EXCLUDED = [
        './web/core/tests', './web/core/modules/*/tests', './web/core/profiles/*/tests', './web/core/themes/*/tests',
        './web/core/profiles/demo_umami', './web/core/profiles/testing*', './web/core/profiles/nightwatch_testing',
    ];

    protected function configure(): void
    {
        $this
            ->addArgument('environment', InputArgument::OPTIONAL, 'Environment name, e.g. prod, dev or pr-12. Default: production, or the first declared environment')
            ->addOption('commit', null, InputOption::VALUE_REQUIRED, 'Git commit hash the release is built from; without it only the environment is described')
            ->addOption('ref', null, InputOption::VALUE_REQUIRED, 'Git branch or tag name, for the record', '')
            ->addOption('release', null, InputOption::VALUE_REQUIRED, 'Release id; made from the current time and the commit when omitted')
            ->addOption('write', null, InputOption::VALUE_NONE, 'Also write .release.json into the project')
            ->setHelp('Runs where the release is built. It needs no credentials and prints nothing secret.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $context = $this->context($output);
        $config = $context->config();
        $name = $input->getArgument('environment');
        if (!is_string($name) || $name === '') {
            $name = $config->productionEnvironment() ?? ($config->declaredEnvironments()[0] ?? '');
        }
        $environment = $config->environment($name);
        if (!$environment->hasRoute()) {
            throw new \RuntimeException(sprintf('"%s" is an internal environment and cannot be deployed to.', $environment->name));
        }
        // Without a commit the plan describes the environment only (used to destroy or operate one).
        $commit = strtolower((string) ($input->getOption('commit') ?? ''));
        $release = null;
        if (is_string($input->getOption('release')) && $input->getOption('release') !== '') {
            $release = ReleaseId::assertValid((string) $input->getOption('release'));
        } elseif ($commit !== '') {
            $release = ReleaseId::create($commit);
        }
        // A workflow can deploy a branch it was not started from, as the updates do.
        $ref = $config->branches()[$environment->name] ?? (string) $input->getOption('ref');
        $ref = substr((string) preg_replace('#[^A-Za-z0-9._/-]#', '', $ref), 0, 200);

        $root = $config->hostRoot . '/' . $config->project;
        $envDir = $root . '/envs/' . $environment->name;
        $linkDest = ['../../current'];
        foreach ($config->declaredEnvironments() as $other) {
            if ($other !== $environment->name) {
                $linkDest[] = '../../../' . $other . '/current';
            }
        }
        $excludes = array_merge(self::ALWAYS_EXCLUDED, (bool) $config->get('build.slim', true) ? self::SLIM_EXCLUDED : []);
        foreach ($config->stringList('build.exclude') as $pattern) {
            // Only a leading "./" or "/" is dropped: ".env.local" must stay ".env.local".
            $pattern = (string) preg_replace('#^(?:\./|/)+#', '', trim($pattern));
            if ($pattern === '' || str_contains($pattern, "\n") || str_contains($pattern, '..')) {
                throw new \RuntimeException('"build.exclude" entries are paths or patterns inside the project, without "..".');
            }
            $excludes[] = './' . $pattern;
        }
        $production = $config->productionEnvironment();
        $plan = [
            'project' => $config->project,
            'environment' => $environment->name,
            'type' => $environment->type,
            'release' => $release,
            'commit' => $commit,
            'ref' => $ref,
            // The Git branch this environment follows, and those of all environments.
            'branch' => $config->branches()[$environment->name] ?? null,
            'branches' => (object) $config->branches(),
            'url' => $environment->url(),
            'adapter' => $config->adapter,
            'php' => $config->hostPhp,
            'paths' => [
                'project_root' => $root,
                'env_dir' => $envDir,
                'release_dir' => $release === null ? null : $envDir . '/releases/' . $release,
                'wrapper' => $root . '/bin/active-drupal',
            ],
            'link_dest' => $linkDest,
            'excludes' => array_values(array_unique($excludes)),
            // Which databases have to be created is decided on the host ("env:preflight").
            'database' => [
                'provision' => $config->databaseProvision,
                'prefix' => $config->databasePrefix,
                'host' => $config->databaseHost,
                'port' => $config->databasePort,
                'type' => $config->databaseType,
            ],
            'protect' => !$environment->isProduction() && (bool) $config->get('protect.enabled', true),
            'domain' => $config->domain,
            'production' => $production,
            'production_url' => $production === null ? null : $config->environment($production)->url(),
            'development' => $config->developmentEnvironment(),
            'refresh' => $config->refreshBeforeDeploy($environment->name),
            'visual' => $config->visual(),
            'previews' => ['enabled' => $config->previewsEnabled, 'max' => $config->previewsMax, 'ttl_days' => $config->previewsTtlDays],
            'backup' => ['enabled' => (bool) $config->get('backup.enabled', true), 'max_age_hours' => $config->int('backup.max_age_hours', 36, 1, 10000)],
            'releases' => $config->releases(),
            'updates' => $config->updates(),
            'update_flow' => $config->updateFlow(),
            'install' => ['arguments' => $config->installArguments(), 'post' => $config->installPostSteps()],
        ];
        if ($input->getOption('write')) {
            if ($release === null) {
                throw new \RuntimeException('--write needs --commit or --release.');
            }
            file_put_contents(
                $context->projectDir . '/.release.json',
                json_encode(['release' => $release, 'commit' => $commit, 'ref' => $ref, 'built' => gmdate('Y-m-d\TH:i:s\Z')], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
            );
        }
        $output->writeln((string) json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
