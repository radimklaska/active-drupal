<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Scripts;

use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Which finished runs are reported to Slack and Discord, and in which channel.
 */
final class RunnerNotifyTest extends TestCase
{
    use TempDirTrait;

    private const CHANNELS = [
        'SLACK_WEBHOOK' => 'https://hooks.slack.example/normal',
        'SLACK_WEBHOOK_PRIORITY' => 'https://hooks.slack.example/priority',
        'DISCORD_WEBHOOK' => 'https://discord.example/normal',
        'DISCORD_WEBHOOK_PRIORITY' => 'https://discord.example/priority',
    ];

    protected function setUp(): void
    {
        $dir = $this->tempDir();
        mkdir($dir . '/bin');
        mkdir($dir . '/api');
        mkdir($dir . '/sent');
        // Answers from files named after the path; --jq is applied as gh does.
        file_put_contents($dir . '/bin/gh', <<<SH
            #!/bin/bash
            path="\${2#repos/me/site/}"; file="$dir/api/\$(printf '%s' "\${path%%\\?*}" | tr / _).json"
            [ -f "\$file" ] || exit 1
            if [ "\${3:-}" = --jq ]; then jq -r "\$4" "\$file"; else cat "\$file"; fi
            SH);
        // Keeps the message under the last part of the address, which has to come through standard input.
        file_put_contents($dir . '/bin/curl', <<<SH
            #!/bin/bash
            url="\$(sed -n 's/^url = "https:\\/\\/\\(.*\\)"\$/\\1/p')"
            case "\$*" in *"\$url"*) exit 9 ;; esac
            for argument; do case "\$argument" in @*) cp "\${argument#@}" "$dir/sent/\$(printf '%s' "\$url" | tr / _)" ;; esac; done
            [ ! -f "$dir/refuse" ] || { echo 'curl: (22) 404' >&2; exit 22; }
            SH);
        chmod($dir . '/bin/gh', 0755);
        chmod($dir . '/bin/curl', 0755);
    }

    /**
     * @param array<mixed> $answer
     */
    private function api(string $path, array $answer): void
    {
        file_put_contents($this->tempDir() . '/api/' . str_replace('/', '_', $path) . '.json', json_encode($answer));
    }

    /**
     * @param array<string, mixed>       $run
     * @param list<array<string, mixed>> $jobs
     */
    private function finishedRun(array $run, array $jobs): void
    {
        $this->api('actions/runs/7/attempts/1', $run + [
            'name' => 'Deploy', 'event' => 'push', 'conclusion' => 'success', 'head_sha' => str_repeat('a', 40),
            'html_url' => 'https://github.com/me/site/actions/runs/7', 'display_title' => 'A change',
            'run_started_at' => '2026-12-28T10:00:00Z', 'updated_at' => '2026-12-28T10:30:00Z',
            'head_commit' => ['message' => "Merge pull request #5 from me/topic\n\nNew <menu> for @everyone"],
            'head_repository' => ['full_name' => 'me/site'], 'repository' => ['html_url' => 'https://github.com/me/site'],
        ]);
        foreach ($jobs as $i => $job) {
            $jobs[$i] += ['id' => $i + 1, 'html_url' => 'https://github.com/me/site/job/' . ($i + 1), 'started_at' => '2026-12-28T10:01:00Z', 'steps' => [[]]];
        }
        $this->api('actions/runs/7/attempts/1/jobs', ['jobs' => $jobs]);
    }

    /**
     * @param array<string, string> $channels
     *
     * @return array<string, string> the texts by address
     */
    private function notify(string $run = '7', array $channels = self::CHANNELS, int $code = 0): array
    {
        $process = new Process(['bash', dirname(__DIR__, 2) . '/scripts/runner-notify.sh', $run], $this->tempDir(), $channels + [
            'PATH' => $this->tempDir() . '/bin:' . getenv('PATH'), 'GITHUB_REPOSITORY' => 'me/site', 'RUNNER_TEMP' => $this->tempDir(),
            'SLACK_WEBHOOK' => false, 'SLACK_WEBHOOK_PRIORITY' => false, 'DISCORD_WEBHOOK' => false, 'DISCORD_WEBHOOK_PRIORITY' => false,
        ]);
        $process->run();
        $output = $process->getOutput() . $process->getErrorOutput();
        self::assertSame($code, $process->getExitCode(), $output);
        self::assertStringNotContainsString('.example/', $output, 'An address of a webhook was printed.');
        $sent = [];
        foreach (glob($this->tempDir() . '/sent/*') ?: [] as $file) {
            $payload = json_decode((string) file_get_contents($file), true);
            self::assertIsArray($payload);
            if (isset($payload['content'])) {
                self::assertSame(['parse' => []], $payload['allowed_mentions']);
                self::assertLessThanOrEqual(2000, mb_strlen($payload['content']));
            }
            $sent[basename($file)] = $payload['text'] ?? $payload['content'];
        }

        return $sent;
    }

    public function testDeployOfDevelopmentGoesToTheNormalChannel(): void
    {
        $this->finishedRun([], [['name' => 'Development / Build', 'conclusion' => 'success'], ['name' => 'Development / Deploy to dev', 'conclusion' => 'success']]);
        $this->api('deployments', [['id' => 3, 'production_environment' => false]]);
        $this->api('deployments/3/statuses', [['environment_url' => 'https://dev.example.com']]);

        $sent = $this->notify();

        self::assertSame(['discord.example_normal', 'hooks.slack.example_normal'], array_keys($sent));
        self::assertStringContainsString('site: deployed dev', $sent['hooks.slack.example_normal']);
        self::assertStringContainsString('|New &lt;menu&gt; for @everyone (#5)>', $sent['hooks.slack.example_normal']);
        self::assertStringContainsString('New \<menu\> for @everyone', $sent['discord.example_normal']);
        // Discord makes no link of an address that is the text of a link.
        self::assertStringEndsWith("\n- <https://dev.example.com>", $sent['discord.example_normal']);
    }

    public function testDeployOfProductionGoesToThePriorityChannel(): void
    {
        $this->finishedRun([], [['name' => 'Production / Deploy to live', 'conclusion' => 'success']]);
        // Whatever its name is.
        $this->api('deployments', [['id' => 3, 'production_environment' => true]]);

        $sent = $this->notify();

        self::assertSame(['discord.example_priority', 'hooks.slack.example_priority'], array_keys($sent));
        self::assertStringContainsString('site: deployed live', $sent['discord.example_priority']);
    }

    public function testFailureGoesToThePriorityChannelWithItsReason(): void
    {
        $this->finishedRun(['name' => 'Watchdog', 'event' => 'schedule', 'conclusion' => 'failure'], [['name' => 'watchdog / Check', 'conclusion' => 'failure']]);
        $this->api('check-runs/1/annotations', [
            ['annotation_level' => 'failure', 'message' => 'Process completed with exit code 1.'],
            ['annotation_level' => 'failure', 'message' => "production has no\nbackup yet " . str_repeat('*', 5000)],
        ]);

        $sent = $this->notify();

        self::assertSame(['discord.example_priority', 'hooks.slack.example_priority'], array_keys($sent));
        self::assertStringContainsString('site: Watchdog failed', $sent['discord.example_priority']);
        self::assertStringContainsString('production has no backup yet', $sent['discord.example_priority']);
        self::assertStringNotContainsString('exit code', $sent['discord.example_priority']);
    }

    public function testMergedUpdatesAreNewsAndOpenOnesNeedAPerson(): void
    {
        $this->finishedRun(['name' => 'Updates', 'event' => 'schedule'], [
            ['name' => 'updates / Security and minor updates / Merge the pull request', 'conclusion' => 'success'],
            ['name' => 'updates / Deploy development (dev) / Deploy to dev', 'conclusion' => 'success'],
        ]);
        $pull = static fn (int $number, string $title, array $values): array => $values + [
            'number' => $number, 'title' => $title, 'html_url' => 'https://github.com/me/site/pull/' . $number,
            'user' => ['login' => 'github-actions[bot]'], 'head' => ['ref' => 'active-drupal/updates'],
            'state' => 'open', 'merged_at' => null, 'created_at' => '2026-12-28T10:05:00Z',
        ];
        $this->api('pulls', [
            $pull(1, 'Minor', ['state' => 'closed', 'merged_at' => '2026-12-28T10:10:00Z']),
            $pull(2, 'Major', []),
            $pull(3, 'Known since yesterday', ['created_at' => '2026-12-27T10:05:00Z']),
            $pull(4, 'By a person', ['user' => ['login' => 'me']]),
        ]);

        $sent = $this->notify('7', ['SLACK_WEBHOOK' => self::CHANNELS['SLACK_WEBHOOK'], 'SLACK_WEBHOOK_PRIORITY' => self::CHANNELS['SLACK_WEBHOOK_PRIORITY']]);

        self::assertCount(2, $sent);
        self::assertStringContainsString('site: deployed dev', $sent['hooks.slack.example_normal']);
        self::assertStringContainsString('Merged: Minor (#1)', $sent['hooks.slack.example_normal']);
        self::assertStringContainsString('site: Updates needs you', $sent['hooks.slack.example_priority']);
        self::assertStringContainsString('Waiting for you: Major (#2)', $sent['hooks.slack.example_priority']);
        self::assertStringNotContainsString('yesterday', implode($sent));
        self::assertStringNotContainsString('By a person', implode($sent));
    }

    public function testUpdatesThatWentLiveAreToldOnceInEachChannel(): void
    {
        $this->finishedRun(['name' => 'Updates', 'event' => 'schedule'], [
            ['name' => 'updates / Security and minor updates / Merge the pull request', 'conclusion' => 'success'],
            ['name' => 'updates / Deploy the updates (prod) / Deploy to prod', 'conclusion' => 'success'],
        ]);
        $this->api('pulls', [[
            'number' => 1, 'title' => 'Minor', 'html_url' => 'https://github.com/me/site/pull/1', 'user' => ['login' => 'github-actions[bot]'],
            'head' => ['ref' => 'active-drupal/updates'], 'state' => 'closed', 'merged_at' => '2026-12-28T10:10:00Z', 'created_at' => '2026-12-28T10:05:00Z',
        ]]);

        $sent = $this->notify('7', ['SLACK_WEBHOOK' => self::CHANNELS['SLACK_WEBHOOK'], 'SLACK_WEBHOOK_PRIORITY' => self::CHANNELS['SLACK_WEBHOOK_PRIORITY']]);

        self::assertSame(['hooks.slack.example_priority'], array_keys($sent));
        self::assertStringContainsString('site: deployed prod', $sent['hooks.slack.example_priority']);
        self::assertStringContainsString('Merged: Minor (#1)', $sent['hooks.slack.example_priority']);
    }

    public function testWithoutAPriorityChannelNothingIsLost(): void
    {
        $this->finishedRun(['conclusion' => 'startup_failure'], []);

        $sent = $this->notify('7', ['DISCORD_WEBHOOK' => self::CHANNELS['DISCORD_WEBHOOK']]);

        self::assertSame(['discord.example_normal'], array_keys($sent));
        self::assertStringContainsString('site: Deploy failed', $sent['discord.example_normal']);
    }

    public function testQuietWhenThereIsNothingToTell(): void
    {
        $this->finishedRun(['name' => 'Watchdog', 'event' => 'schedule'], [['name' => 'watchdog / Check', 'conclusion' => 'success']]);
        self::assertSame([], $this->notify());

        // Replaced by a newer run before it started.
        $this->finishedRun(['conclusion' => 'cancelled'], [['name' => 'Production', 'conclusion' => 'cancelled', 'steps' => []]]);
        self::assertSame([], $this->notify());

        // The workflows of a fork can claim anything.
        $this->finishedRun(['head_repository' => ['full_name' => 'other/site']], [['name' => 'Deploy to prod', 'conclusion' => 'success']]);
        self::assertSame([], $this->notify());

        self::assertSame([], $this->notify('7', []));
    }

    public function testRunThatStoppedHalfWayIsReported(): void
    {
        $this->finishedRun(['conclusion' => 'cancelled'], [['name' => 'Production / Deploy to prod', 'conclusion' => 'cancelled']]);

        self::assertStringContainsString('ran out of time', $this->notify()['hooks.slack.example_priority']);
    }

    public function testTestMessageReachesEveryChannelAndARefusalIsAnError(): void
    {
        self::assertCount(4, $this->notify('test'));
        $this->notify('test', [], 1);
        touch($this->tempDir() . '/refuse');
        $this->notify('test', self::CHANNELS, 1);
    }
}
