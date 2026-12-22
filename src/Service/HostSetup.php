<?php

declare(strict_types=1);

namespace ActiveDrupal\Service;

use ActiveDrupal\Config\ConfigException;
use ActiveDrupal\Config\ProjectConfig;
use ActiveDrupal\Context;
use ActiveDrupal\Host\EnvFile;

/**
 * Prepares the hosting account once and keeps it in step with the configuration:
 * directories, the wrapper script, the backup tool and the scheduled jobs.
 */
final class HostSetup
{
    public const RESTIC_VERSION = '0.20.0';

    /** SHA-256 of restic_<version>_linux_<arch>.bz2 as published in the release's SHA256SUMS file. */
    private const RESTIC_SHA256 = [
        'amd64' => '0ccd9fa7885074a24603b051e01bf9bd8b5e45d6a1791e9d9887e9e9372107f7',
        'arm64' => '1188daded239bccb5952a01d2ad33e77a0d3dc34f9d9fc1e7fdda618d44938ef',
    ];

    private const CRON_PATTERN = '/^(@(hourly|daily|weekly|monthly)|[0-9*\/,-]+( [0-9*\/,-]+){4})$/D';

    public function __construct(private readonly Context $context)
    {
    }

    public function run(ProjectConfig $config, bool $installTools = true): void
    {
        $layout = $this->context->layout();
        foreach ([$layout->binDir(), $layout->envsDir(), dirname($layout->sanitizedDump()), $layout->sharedDir() . '/logs'] as $directory) {
            if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new \RuntimeException(sprintf('Cannot create %s', $directory));
            }
        }
        @chmod($layout->projectRoot, 0711);
        @chmod($layout->sharedDir(), 0700);
        $this->writeWrapper($config);
        if ($installTools && (bool) $config->get('backup.enabled', true)) {
            $this->installRestic();
        }
        $this->writeCrontab($config);
    }

    private function writeWrapper(ProjectConfig $config): void
    {
        $layout = $this->context->layout();
        $first = $config->productionEnvironment() ?? 'prod';
        $script = <<<BASH
            #!/usr/bin/env bash
            # Written by active-drupal. Runs the command line tool shipped with a deployed release:
            # the production release when there is one, otherwise any other environment's.
            set -euo pipefail
            export PATH="/usr/local/bin:/usr/bin:/bin:\${PATH:-}"
            root="\$(cd "\$(dirname "\${BASH_SOURCE[0]}")/.." && pwd)"
            for candidate in "\$root/envs/{$first}/current" "\$root"/envs/*/current; do
              if [ -f "\$candidate/vendor/bin/active-drupal" ]; then
                exec {$config->hostPhp} "\$candidate/vendor/bin/active-drupal" "\$@"
              fi
            done
            echo "active-drupal: no deployed release found under \$root/envs" >&2
            exit 1

            BASH;
        EnvFile::writePrivate($layout->wrapper(), $script);
        chmod($layout->wrapper(), 0700);
    }

    /**
     * Downloads the pinned restic release and verifies its checksum before installing it.
     */
    public function installRestic(): void
    {
        $binary = $this->context->layout()->resticBinary();
        $shell = $this->context->shell();
        if (is_executable($binary) && str_contains($shell->run([$binary, 'version'])->output, 'restic ' . self::RESTIC_VERSION . ' ')) {
            return;
        }
        $arch = match (php_uname('m')) {
            'x86_64', 'amd64' => 'amd64',
            'aarch64', 'arm64' => 'arm64',
            default => null,
        };
        if ($arch === null || PHP_OS_FAMILY !== 'Linux') {
            $this->context->warn('No pinned restic build for this platform; install restic ' . self::RESTIC_VERSION . ' by hand as ' . $binary . '.');

            return;
        }
        $this->context->step('Installing restic ' . self::RESTIC_VERSION . ' (backup tool)');
        $url = sprintf('https://github.com/restic/restic/releases/download/v%1$s/restic_%1$s_linux_%2$s.bz2', self::RESTIC_VERSION, $arch);
        $archive = $binary . '.download.bz2';
        try {
            $shell->mustRun(['curl', '--fail', '--silent', '--show-error', '--location', '--proto', '=https', '--max-time', '300', '--output', $archive, $url]);
            $actual = hash_file('sha256', $archive);
            if (!is_string($actual) || !hash_equals(self::RESTIC_SHA256[$arch], $actual)) {
                throw new \RuntimeException('The downloaded restic archive does not match the expected checksum; nothing was installed.');
            }
            $shell->mustRun(['bash', '-c', 'set -euo pipefail; bunzip2 -c "$1" > "$2.new"; chmod 0700 "$2.new"; mv -f "$2.new" "$2"', 'install', $archive, $binary]);
        } finally {
            @unlink($archive);
            @unlink($binary . '.new');
        }
    }

    /**
     * Replaces this project's block in the user's crontab.
     */
    private function writeCrontab(ProjectConfig $config): void
    {
        $shell = $this->context->shell();
        if (!$shell->run(['bash', '-c', 'command -v crontab'])->successful()) {
            $this->context->warn('No crontab command on this host: schedule "active-drupal cron --all" and the backups another way.');

            return;
        }
        $layout = $this->context->layout();
        $wrapper = $layout->wrapper();
        $log = $layout->sharedDir() . '/logs/cron.log';
        $lines = [];
        $schedule = static function (mixed $value, string $setting): ?string {
            if ($value === false || $value === null || $value === '') {
                return null;
            }
            if (!is_string($value) || preg_match(self::CRON_PATTERN, $value) !== 1) {
                throw new ConfigException(sprintf('"%s" must be a five-field cron expression such as "*/15 * * * *", or false.', $setting));
            }

            return $value;
        };
        if (($when = $schedule($config->get('cron.drupal', '*/15 * * * *'), 'cron.drupal')) !== null) {
            $lines[] = sprintf('%s %s cron --all >> %s 2>&1', $when, $wrapper, $log);
        }
        $production = $config->productionEnvironment();
        if ($production !== null && (bool) $config->get('backup.enabled', true)
            && ($when = $schedule($config->get('backup.schedule', '17 2 * * *'), 'backup.schedule')) !== null) {
            $lines[] = sprintf('%s %s backup %s --label=scheduled >> %s 2>&1', $when, $wrapper, $production, $log);
        }
        if ($production !== null && (bool) $config->get('sanitize.enabled', true)
            && ($when = $schedule($config->get('sanitize.schedule', '47 2 * * *'), 'sanitize.schedule')) !== null) {
            $lines[] = sprintf('%s %s sanitize >> %s 2>&1', $when, $wrapper, $log);
        }

        $begin = '# BEGIN active-drupal ' . $config->project;
        $end = '# END active-drupal ' . $config->project;
        $existing = $shell->run(['crontab', '-l']);
        $current = $existing->successful() ? $existing->output : '';
        $kept = [];
        $inside = false;
        foreach (preg_split('/\R/', rtrim($current)) ?: [] as $line) {
            if (trim($line) === $begin) {
                $inside = true;
            } elseif (trim($line) === $end) {
                $inside = false;
            } elseif (!$inside) {
                $kept[] = $line;
            }
        }
        $block = $lines === [] ? [] : array_merge([$begin], $lines, [$end]);
        $new = trim(implode("\n", array_merge($kept, $block))) . "\n";
        if (trim($new) === trim($current)) {
            return;
        }
        if (trim($new) === '') {
            $shell->run(['crontab', '-r']);

            return;
        }
        $shell->mustRun(['crontab', '-'], null, [], $new);
        $this->context->info(sprintf('Scheduled jobs updated (%d entries).', count($lines)));
    }
}
