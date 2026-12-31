<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Scripts;

use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The DDEV command "ddev preview", with stand-ins for the browser and the gh tool.
 */
final class DdevPreviewTest extends TestCase
{
    use TempDirTrait;

    private const LOGIN = 'me:p@ss "wörd"/%:</script>';

    protected function setUp(): void
    {
        $dir = $this->tempDir();
        mkdir("$dir/bin");
        mkdir("$dir/run");
        mkdir("$dir/project/.ddev", 0755, true);
        mkdir("$dir/home/.config/active-drupal/__PROJECT__", 0700, true);
        file_put_contents("$dir/home/.config/active-drupal/__PROJECT__/preview-auth.txt", self::LOGIN . "\n");
        // Keeps the arguments and what the pages said while they were there.
        $this->program("$dir/bin/my-browser", "#!/bin/sh\nprintf '%s\\n' \"\$@\" > '$dir/arguments'\nshift\ncat \"\$@\" > '$dir/pages'\nstat -c %a \"\$@\" > '$dir/modes'\n");
        $this->program("$dir/bin/gh", "#!/bin/sh\necho 12\necho 7\n");
        file_put_contents("$dir/project/.ddev/active-drupal.local.env", "ACTIVE_DRUPAL_BROWSER=\"my-browser --profile=mine\"\n");
    }

    private function program(string $file, string $content): void
    {
        file_put_contents($file, $content);
        chmod($file, 0755);
    }

    private function preview(string ...$arguments): Process
    {
        $dir = $this->tempDir();
        $process = new Process(
            [dirname(__DIR__, 2) . '/templates/project/.ddev/commands/host/preview', ...$arguments],
            null,
            ['PATH' => "$dir/bin:" . getenv('PATH'), 'HOME' => "$dir/home", 'DDEV_APPROOT' => "$dir/project", 'XDG_RUNTIME_DIR' => "$dir/run", 'ACTIVE_DRUPAL_PREVIEW_WAIT' => '1'],
        );
        $process->run();

        return $process;
    }

    /** @return list<string> the addresses the browser was sent to */
    private function addresses(): array
    {
        preg_match_all('/location\.replace\("([^"]*)"\)/', (string) file_get_contents($this->tempDir() . '/pages'), $matches);

        return $matches[1];
    }

    public function testOpensDevelopmentAndThePreviewsSignedIn(): void
    {
        $process = $this->preview();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame("Opening https://dev.__DOMAIN__\nOpening https://pr-12.__DOMAIN__\nOpening https://pr-7.__DOMAIN__\n", $process->getOutput());
        $login = 'me:' . rawurlencode(substr(self::LOGIN, 3));
        self::assertSame(["https://$login@dev.__DOMAIN__/user", "https://$login@pr-12.__DOMAIN__/user", "https://$login@pr-7.__DOMAIN__/user"], $this->addresses());
    }

    public function testKeepsThePasswordPrivate(): void
    {
        $process = $this->preview('dev');
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $arguments = (string) file_get_contents($this->tempDir() . '/arguments');
        self::assertStringStartsWith("--profile=mine\n", $arguments);
        self::assertStringNotContainsString('p%40ss', $arguments . $process->getOutput());
        self::assertSame("600\n", file_get_contents($this->tempDir() . '/modes'));
        self::assertSame(['.', '..'], scandir($this->tempDir() . '/run'), 'The pages are gone afterwards.');
    }

    public function testOpensOnlyWhatIsNamed(): void
    {
        self::assertSame("Opening https://pr-3.__DOMAIN__\nOpening https://pr-4.__DOMAIN__\n", $this->preview('3', 'pr-4')->getOutput());
        self::assertCount(2, $this->addresses());
    }

    public function testOpensDevelopmentWhenGithubDoesNotAnswer(): void
    {
        $this->program($this->tempDir() . '/bin/gh', "#!/bin/sh\nexit 1\n");
        $process = $this->preview();
        self::assertSame(0, $process->getExitCode());
        self::assertSame("Opening https://dev.__DOMAIN__\n", $process->getOutput());
        self::assertStringContainsString('did not list the pull requests', $process->getErrorOutput());
    }

    #[TestWith(['prod'])]
    #[TestWith(['dev;id'])]
    #[TestWith(['evil.example/dev'])]
    public function testRefusesOtherNames(string $name): void
    {
        self::assertSame(1, $this->preview($name)->getExitCode());
        self::assertFileDoesNotExist($this->tempDir() . '/pages');
    }

    public function testTellsWhereTheLoginBelongs(): void
    {
        unlink($this->tempDir() . '/home/.config/active-drupal/__PROJECT__/preview-auth.txt');
        $process = $this->preview('dev');
        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('PREVIEW_AUTH', $process->getErrorOutput());
    }
}
