<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Host;

use ActiveDrupal\Host\EnvFile;
use ActiveDrupal\Host\Layout;
use ActiveDrupal\Host\Lock;
use ActiveDrupal\Host\LockException;
use ActiveDrupal\Host\Releases;
use ActiveDrupal\Host\Shell;
use ActiveDrupal\Host\ShellException;
use ActiveDrupal\Host\State;
use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\TestCase;

final class HostFilesTest extends TestCase
{
    use TempDirTrait;

    private const R1 = '20260101-000001-aaaaaaa';
    private const R2 = '20260101-000002-bbbbbbb';
    private const R3 = '20260101-000003-ccccccc';
    private const R4 = '20260101-000004-ddddddd';

    private function layoutWithReleases(string ...$ids): Layout
    {
        $layout = new Layout($this->tempDir() . '/site');
        foreach ($ids as $id) {
            mkdir($layout->releaseDir('dev', $id) . '/web', 0755, true);
            file_put_contents($layout->releaseDir('dev', $id) . '/web/index.php', $id);
        }

        return $layout;
    }

    public function testEnvFileRoundTripKeepsAwkwardSecrets(): void
    {
        $file = $this->tempDir() . '/envs/dev/env.php';
        $data = [
            'env' => 'dev',
            'database' => ['password' => "p'a\"s\\s\$w`o;rd \n<?php ?> {\$x} \0 ěšč"],
            'hash_salt' => str_repeat('x', 74),
            'nested' => ['list' => [1, true, null, 1.5]],
        ];

        EnvFile::write($file, $data);

        self::assertSame($data, EnvFile::read($file));
        self::assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
        self::assertSame([], glob(dirname($file) . '/*.tmp'));
    }

    public function testEnvFileReadFailsClearly(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Environment file not found');
        EnvFile::read($this->tempDir() . '/missing.php');
    }

    public function testReleasesAreListedOldestFirstAndJunkIsIgnored(): void
    {
        $layout = $this->layoutWithReleases(self::R2, self::R1, self::R3);
        mkdir($layout->releasesDir('dev') . '/not-a-release');
        touch($layout->releasesDir('dev') . '/20260101-000009-eeeeeee');

        $releases = new Releases($layout);

        self::assertSame([self::R1, self::R2, self::R3], $releases->all('dev'));
        self::assertSame([], $releases->all('prod'));
        self::assertNull($releases->current('dev'));
    }

    public function testActivateSwitchesTheCurrentLinkWithARelativeTarget(): void
    {
        $layout = $this->layoutWithReleases(self::R1, self::R2);
        $releases = new Releases($layout);

        $releases->activate('dev', self::R1);
        self::assertSame(self::R1, $releases->current('dev'));
        self::assertSame('releases/' . self::R1, readlink($layout->currentLink('dev')));

        $releases->activate('dev', self::R2);
        self::assertSame(self::R2, $releases->current('dev'));
        self::assertSame(self::R2, file_get_contents($layout->currentLink('dev') . '/web/index.php'));
        self::assertSame(['current', 'releases'], array_values(array_diff(scandir($layout->envDir('dev')) ?: [], ['.', '..'])));
    }

    public function testActivateRefusesMissingReleases(): void
    {
        $layout = $this->layoutWithReleases(self::R1);
        $releases = new Releases($layout);
        $releases->activate('dev', self::R1);

        try {
            $releases->activate('dev', self::R2);
            self::fail('Expected a missing release to be refused.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('does not exist', $e->getMessage());
        }
        self::assertSame(self::R1, $releases->current('dev'), 'The live release must be untouched.');
    }

    public function testPruneKeepsNewestLiveAndProtectedReleases(): void
    {
        $layout = $this->layoutWithReleases(self::R1, self::R2, self::R3, self::R4);
        $releases = new Releases($layout);
        // The live release is the oldest one: it must survive even though it is outside the "keep" window.
        $releases->activate('dev', self::R1);

        $removed = $releases->prune('dev', 1, [self::R3, null]);

        self::assertSame([self::R2], $removed);
        self::assertSame([self::R1, self::R3, self::R4], $releases->all('dev'));
    }

    public function testPruneRemovesReadOnlyDirectories(): void
    {
        $layout = $this->layoutWithReleases(self::R1, self::R2);
        $locked = $layout->releaseDir('dev', self::R1) . '/web/sites/default';
        mkdir($locked, 0755, true);
        file_put_contents($locked . '/settings.php', '<?php');
        chmod($locked . '/settings.php', 0444);
        chmod($locked, 0555);
        $releases = new Releases($layout);
        $releases->activate('dev', self::R2);

        self::assertSame([self::R1], $releases->prune('dev', 1));
        self::assertDirectoryDoesNotExist($layout->releaseDir('dev', self::R1));
    }

    public function testReleaseProblemsAreReported(): void
    {
        $layout = $this->layoutWithReleases(self::R1);
        $releases = new Releases($layout);

        $problems = $releases->problems('dev', self::R1);
        self::assertNotEmpty($problems);
        self::assertStringContainsString('vendor/autoload.php is missing', implode("\n", $problems));
        self::assertStringContainsString('does not exist', $releases->problems('dev', self::R2)[0]);
    }

    public function testLockBlocksASecondHolderAndCanBeReleased(): void
    {
        $file = $this->tempDir() . '/envs/dev/deploy.lock';
        $first = Lock::acquire($file, 0, 'deploy');

        try {
            Lock::acquire($file, 0, 'backup');
            self::fail('Expected the second lock to be refused.');
        } catch (LockException $e) {
            self::assertStringContainsString('Another operation is running', $e->getMessage());
            self::assertStringContainsString('deploy pid', $e->getMessage());
        }

        $first->release();
        $second = Lock::acquire($file, 0, 'backup');
        self::assertSame($file, $second->file);
    }

    public function testStateRecordsDeploymentsAndFindsThePreviousGoodRelease(): void
    {
        $file = $this->tempDir() . '/envs/dev/state.json';
        $state = new State($file);
        $state->addDeployment(['release' => self::R1, 'result' => 'ok']);
        $state->addDeployment(['release' => self::R2, 'result' => 'rolled-back']);
        $state->addDeployment(['release' => self::R3, 'result' => 'ok']);
        $state->set('installed', true)->save();

        $reloaded = new State($file);
        self::assertTrue($reloaded->get('installed'));
        self::assertCount(3, $reloaded->deployments());
        self::assertSame(self::R1, $reloaded->previousSuccessful(self::R3));
        self::assertSame(self::R3, $reloaded->previousSuccessful(self::R4));
        self::assertNull((new State($this->tempDir() . '/none.json'))->previousSuccessful(null));
    }

    public function testShellPassesInputAndEnvironmentAndReportsFailures(): void
    {
        $shell = new Shell();

        $result = $shell->mustRun(['sh', '-c', 'read line; printf "%s-%s" "$line" "$GREETING"'], null, ['GREETING' => 'hi'], "typed\n");
        self::assertSame('typed-hi', $result->output);

        try {
            $shell->mustRun(['sh', '-c', 'echo problem >&2; exit 3']);
            self::fail('Expected a failure.');
        } catch (ShellException $e) {
            self::assertSame(3, $e->result->exitCode);
            self::assertStringContainsString('problem', $e->getMessage());
        }

        self::assertSame(124, $shell->run(['sleep', '5'], null, [], null, 0.3)->exitCode);
    }
}
