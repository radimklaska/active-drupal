<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Scripts;

use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The DDEV command "ddev dr", with stand-ins for ddev, ssh and the PHP of the host.
 */
final class DdevDrTest extends TestCase
{
    use TempDirTrait;

    protected function setUp(): void
    {
        $dir = $this->tempDir();
        mkdir("$dir/bin");
        mkdir("$dir/project/.ddev", 0755, true);
        mkdir("$dir/home/active-drupal/__PROJECT__/envs/dev/current/vendor/bin", 0755, true);
        mkdir("$dir/home/active-drupal/__PROJECT__/bin/path", 0755, true);
        touch("$dir/home/active-drupal/__PROJECT__/envs/dev/current/vendor/bin/active-drupal");
        $report = "#!/bin/sh\necho \"\$(basename \"\$0\")\"\nfor a in \"\$@\"; do printf '[%s]\\n' \"\$a\"; done\n";
        $this->program("$dir/bin/ddev", $report);
        $this->program("$dir/home/active-drupal/__PROJECT__/bin/path/php", $report);
        // Like the real one: the last argument is for the shell on the host.
        $this->program("$dir/bin/ssh", "#!/bin/sh\nfor last; do :; done\necho \"\$*\" > '$dir/ssh-arguments'\ncd '$dir/home' && exec sh -c \"\$last\"\n");
        file_put_contents("$dir/project/.ddev/active-drupal.local.env", "ACTIVE_DRUPAL_SSH_HOST=host.example\nACTIVE_DRUPAL_SSH_USER=me\nACTIVE_DRUPAL_SSH_PORT=2222\nACTIVE_DRUPAL_SSH_KEY=/keys/mine\n");
    }

    private function program(string $file, string $content): void
    {
        file_put_contents($file, $content);
        chmod($file, 0755);
    }

    private function dr(string ...$arguments): Process
    {
        $process = new Process(
            [dirname(__DIR__, 2) . '/templates/project/.ddev/commands/host/dr', ...$arguments],
            null,
            ['PATH' => $this->tempDir() . '/bin:' . getenv('PATH'), 'DDEV_APPROOT' => $this->tempDir() . '/project', 'DDEV_PRIMARY_URL' => 'https://my-site.ddev.site'],
        );
        $process->run();

        return $process;
    }

    public function testRunsHereWithoutAnEnvironment(): void
    {
        $here = "ddev\n[exec]\n[--raw]\n[--]\n[dr]\n[--url=https://my-site.ddev.site]\n[php:eval]\n[print \"a b\";]\n";
        self::assertSame($here, $this->dr('php:eval', 'print "a b";')->getOutput());
        self::assertSame($here, $this->dr('@local', 'php:eval', 'print "a b";')->getOutput());
        self::assertSame("ddev\n[exec]\n[--raw]\n[--]\n[vendor/bin/active-drupal]\n[dr:local]\n[--]\n[site:install]\n[standard]\n", $this->dr('site:install', 'standard')->getOutput());
    }

    public function testRunsOnTheHostAndKeepsArgumentsAsTheyAre(): void
    {
        $tricky = 'print "it\'s $(id) `id` $HOME; a  b";';
        $process = $this->dr('@dev', 'php:eval', $tricky, '');
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame("php\n[active-drupal/__PROJECT__/envs/dev/current/vendor/bin/active-drupal]\n[dr]\n[--attach]\n[dev]\n[--]\n[php:eval]\n[$tricky]\n[]\n", $process->getOutput());
        self::assertStringStartsWith('-p 2222 -i /keys/mine -o IdentitiesOnly=yes me@host.example ', (string) file_get_contents($this->tempDir() . '/ssh-arguments'));
    }

    public function testTellsWhenTheEnvironmentDoesNotExist(): void
    {
        $process = $this->dr('@pr-12', 'status');
        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('no environment "pr-12"', $process->getErrorOutput());
    }

    #[TestWith(['@'])]
    #[TestWith(['@dev;id'])]
    #[TestWith(['@../prod'])]
    public function testRefusesNamesThatWouldReachAShell(string $name): void
    {
        self::assertSame(1, $this->dr($name, 'status')->getExitCode());
        self::assertFileDoesNotExist($this->tempDir() . '/ssh-arguments');
    }
}
