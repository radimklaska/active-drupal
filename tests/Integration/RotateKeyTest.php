<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Integration;

use ActiveDrupal\Application;
use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The rotate-key command against a pretended GitHub and a host that really looks into authorized_keys.
 */
final class RotateKeyTest extends TestCase
{
    use TempDirTrait {
        tearDown as private removeTempDir;
    }

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        foreach (['PATH', 'HOME', 'ACTIVE_DRUPAL_PROJECT_DIR'] as $name) {
            $this->environment[$name] = getenv($name);
        }
        $dir = $this->tempDir();
        foreach (['bin', 'secrets', 'project/.ddev', 'home/.ssh', 'home/.config/active-drupal/my-site', 'host/.ssh'] as $name) {
            mkdir("$dir/$name", 0700, true);
        }
        file_put_contents("$dir/project/active-drupal.yml", "project: my-site\ndomain: example.com\n");
        file_put_contents("$dir/home/.config/active-drupal/my-site/known_hosts", "[host.example]:2222 ssh-rsa AAAA\n");
        exec('ssh-keygen -q -t ed25519 -N "" -C "the first" -f ' . escapeshellarg($this->key('ed25519')), $output, $code);
        self::assertSame(0, $code);
        // Another key, without a line end: an added key must not end up on the same line.
        file_put_contents("$dir/host/.ssh/authorized_keys", file_get_contents($this->key('ed25519') . '.pub') . 'ssh-rsa AAAAother somebody');
        file_put_contents("$dir/project/.ddev/active-drupal.local.env", "ACTIVE_DRUPAL_SSH_HOST=host.example\nACTIVE_DRUPAL_SSH_USER=me\nACTIVE_DRUPAL_SSH_PORT=2222\nACTIVE_DRUPAL_SSH_KEY='" . $this->key('ed25519') . "'\nACTIVE_DRUPAL_PROJECT_ROOT='active-drupal/my-site'\n");

