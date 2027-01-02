<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Scripts;

use ActiveDrupal\Tests\Support\HostSandbox;
use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The version goes to the release it was made for, and an older toolkit on the host is no failure.
 */
final class RunnerVersionTest extends TestCase
{
    use TempDirTrait;

    private const COMMIT = '0123456789abcdef0123456789abcdef01234567';

    /**
     * @return array{int, string, string} exit code, output, and what was sent to the host
     */
    private function tell(string $version, string $environment = 'prod', string $commands = "release:plan  x\nrelease:version  y\n"): array
    {
        $directory = $this->tempDir() . '/' . bin2hex(random_bytes(3));
        $sandbox = new HostSandbox($directory);
        $project = $sandbox->layout->releaseDir('prod', $sandbox->upload('prod'));
        self::assertSame(0, $sandbox->run($project, ['command' => 'release:plan', 'environment' => 'prod', '--release' => '20260101-100000-1111111', '--commit' => self::COMMIT]), $sandbox->lastOutput);
        file_put_contents($directory . '/plan.json', $sandbox->lastOutput);
        mkdir($directory . '/bin');
        file_put_contents($directory . '/commands', $commands);
        // Writes down the command line, its last argument, and answers "list".
        file_put_contents($directory . '/bin/ssh', "#!/bin/sh\nfor line; do :; done\necho \"\$line\" >> '$directory/sent'\ncase \"\$line\" in *' list '*) cat '$directory/commands' ;; esac\n");
        chmod($directory . '/bin/ssh', 0755);
        touch($directory . '/sent');
        $process = new Process(['bash', dirname(__DIR__, 2) . '/scripts/runner-version.sh', $directory . '/plan.json'], null, [
            'PATH' => $directory . '/bin:' . getenv('PATH'),
            'TMPDIR' => $this->tempDir(),
            'VERSION' => $version,
            'EXPECTED_ENVIRONMENT' => $environment,
            'DEPLOY_SSH_HOST' => 'host.example.com',
            'DEPLOY_SSH_USER' => 'user',
            'DEPLOY_SSH_KEY' => 'key',
            'DEPLOY_SSH_KNOWN_HOSTS' => 'hosts',
        ]);
        $process->run();

        return [(int) $process->getExitCode(), $process->getOutput() . $process->getErrorOutput(), (string) file_get_contents($directory . '/sent')];
    }

    public function testTheHostGetsTheVersion(): void
    {
        [$code, $output, $sent] = $this->tell('v1.4.2');
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('/bin/active-drupal release:version prod 20260101-100000-1111111 v1.4.2', $sent);
    }

    public function testAnOlderToolkitOnTheHostIsNoFailure(): void
    {
        [$code, $output, $sent] = $this->tell('v1.4.2', 'prod', "release:plan  x\n");
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('composer.lock', $output);
        self::assertStringNotContainsString('release:version', $sent);
    }

    public function testUnexpectedValuesNeverReachTheHost(): void
    {
        foreach ([['v1;id', 'prod'], ['', 'prod'], ['v1.4.2', 'dev']] as [$version, $environment]) {
            [$code, , $sent] = $this->tell($version, $environment);
            self::assertNotSame(0, $code);
            self::assertSame('', $sent);
        }
    }
}
