<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Scripts;

use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * What goes live without passing through development gets there afterwards.
 */
final class RunnerMergeBackTest extends TestCase
{
    use TempDirTrait;

    private string $clone = '';

    protected function setUp(): void
    {
        $origin = $this->tempDir() . '/origin.git';
        $this->clone = $this->tempDir() . '/clone';
        $this->execute(['git', 'init', '--quiet', '--bare', '--initial-branch=main', $origin], $this->tempDir());
        $this->execute(['git', 'clone', '--quiet', $origin, $this->clone], $this->tempDir());
        $this->git('checkout', '--quiet', '-B', 'main');
        $this->commit('main', 'lock', "one\n");
        $this->git('push', '--quiet', 'origin', 'HEAD:refs/heads/dev');
        mkdir($this->tempDir() . '/bin');
        file_put_contents($this->tempDir() . '/bin/gh', "#!/bin/sh\necho \"\$*\" >> " . escapeshellarg($this->tempDir() . '/gh-calls') . "\n");
        chmod($this->tempDir() . '/bin/gh', 0755);
    }

    /**
     * @param list<string> $command
     */
    private function execute(array $command, string $directory): string
    {
        $identity = ['GIT_AUTHOR_NAME' => 'T', 'GIT_AUTHOR_EMAIL' => 't@example.com', 'GIT_COMMITTER_NAME' => 'T', 'GIT_COMMITTER_EMAIL' => 't@example.com'];

        return trim((new Process($command, $directory, $identity))->mustRun()->getOutput());
    }

    private function git(string ...$arguments): string
    {
        return $this->execute(['git', ...array_values($arguments)], $this->clone);
    }

    private function commit(string $branch, string $file, string $content): void
    {
        if ($this->git('ls-remote', 'origin') !== '') {
            $this->git('fetch', '--quiet', 'origin');
            $this->git('checkout', '--quiet', '--detach', 'origin/' . $branch);
        }
        file_put_contents($this->clone . '/' . $file, $content);
        $this->git('add', $file);
        $this->git('commit', '--quiet', '--message', 'Change ' . $file);
        $this->git('push', '--quiet', 'origin', 'HEAD:refs/heads/' . $branch);
    }

    private function tip(string $branch): string
    {
        $this->git('fetch', '--quiet', 'origin');

        return $this->git('rev-parse', 'origin/' . $branch);
    }

    /**
     * @return string the commit to deploy, or an empty string
     */
    private function mergeBack(): string
    {
        $output = $this->tempDir() . '/output';
        file_put_contents($output, '');
        $process = new Process(['bash', dirname(__DIR__, 2) . '/scripts/runner-merge-back.sh', 'main', 'dev'], $this->clone, [
            'PATH' => $this->tempDir() . '/bin:' . getenv('PATH'),
            'GITHUB_OUTPUT' => $output,
        ]);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        return trim(str_replace('commit=', '', (string) file_get_contents($output)));
    }

    public function testNothingHappensWhenDevelopmentHasEverything(): void
    {
        $this->commit('dev', 'feature', "new\n");
        $before = $this->tip('dev');
        self::assertSame('', $this->mergeBack());
        self::assertSame($before, $this->tip('dev'));
    }

    public function testUpdateIsMergedNextToUnfinishedWork(): void
    {
        $this->commit('dev', 'feature', "new\n");
        $this->commit('main', 'lock', "two\n");
        $main = $this->tip('main');

        $commit = $this->mergeBack();

        self::assertSame($this->tip('dev'), $commit);
        self::assertSame('new', $this->git('show', $commit . ':feature'));
        self::assertSame('two', $this->git('show', $commit . ':lock'));
        // Production is not touched.
        self::assertSame($main, $this->tip('main'));
    }

    public function testReleaseMovesDevelopmentForwardWithoutADeploy(): void
    {
        $this->commit('dev', 'feature', "new\n");
        $this->git('checkout', '--quiet', '--detach', 'origin/main');
        $this->git('merge', '--quiet', '--no-ff', '--message', 'Release', $this->tip('dev'));
        $this->git('push', '--quiet', 'origin', 'HEAD:refs/heads/main');

        self::assertSame('', $this->mergeBack());
        self::assertSame($this->tip('main'), $this->tip('dev'));
    }

    public function testConflictBecomesAPullRequestFromABranchOfItsOwn(): void
    {
        $this->commit('dev', 'lock', "three\n");
        $this->commit('main', 'lock', "two\n");
        $development = $this->tip('dev');

        self::assertSame('', $this->mergeBack());

        self::assertSame($development, $this->tip('dev'));
        self::assertSame($this->tip('main'), $this->tip('active-drupal/live-into-development'));
        self::assertStringContainsString('pr create --head active-drupal/live-into-development --base dev', (string) file_get_contents($this->tempDir() . '/gh-calls'));
    }
}
