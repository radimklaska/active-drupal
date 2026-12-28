<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Context;
use ActiveDrupal\Service\EnvironmentManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'status', description: 'Show every environment on the host: live release, last deploy, last backup, disk use', aliases: ['env:list'])]
final class StatusCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Print JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $context = $this->context($output);
        $report = $this->report($context);
        if ($input->getOption('json')) {
            $output->writeln((string) json_encode($report, JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }
        $table = new Table($output);
        $table->setHeaders(['Environment', 'Type', 'Address', 'Live release', 'Last deploy (UTC)', 'Result', 'Last backup (UTC)', 'Size']);
        foreach ($report['environments'] as $row) {
            $table->addRow([
                $row['name'], $row['type'], $row['url'] ?? '-', $row['release'] ?? '-',
                $row['deployed_at'] === null ? '-' : substr(str_replace('T', ' ', $row['deployed_at']), 0, 16),
                ($row['result'] ?? '-') . ($row['maintenance'] ? ' (closed: maintenance)' : ''),
                $row['last_backup_at'] === null ? '-' : substr(str_replace('T', ' ', $row['last_backup_at']), 0, 16),
                self::megabytes($row['size_kb']),
            ]);
        }
        $table->render();
        $output->writeln(sprintf(
            'Project: %s   Disk used by the project: %s%s   Sanitized copy: %s',
            $report['project'],
            self::megabytes($report['disk']['project_kb']),
            $report['disk']['limit_mb'] === null ? '' : sprintf(' (account: %s of %d MB)', self::megabytes($report['disk']['account_kb']), $report['disk']['limit_mb']),
            $report['sanitized'] === null ? 'none yet' : substr(str_replace('T', ' ', (string) $report['sanitized']['created']), 0, 16) . ' UTC'
        ));

        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    private function report(Context $context): array
    {
        $layout = $context->layout();
        $config = $context->config();
        $environments = [];
        foreach ((new EnvironmentManager($context))->names() as $name) {
            $data = is_file($layout->envFile($name)) ? $context->envData($name) : [];
            $state = $context->state($name);
            $deployments = $state->deployments();
            $last = $deployments === [] ? null : end($deployments);
            $backup = $state->get('last_backup');
            $environments[] = [
                'name' => $name,
                'type' => (string) ($data['type'] ?? 'unknown'),
                'url' => $data['url'] ?? null,
                'protected' => isset($data['protect']),
                'maintenance' => $context->maintenance()->active($name),
                'release' => $context->releases()->current($name),
                'releases' => count($context->releases()->all($name)),
                'deployed_at' => is_array($last) ? ($last['at'] ?? null) : null,
                'result' => is_array($last) ? ($last['result'] ?? null) : null,
                'commit' => is_array($last) ? ($last['commit'] ?? null) : null,
                // What the last deploy changed in the database; null when that is not known.
                'changes' => is_array($last) ? ($last['changes'] ?? null) : null,
                'last_activity' => $state->get('last_activity'),
                'last_backup_at' => is_array($backup) ? ($backup['at'] ?? null) : null,
                'last_backup_offsite' => is_array($backup) ? (bool) ($backup['offsite'] ?? false) : null,
                'size_kb' => $this->diskUsage($context, $layout->envDir($name)),
            ];
        }
        $meta = is_file($layout->sanitizedMeta()) ? json_decode((string) file_get_contents($layout->sanitizedMeta()), true) : null;
        $limit = $config->get('host.disk_limit_mb');

        return [
            'project' => $config->project,
            'generated' => gmdate('Y-m-d\TH:i:s\Z'),
            'disk' => [
                'project_kb' => $this->diskUsage($context, $layout->projectRoot),
                'account_kb' => is_int($limit) ? $this->diskUsage($context, $context->home) : null,
                'limit_mb' => is_int($limit) ? $limit : null,
            ],
            'sanitized' => is_array($meta) ? ['created' => $meta['created'] ?? null, 'bytes' => $meta['bytes'] ?? null] : null,
            'environments' => $environments,
        ];
    }

    private function diskUsage(Context $context, string $directory): ?int
    {
        if (!is_dir($directory)) {
            return null;
        }
        $result = $context->shell()->run(['du', '-sk', $directory], null, [], null, 120.0);

        return preg_match('/^(\d+)/', $result->output, $matches) === 1 ? (int) $matches[1] : null;
    }

    private static function megabytes(?int $kilobytes): string
    {
        return $kilobytes === null ? '-' : number_format($kilobytes / 1024, 1) . ' MB';
    }
}
