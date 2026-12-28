<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Scripts;

use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * What is live on the host is what the Deployments page of the repository shows as active.
 */
final class RunnerRecordTest extends TestCase
{
    use TempDirTrait;

    private const FIRST = '20260101-100000-1111111';
    private const SECOND = '20260102-100000-2222222';

    /**
     * @param list<array<string, string|null>> $environments
     * @param array<string, string>            $env
     *
     * @return array{int, string}
     */
    private function record(array $environments, bool $complete = false, array $env = []): array
    {
        $fake = dirname(__DIR__) . '/fixtures/fake-gh';
        $process = new Process(['bash', dirname(__DIR__, 2) . '/scripts/runner-record.sh'], null, $env + [
            'PATH' => $fake . ':' . getenv('PATH'),
            'TMPDIR' => $this->tempDir(),
            'FAKE_GH_STORE' => $this->store(),
            'GITHUB_REPOSITORY' => 'example/site',
            'LIVE' => (string) json_encode(['complete' => $complete, 'environments' => $environments]),
        ]);
        $process->run();

        return [(int) $process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    }

    private function store(): string
    {
        return $this->tempDir() . '/deployments.json';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function deployments(): array
    {
        return is_file($this->store()) ? json_decode((string) file_get_contents($this->store()), true) : [];
    }

    /**
     * @return array<string, string> environment => release
     */
    private function active(): array
    {
        $active = [];
        foreach ($this->deployments() as $deployment) {
            if ($deployment['state'] === 'success') {
                self::assertArrayNotHasKey($deployment['environment'], $active, 'One active deployment per environment.');
                $active[$deployment['environment']] = $deployment['payload']['release'] ?? 'foreign';
            }
        }
        ksort($active);

        return $active;
    }

    /**
     * @return array<string, string|null>
     */
    private static function live(string $name, ?string $release): array
    {
        $type = ['prod' => 'production', 'dev' => 'development'][$name] ?? 'preview';

        return ['name' => $name, 'type' => $type, 'url' => 'https://' . $name . '.example.com', 'release' => $release];
    }

    public function testOnlyTheLiveReleaseIsActiveAlsoOnProduction(): void
    {
        foreach (['prod', 'dev'] as $name) {
            foreach ([self::FIRST, self::SECOND] as $release) {
                [$code, $output] = $this->record([self::live($name, $release)]);
                self::assertSame(0, $code, $output);
            }
        }
        self::assertSame(['dev' => self::SECOND, 'prod' => self::SECOND], $this->active());
        self::assertCount(4, $this->deployments());
        self::assertSame(str_pad('2222222', 40, '0'), $this->deployments()[1]['ref']);
        self::assertSame('https://prod.example.com', $this->deployments()[1]['url']);
    }

    public function testSameReleaseIsRecordedOnceAndARollbackAgain(): void
    {
        foreach ([self::FIRST, self::FIRST, self::SECOND, self::FIRST] as $release) {
            [$code, $output] = $this->record([self::live('prod', $release)]);
            self::assertSame(0, $code, $output);
        }
        self::assertSame(['prod' => self::FIRST], $this->active());
        self::assertCount(3, $this->deployments());
    }

    public function testRemovedPreviewIsNoLongerActive(): void
    {
        $this->record([self::live('dev', self::FIRST), self::live('pr-7', self::FIRST)]);
        [$code, $output] = $this->record([['name' => 'pr-7', 'release' => null]]);
        self::assertSame(0, $code, $output);
        self::assertSame(['dev' => self::FIRST], $this->active());
    }

    public function testOnlyACompleteListRetiresWhatItDoesNotName(): void
    {
        $this->record([self::live('dev', self::FIRST), self::live('pr-7', self::FIRST)]);
        $this->record([self::live('dev', self::SECOND)]);
        self::assertSame(['dev' => self::SECOND, 'pr-7' => self::FIRST], $this->active());
        [$code, $output] = $this->record([self::live('dev', self::SECOND)], true);
        self::assertSame(0, $code, $output);
        self::assertSame(['dev' => self::SECOND], $this->active());
    }

    public function testDeploymentsOfOthersAreLeftAlone(): void
    {
        file_put_contents($this->store(), json_encode([
            ['id' => 1, 'environment' => 'github-pages', 'ref' => 'main', 'payload' => '', 'state' => 'success'],
        ]));
        [$code, $output] = $this->record([self::live('dev', self::FIRST)], true);
        self::assertSame(0, $code, $output);
        self::assertSame(['dev' => self::FIRST, 'github-pages' => 'foreign'], $this->active());
    }

    public function testPreviewShowsTheCommitThatWasPushed(): void
    {
        [$code, $output] = $this->record([self::live('pr-7', '20260101-100000-aaaaaaa')]);
        self::assertSame(0, $code, $output);
        self::assertSame(str_repeat('c', 40), $this->deployments()[0]['ref']);
    }

    public function testMissingPermissionIsNoFailure(): void
    {
        [$code, $output] = $this->record([self::live('dev', self::FIRST)], false, ['FAKE_GH_FORBIDDEN' => '1']);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('deployments: write', $output);
        self::assertSame([], $this->deployments());
    }

    public function testUnexpectedValuesAreRefused(): void
    {
        [$code] = $this->record([['name' => 'dev', 'type' => 'development', 'url' => 'https://dev.example.com', 'release' => '../../x']]);
        self::assertNotSame(0, $code);
        [$code] = $this->record([], false, ['LIVE' => '']);
        self::assertNotSame(0, $code);
        self::assertSame([], $this->deployments());
    }
}
