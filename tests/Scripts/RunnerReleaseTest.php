<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Scripts;

use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The version of a release tells how hard it is to take back.
 */
final class RunnerReleaseTest extends TestCase
{
    use TempDirTrait;

    private const CODE_ONLY = ['updates' => false, 'configuration' => false];
    private const UPDATES = ['updates' => true, 'configuration' => false];

    /**
     * @param array<string, bool>|null $changes
     * @param array<string, string>    $env
     *
     * @return array{int, string}
     */
    private function release(int $commit, ?array $changes, int $major = 1, array $env = []): array
    {
        $fake = dirname(__DIR__) . '/fixtures/fake-gh-releases';
        $process = new Process(['bash', dirname(__DIR__, 2) . '/scripts/runner-release.sh'], null, $env + [
            'PATH' => $fake . ':' . getenv('PATH'),
            'TMPDIR' => $this->tempDir(),
            'FAKE_GH_STORE' => $this->file(),
            'GITHUB_REPOSITORY' => 'example/site',
            'RETRY_SECONDS' => '0',
            'VERSIONED' => (string) json_encode([
                'commit' => self::commit($commit), 'release' => '20260101-100000-1111111', 'url' => 'https://example.com', 'major' => $major, 'changes' => $changes,
            ]),
        ]);
        $process->run();

        return [(int) $process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    }

    private function file(): string
    {
        return $this->tempDir() . '/github.json';
    }

    /**
     * @param array<string, int>   $tags version => commit
     * @param array<string, mixed> $more
     */
    private function github(array $tags = [], array $more = []): void
    {
        file_put_contents($this->file(), json_encode($more + [
            'history' => array_map(self::commit(...), range(1, 9)),
            'tags' => (object) array_map(self::commit(...), $tags),
            'releases' => (object) [],
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(string $what): array
    {
        return json_decode((string) file_get_contents($this->file()), true)[$what];
    }

    private static function commit(int $number): string
    {
        return str_repeat((string) $number, 40);
    }

    /**
     * @return iterable<string, array{array<string, int>, array<string, bool>|null, int, string}>
     */
    public static function versions(): iterable
    {
        yield 'the first one' => [[], self::CODE_ONLY, 1, 'v1.0.0'];
        yield 'code only' => [['v1.4.2' => 1], self::CODE_ONLY, 1, 'v1.4.3'];
        yield 'update hooks' => [['v1.4.2' => 1], self::UPDATES, 1, 'v1.5.0'];
        yield 'configuration' => [['v1.4.2' => 1], ['updates' => false, 'configuration' => true], 1, 'v1.5.0'];
        yield 'both' => [['v1.4.2' => 1], ['updates' => true, 'configuration' => true], 1, 'v1.5.0'];
        yield 'not known' => [['v1.4.2' => 1], null, 1, 'v1.5.0'];
        yield 'major raised by hand' => [['v1.4.2' => 1], self::CODE_ONLY, 2, 'v2.0.0'];
        yield 'major lower than what there is' => [['v3.0.0' => 1], self::CODE_ONLY, 1, 'v3.0.1'];
        yield 'numbers, not text' => [['v1.9.0' => 1, 'v1.10.0' => 2, 'v1.2.0' => 1], self::UPDATES, 1, 'v1.11.0'];
        yield 'other tags' => [['v2' => 1, 'v9.0.0-beta1' => 1, 'release-8.0.0' => 1], self::CODE_ONLY, 1, 'v1.0.0'];
    }

    /**
     * @param array<string, int>       $tags
     * @param array<string, bool>|null $changes
     */
    #[DataProvider('versions')]
    public function testVersion(array $tags, ?array $changes, int $major, string $expected): void
    {
        $this->github($tags);
        $outputs = $this->tempDir() . '/outputs';
        [$code, $output] = $this->release(5, $changes, $major, ['GITHUB_OUTPUT' => $outputs]);
        self::assertSame(0, $code, $output);
        self::assertSame("version=$expected\n", (string) file_get_contents($outputs));
        self::assertSame(self::commit(5), $this->stored('tags')[$expected] ?? null, $output);
        self::assertSame([$expected], array_keys($this->stored('releases')));
    }

    public function testNotesSayHowToRevertAndWhatChanged(): void
    {
        $this->github(['v1.0.0' => 1]);
        $this->release(2, self::UPDATES);
        $this->release(3, self::CODE_ONLY);
        $releases = $this->stored('releases');
        self::assertStringContainsString('ran database updates', $releases['v1.1.0']['body']);
        self::assertStringContainsString('`rollback-with-database`', $releases['v1.1.0']['body']);
        self::assertStringContainsString('Changes since v1.0.0', $releases['v1.1.0']['body']);
        self::assertStringContainsString('code only', $releases['v1.1.1']['body']);
        self::assertStringContainsString('operation `rollback` is', $releases['v1.1.1']['body']);
        self::assertStringContainsString('Changes since v1.1.0', $releases['v1.1.1']['body']);
        self::assertStringContainsString('https://example.com', $releases['v1.1.1']['body']);
    }

    public function testSameOrOlderCommitGetsNoNewVersion(): void
    {
        $this->github(['v1.0.0' => 3]);
        foreach ([3, 3, 2] as $commit) {
            [$code, $output] = $this->release($commit, self::CODE_ONLY);
            self::assertSame(0, $code, $output);
        }
        self::assertSame(['v1.0.0'], array_keys($this->stored('tags')));
        // The tag had no release: it was made by hand, or the job stopped in between.
        self::assertSame(['v1.0.0'], array_keys($this->stored('releases')));
    }

    public function testVersionTakenByAnotherDeployIsNotUsedTwice(): void
    {
        $this->github(['v1.0.0' => 1], ['race' => self::commit(4)]);
        [$code, $output] = $this->release(5, self::CODE_ONLY);
        self::assertSame(0, $code, $output);
        self::assertSame(self::commit(4), $this->stored('tags')['v1.0.1']);
        self::assertSame(self::commit(5), $this->stored('tags')['v1.0.2']);
    }

    public function testMissingPermissionIsNoFailure(): void
    {
        $this->github();
        [$code, $output] = $this->release(5, self::CODE_ONLY, 1, ['FAKE_GH_FORBIDDEN' => '1']);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('contents: write', $output);
    }

    public function testAnInterruptedJobCanBeRunAgain(): void
    {
        $this->github(['v1.0.0' => 1]);
        foreach (['tags', 'git/refs', 'releases'] as $broken) {
            [$code, $output] = $this->release(5, self::UPDATES, 1, ['FAKE_GH_BROKEN' => $broken]);
            self::assertSame(1, $code, $output);
            self::assertStringContainsString('Run the failed job again', $output);
        }
        [$code, $output] = $this->release(5, self::UPDATES);
        self::assertSame(0, $code, $output);
        self::assertSame(['v1.0.0', 'v1.1.0'], array_keys($this->stored('tags')));
        self::assertStringContainsString('Changes since v1.0.0', $this->stored('releases')['v1.1.0']['body']);
    }
}
