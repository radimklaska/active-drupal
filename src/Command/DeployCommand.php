<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Config\Environment;
use ActiveDrupal\Config\EnvironmentName;
use ActiveDrupal\Host\DatabasePool;
use ActiveDrupal\Service\DeployFailedException;
use ActiveDrupal\Service\EnvironmentManager;
use ActiveDrupal\Service\HostSetup;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'deploy', description: 'Put an uploaded release live in an environment')]
final class DeployCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('environment', InputArgument::REQUIRED, 'Environment name, e.g. prod, dev or pr-12')
            ->addArgument('release', InputArgument::REQUIRED, 'Release id, e.g. 20260131-235959-0a1b2c3')
            ->addOption('stdin', null, InputOption::VALUE_NONE, 'Read settings for a new environment as JSON from standard input')
            ->setHelp(<<<'HELP'
                Runs on the host, from inside the uploaded release. In order:

                  1. creates the environment when it does not exist yet
                  2. saves a database snapshot (or installs / seeds an empty database)
                  3. switches the "current" link to the new release
                  4. runs "drush deploy"
                  5. requests the site and checks the answer
                  6. on any failure, switches back and restores the snapshot

                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $context = $this->context($output);
        $env = (string) $input->getArgument('environment');
        $settings = $input->getOption('stdin') ? $this->readJsonFromStdin() : [];
        $config = $context->config();
        $setup = new HostSetup($context);
        $firstTime = !is_file($context->layout()->wrapper());
        if ($firstTime) {
            $setup->run($config);
        }
        // The scratch database, used to sanitize copies of production, is set up along the way.
        $environments = new EnvironmentManager($context);
        $scratch = $config->environment(EnvironmentName::SCRATCH);
        if (!$environments->exists($scratch->name) && (is_array($settings['scratch'] ?? null) || (new DatabasePool($context->layout()))->get($scratch->databaseName) !== null)) {
            if ($environments->ensure($config, $scratch, is_array($settings['scratch'] ?? null) ? $settings['scratch'] : [])) {
                $context->info('Created the scratch environment.');
            }
        }
        try {
            $this->deployer($context)->deploy($env, (string) $input->getArgument('release'), $settings);
        } catch (DeployFailedException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return self::FAILURE;
        }
        // The wrapper and the scheduled jobs follow the configuration that is live in production,
        // or the newest one while there is no production release yet.
        $production = $config->productionEnvironment();
        $followsThisDeploy = $production === null || $production === $env || $context->releases()->current($production) === null;
        if (!$firstTime && $followsThisDeploy && $config->environment($env)->type !== Environment::TYPE_PREVIEW) {
            $setup->run($config);
        }

        return self::SUCCESS;
    }
}
