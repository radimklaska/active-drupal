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
        './web/sites/*/files', './web/sites/simpletest', './*.sql', './*.sql.gz', './release.tar.gz', './release-plan.json',
    ];

    /** Test code of Drupal core: large and never used on a running site. */
    private const SLIM_EXCLUDED = [
        './web/core/tests', './web/core/modules/*/tests', './web/core/profiles/*/tests', './web/core/themes/*/tests',
        './web/core/profiles/demo_umami', './web/core/profiles/testing*', './web/core/profiles/nightwatch_testing',
    ];

    protected function configure(): void
    {
        $this
            ->addArgument('environment', InputArgument::REQUIRED, 'Environment name, e.g. prod, dev or pr-12')
            ->addOption('commit', null, InputOption::VALUE_REQUIRED, 'Git commit hash the release is built from')
            ->addOption('ref', null, InputOption::VALUE_REQUIRED, 'Git branch or tag name, for the record', '')
            ->addOption('release', null, InputOption::VALUE_REQUIRED, 'Release id; made from the current time and the commit when omitted')
            ->addOption('write', null, InputOption::VALUE_NONE, 'Also write .release.json into the project')
            ->setHelp('Runs where the release is built. It needs no credentials and prints nothing secret.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $context = $this->context($output);
        $config = $context->config();
        $environment = $config->environment((string) $input->getArgument('environment'));
        if (!$environment->hasRoute()) {
            throw new \RuntimeException(sprintf('"%s" is an internal environment and cannot be deployed to.', $environment->name));
        }
        $commit = strtolower((string) $input->getOption('commit'));
        $release = is_string($input->getOption('release')) && $input->getOption('release') !== ''
            ? ReleaseId::assertValid((string) $input->getOption('release'))
            : ReleaseId::create($commit);
        $ref = substr((string) preg_replace('#[^A-Za-z0-9._/-]#', '', (string) $input->getOption('ref')), 0, 200);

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
            $excludes[] = './' . ltrim($pattern, './');
        }
        $needsScratch = (bool) $config->get('sanitize.enabled', true) && $config->productionEnvironment() !== null;
        $database = static fn (Environment $e): array => [
            'name' => $e->databaseName,
            'user' => $e->databaseName,
            'host' => $config->databaseHost,
            'port' => $config->databasePort,
            'type' => $config->databaseType,
        ];

        $plan = [
            'project' => $config->project,
            'environment' => $environment->name,
            'type' => $environment->type,
            'release' => $release,
            'commit' => $commit,
            'ref' => $ref,
            'url' => $environment->url(),
            'adapter' => $config->adapter,
            'php' => $config->hostPhp,
            'paths' => [
                'project_root' => $root,
                'env_dir' => $envDir,
                'release_dir' => $envDir . '/releases/' . $release,
                'wrapper' => $root . '/bin/active-drupal',
            ],
            'link_dest' => $linkDest,
            'excludes' => array_values(array_unique($excludes)),
            'database' => ['provision' => $config->databaseProvision] + $database($environment),
            'scratch_database' => $needsScratch ? $database($config->environment(EnvironmentName::SCRATCH)) : null,
            'protect' => !$environment->isProduction() && (bool) $config->get('protect.enabled', true),
        ];
        if ($input->getOption('write')) {
            file_put_contents(
                $context->projectDir . '/.release.json',
                json_encode(['release' => $release, 'commit' => $commit, 'ref' => $ref, 'built' => gmdate('Y-m-d\TH:i:s\Z')], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
            );
        }
        $output->writeln((string) json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
