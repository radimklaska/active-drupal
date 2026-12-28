<?php

declare(strict_types=1);

namespace ActiveDrupal\Service;

use ActiveDrupal\Config\EnvironmentName;
use ActiveDrupal\Context;
use ActiveDrupal\Host\Lock;
use ActiveDrupal\Host\State;

/**
 * Produces a copy of the production database that is safe to hand to other
 * environments and to developers, and loads it where it is wanted.
 *
 * The copy is sanitized inside a separate scratch database, so unsanitized
 * production data never reaches another environment.
 */
final class Sanitizer
{
    private const CLOSED_BY_SYNC = 'sync in progress';

    public function __construct(private readonly Context $context)
    {
    }

    /**
     * @return array<string, mixed> description of the sanitized dump
     */
    public function sanitize(): array
    {
        $context = $this->context;
        $layout = $context->layout();
        $config = $context->config();
        $production = $config->productionEnvironment();
        if ($production === null) {
            throw new \RuntimeException('The project declares no production environment to copy from.');
        }
        $config = $context->configFor($production);
        $release = $context->releases()->current($production);
        if ($release === null) {
            throw new \RuntimeException(sprintf('"%s" has no live release yet.', $production));
        }
        $scratch = EnvironmentName::SCRATCH;
        if (!is_file($layout->envFile($scratch))) {
            throw new \RuntimeException('The scratch environment has no database yet. It is created with the first deploy when the project uses sanitized data; see "active-drupal env:ensure scratch".');
        }
        $productionDb = $context->envData($production)['database'];
        $scratchDb = $context->envData($scratch)['database'];
        if ($scratchDb['name'] === $productionDb['name'] && $scratchDb['host'] === $productionDb['host']) {
            throw new \RuntimeException('The scratch environment points at the production database. Refusing to sanitize it.');
        }

        $lock = Lock::acquire($layout->lockFile($scratch), 1800, 'sanitize');
        $work = $layout->tmpDir($scratch) . '/production-' . bin2hex(random_bytes(6)) . '.sql.gz';
        $database = $context->database($scratch);
        $scratchHoldsData = false;
        $failure = null;
        try {
            $context->step(sprintf('Copying the "%s" database into the scratch database', $production));
            $database->dump($productionDb, $work);
            $database->dropAllTables($scratchDb);
            $scratchHoldsData = true;
            $database->import($scratchDb, $work);
            @unlink($work);

            $context->step('Sanitizing the copy (drush sql:sanitize)');
            $arguments = array_merge(['sql:sanitize', '--yes'], $config->stringList('sanitize.arguments'));
            $context->drush($config)->mustRun($layout->releaseDir($production, $release), $layout->envFile($scratch), null, $arguments);

            // "drush sql:sanitize" gives every account the same known password. Remove passwords
            // altogether instead: on copies of production people log in with one-time links.
            if (in_array('users_field_data', $database->tables($scratchDb), true)) {
                $database->execute($scratchDb, 'UPDATE users_field_data SET pass = NULL');
            }

            $statements = $config->stringList('sanitize.sql');
            if ($statements !== []) {
                $context->step(sprintf('Running %d project-specific sanitizing statements', count($statements)));
                foreach ($statements as $statement) {
                    $database->execute($scratchDb, $statement);
                }
            }

            $context->step('Writing the sanitized dump');
            $target = $layout->sanitizedDump();
            $database->dump($scratchDb, $target);
            $meta = [
                'created' => State::now(),
                'source' => $production,
                'release' => $release,
                'bytes' => filesize($target),
                'sha256' => hash_file('sha256', $target),
            ];
            file_put_contents($layout->sanitizedMeta(), json_encode($meta, JSON_PRETTY_PRINT) . "\n");
            $context->step(sprintf('Sanitized dump ready (%s kB)', number_format((float) $meta['bytes'] / 1024, 0, '.', ' ')));

            return $meta;
        } catch (\Throwable $e) {
            $failure = $e;

            throw $e;
        } finally {
            if (is_file($work)) {
                @unlink($work);
            }
            // Whatever happened above, the scratch database must not keep a copy of production.
            if ($scratchHoldsData) {
                try {
                    $database->dropAllTables($scratchDb);
                } catch (\Throwable $cleanup) {
                    $context->output->writeln('<error>The scratch database could not be emptied and may still hold production data: ' . $cleanup->getMessage() . '</error>');
                    if ($failure === null) {
                        $lock->release();

                        throw new \RuntimeException('Sanitizing finished, but the scratch database could not be emptied: ' . $cleanup->getMessage(), 0, $cleanup);
                    }
                }
            }
            $lock->release();
        }
    }

    /**
     * Replaces the database of a non-production environment with the sanitized copy.
     */
    public function sync(string $env, bool $fresh = false, bool $withFiles = false): void
    {
        $context = $this->context;
        $layout = $context->layout();
        $config = $context->configFor($env);
        $environment = $config->environment($env);
        if ($environment->isProduction()) {
            throw new \RuntimeException('Refusing to overwrite the production database with sanitized data.');
        }
        if (!$environment->hasRoute()) {
            throw new \RuntimeException(sprintf('"%s" is an internal environment.', $env));
        }
        if ($fresh || !is_file($layout->sanitizedDump())) {
            $this->sanitize();
        }
        $release = $context->releases()->current($env);
        if ($release === null) {
            throw new \RuntimeException(sprintf('"%s" has no live release yet; deploy to it first.', $env));
        }
        $data = $context->envData($env);
        $lock = Lock::acquire($layout->lockFile($env), 900, 'sync');
        try {
            $database = $context->database($env);
            $context->step(sprintf('Loading the sanitized copy of production into "%s"', $env));
            // The environment is closed while its database is replaced. When this fails half-way
            // it stays closed: run the sync again, or reopen it with "maintenance <env> --off".
            // The lock is ours, so a closure by a sync is a leftover of one that failed.
            $closedHere = $context->maintenance()->enable($env, self::CLOSED_BY_SYNC)
                || $context->maintenance()->reason($env) === self::CLOSED_BY_SYNC;
            $database->dropAllTables($data['database']);
            $database->import($data['database'], $layout->sanitizedDump());
            $context->step('Applying this environment\'s code to the data (drush deploy)');
            $context->drush($config)->mustRun($layout->releaseDir($env, $release), $layout->envFile($env), $environment->url(), ['deploy', '--yes']);
            if ($closedHere) {
                $context->maintenance()->disable($env);
            }

            $production = $config->productionEnvironment();
            if ($withFiles && $production !== null) {
                $context->step('Copying uploaded public files from production');
                $context->shell()->mustRun(
                    ['rsync', '-a', '--delete', '--exclude=/php/', '--exclude=/css/', '--exclude=/js/', '--exclude=/styles/', $layout->publicFilesDir($production) . '/', $layout->publicFilesDir($env) . '/']
                );
            }
            $context->state($env)->set('last_sync', ['at' => State::now(), 'files' => $withFiles])->save();
            $context->step(sprintf('"%s" now holds a sanitized copy of production', $env));
        } finally {
            $lock->release();
        }
    }
}
