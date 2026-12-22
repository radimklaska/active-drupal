<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Scripts;

use ActiveDrupal\Tests\Support\HostSandbox;
use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The deploy script decides nothing from the plan that the caller must decide.
 */
final class RunnerDeployTest extends TestCase
{
    use TempDirTrait;

    private const COMMIT = '0123456789abcdef0123456789abcdef01234567';

    /**
     * @param array<string, string> $env
     *
     * @return array{int, string}
     */
    private function deploy(string $plannedFor, array $env): array
    {
        $sandbox = new HostSandbox($this->tempDir() . '/' . bin2hex(random_bytes(3)));
        $project = $sandbox->layout->releaseDir('dev', $sandbox->upload('dev'));
        self::assertSame(0, $sandbox->run($project, ['command' => 'release:plan', 'environment' => $plannedFor, '--commit' => self::COMMIT]), $sandbox->lastOutput);
        $plan = $this->tempDir() . '/plan-' . bin2hex(random_bytes(3)) . '.json';
        file_put_contents($plan, $sandbox->lastOutput);
        // What a built project has that the test release lacks.
        if (!is_dir($project . '/vendor/bin')) {
            mkdir($project . '/vendor/bin', 0755, true);
        }
        touch($project . '/vendor/bin/active-drupal');

        // No address of a host is given, so the script can never get as far as connecting.
        $process = new Process(
            ['bash', dirname(__DIR__, 2) . '/scripts/runner-deploy.sh', $plan, $project],
            null,
            $env + ['PATH' => (string) getenv('PATH'), 'TMPDIR' => $this->tempDir()],
        );
        $process->run();

        return [(int) $process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    }

    public function testReleasePlannedForAnotherEnvironmentIsRefused(): void
    {
        [$code, $output] = $this->deploy('prod', ['EXPECTED_ENVIRONMENT' => 'pr-7']);
        self::assertNotSame(0, $code);
        self::assertStringContainsString('planned for another environment', $output);

        [$code, $output] = $this->deploy('pr-8', ['EXPECTED_ENVIRONMENT' => 'pr-7']);
        self::assertNotSame(0, $code);
        self::assertStringContainsString('planned for another environment', $output);
    }

    public function testRunWithoutAnExpectedEnvironmentIsRefused(): void
    {
        [$code, $output] = $this->deploy('dev', []);
        self::assertNotSame(0, $code);
        self::assertStringContainsString('EXPECTED_ENVIRONMENT is not set', $output);
    }

    public function testReleaseBuiltFromAnotherCommitIsRefused(): void
    {
        [$code, $output] = $this->deploy('dev', ['EXPECTED_ENVIRONMENT' => 'dev', 'EXPECTED_COMMIT' => str_repeat('f', 40)]);
        self::assertNotSame(0, $code);
        self::assertStringContainsString('not made from the commit', $output);
    }

    public function testMatchingPlanPassesTheChecks(): void
    {
        [$code, $output] = $this->deploy('pr-7', ['EXPECTED_ENVIRONMENT' => 'pr-7', 'EXPECTED_COMMIT' => self::COMMIT]);
        // It stops later, at the first thing it needs from the host.
        self::assertNotSame(0, $code);
        self::assertStringNotContainsString('planned for another', $output);
        self::assertStringContainsString('DEPLOY_SSH_', $output);
    }
}