        $this->program('gh', <<<'SH'
            case "$1 $2" in
              "secret list") printf '[]' ;;
              "secret set") [ ! -f "$D/no-secrets" ] || exit 1; cat > "$D/secrets/$3" ;;
              *) exit 1 ;;
            esac
            SH);
        // Lets in who has a listed key and runs the command in the home directory of the host.
        $this->program('ssh', <<<'SH'
            while [ $# -gt 0 ]; do case "$1" in
              -i) key="$2"; shift 2 ;;
              -[Fpo]) shift 2 ;;
              *) target="$1"; shift; break ;;
            esac; done
            [ "$target" = me@host.example ] || exit 255
            [ ! -f "$D/down" ] || { echo "Connection refused" >&2; exit 255; }
            data=$(ssh-keygen -y -P '' -f "$key" | cut -d ' ' -f 2)
            grep -qF "$data" "$D/host/.ssh/authorized_keys" "$D/panel" 2>/dev/null || { echo "me@host.example: Permission denied (publickey)." >&2; exit 255; }
            [ "$1" = true ] || [ ! -f "$D/panel-only" ] || exit 0
            HOME="$D/host" exec sh -c "$*"
            SH);
        putenv("PATH=$dir/bin:" . $this->environment['PATH']);
        putenv("HOME=$dir/home");
        putenv("ACTIVE_DRUPAL_PROJECT_DIR=$dir/project");
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : "$name=$value");
        }
        $this->removeTempDir();
    }

    private function program(string $name, string $script): void
    {
        $dir = $this->tempDir();
        file_put_contents("$dir/bin/$name", "#!/bin/sh\nD=" . escapeshellarg($dir) . "\necho \"$name \$*\" >> \"\$D/calls\"\n$script\n");
        chmod("$dir/bin/$name", 0755);
    }

    private function key(string $suffix): string
    {
        return $this->tempDir() . '/home/.ssh/my-site_deploy_' . $suffix;
    }

    private function read(string $path): string
    {
        return (string) @file_get_contents($this->tempDir() . '/' . $path);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{int, string}
     */
    private function rotate(array $options = ['--yes' => true]): array
    {
        $application = new Application();
        $application->setAutoExit(false);
        $input = new ArrayInput(['command' => 'rotate-key', ...$options]);
        $input->setInteractive(false);
        $output = new BufferedOutput();
        $code = $application->run($input, $output);

        return [$code, (string) preg_replace('/\s+/', ' ', $output->fetch())];
    }

    public function testReplacesTheKeyInTwoSteps(): void
    {
        $first = (string) file_get_contents($this->key('ed25519'));
        $firstPublic = explode(' ', (string) file_get_contents($this->key('ed25519') . '.pub'))[1];
        [$code, $text] = $this->rotate();
        self::assertSame(0, $code, $text);

        $private = (string) file_get_contents($this->key('rsa'));
        self::assertSame($private, $this->read('secrets/DEPLOY_SSH_KEY'));
        self::assertStringStartsWith('ssh-rsa ', (string) file_get_contents($this->key('rsa') . '.pub'));
        self::assertSame(0600, fileperms($this->key('rsa')) & 0777);
        self::assertSame(0600, fileperms($this->key('old')) & 0777);
        self::assertSame($first, file_get_contents($this->key('old')));
        self::assertFileDoesNotExist($this->key('ed25519'));
        self::assertFileDoesNotExist($this->key('rsa.new'));
        $lines = explode("\n", trim($this->read('host/.ssh/authorized_keys')));
        self::assertCount(3, $lines, 'The old key still works.');
        self::assertSame('ssh-rsa AAAAother somebody', $lines[1]);
        $settings = $this->read('project/.ddev/active-drupal.local.env');
        self::assertStringContainsString("ACTIVE_DRUPAL_SSH_KEY='" . $this->key('rsa') . "'\nACTIVE_DRUPAL_PROJECT_ROOT='active-drupal/my-site'\n", $settings);

        [$code, $text] = $this->rotate();
        self::assertSame(1, $code);
        self::assertStringContainsString('--remove-old', $text);

        [$code, $text] = $this->rotate(['--remove-old' => true, '--yes' => true]);
        self::assertSame(0, $code, $text);
        $keys = $this->read('host/.ssh/authorized_keys');
        self::assertStringNotContainsString($firstPublic, $keys);
        self::assertStringContainsString("ssh-rsa AAAAother somebody\n", $keys);
        self::assertSame(2, substr_count($keys, "\n"));
        self::assertFileDoesNotExist($this->key('old'));
        self::assertFileDoesNotExist($this->key('old') . '.pub');

        [$code, $text] = $this->rotate(['--remove-old' => true, '--yes' => true]);
        self::assertSame(0, $code, $text);
        self::assertStringContainsString('no old deploy key', $text);

        // An RSA key is replaced the same way.
        [$code, $text] = $this->rotate();
        self::assertSame(0, $code, $text);
        self::assertSame($private, file_get_contents($this->key('old')));
        self::assertNotSame($private, file_get_contents($this->key('rsa')));
        self::assertSame(file_get_contents($this->key('rsa')), $this->read('secrets/DEPLOY_SSH_KEY'));

        // Neither the screen nor the list of processes shows a private key.
        self::assertStringNotContainsString('PRIVATE KEY', $text . $this->read('calls'));
    }

    public function testContinuesAfterGitHubFailed(): void
    {
        touch($this->tempDir() . '/no-secrets');
        [$code] = $this->rotate();
        self::assertSame(1, $code);
        self::assertFileExists($this->key('ed25519'));
        $new = file_get_contents($this->key('rsa.new'));

        unlink($this->tempDir() . '/no-secrets');
        // As if it had also stopped after the copy of the current key.
        copy($this->key('ed25519'), $this->key('old'));
        chmod($this->key('old'), 0600);
        [$code, $text] = $this->rotate(['--remove-old' => true, '--yes' => true]);
        self::assertSame(1, $code);
        self::assertStringContainsString('did not finish', $text);

        [$code, $text] = $this->rotate();
        self::assertSame(0, $code, $text);
        self::assertSame($new, file_get_contents($this->key('rsa')));
        self::assertSame(3, substr_count($this->read('host/.ssh/authorized_keys'), "\n"), 'The new key is added once.');
    }

    public function testAHostThatTakesKeysOnlyFromThePanelChangesNothingElse(): void
    {
        touch($this->tempDir() . '/panel-only');
        [$code, $text] = $this->rotate();
        self::assertSame(1, $code);
        self::assertStringContainsString('does not accept the new key', $text);
        self::assertStringContainsString('ssh-rsa ', $text);
        self::assertSame('', $this->read('secrets/DEPLOY_SSH_KEY'));
        self::assertFileExists($this->key('ed25519'));
    }

    public function testKeepsTheOldKeyWhileTheHostAcceptsIt(): void
    {
        copy($this->key('ed25519') . '.pub', $this->tempDir() . '/panel');
        self::assertSame(0, $this->rotate()[0]);
        [$code, $text] = $this->rotate(['--remove-old' => true, '--yes' => true]);
        self::assertSame(1, $code);
        self::assertStringContainsString('still accepts the old key', $text);
        self::assertFileExists($this->key('old'));
    }

    #[TestWith([[]])]
    #[TestWith([['--remove-old' => true]])]
    public function testAnUnreachableHostChangesNothing(array $options): void
    {
        if ($options !== []) {
            self::assertSame(0, $this->rotate()[0]);
        }
        $keys = $this->read('host/.ssh/authorized_keys');
        $files = glob($this->tempDir() . '/home/.ssh/*');
        touch($this->tempDir() . '/down');
        [$code, $text] = $this->rotate(['--yes' => true, ...$options]);
        self::assertSame(1, $code);
        self::assertStringContainsString('may not log in', $text);
        self::assertSame([$keys, $files], [$this->read('host/.ssh/authorized_keys'), glob($this->tempDir() . '/home/.ssh/*')]);
    }

    public function testAsksFirst(): void
    {
        [$code, $text] = $this->rotate([]);
        self::assertSame(1, $code);
        self::assertStringContainsString('--yes', $text);
        self::assertFileDoesNotExist($this->key('rsa.new'));
    }

    public function testNeedsAKeyAndAnAddress(): void
    {
        unlink($this->tempDir() . '/project/.ddev/active-drupal.local.env');
        [$code, $text] = $this->rotate();
        self::assertSame(1, $code);
        self::assertStringContainsString('--ssh', $text);
        self::assertSame(0, $this->rotate(['--yes' => true, '--ssh' => 'ssh me@host.example -p2222'])[0]);

        array_map(unlink(...), glob($this->tempDir() . '/home/.ssh/*') ?: []);
        [$code, $text] = $this->rotate();
        self::assertSame(1, $code);
        self::assertStringContainsString('has no deploy key', $text);
    }
}
