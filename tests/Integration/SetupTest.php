<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Integration;

use ActiveDrupal\Application;
use ActiveDrupal\Command\SetupCommand;
use ActiveDrupal\Service\Active24Api;
use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The setup command against a pretended provider, GitHub and SSH host.
 */
final class SetupTest extends TestCase
{
    /** Fingerprint of the key the pretended host presents. */
    private const FINGERPRINT = 'SHA256:ZkAslGjFiUHdGf/WUL8rQvkib4PTvQatUV0OUQSncCA';

    use TempDirTrait {
        tearDown as private removeTempDir;
    }

    /** @var array<string, string|false> */
    private array $environment = [];

    /** @var array<int, list<string>> domains by hosting */
    private array $hostings = [11 => ['other.example'], 22 => []];

    /** @var list<string> */
    private array $changes = [];

    protected function setUp(): void
    {
        foreach (['PATH', 'HOME', 'ACTIVE_DRUPAL_PROJECT_DIR', 'ACTIVE24_API_KEY', 'ACTIVE24_API_SECRET'] as $name) {
            $this->environment[$name] = getenv($name);
        }
        $dir = $this->tempDir();
        foreach (['bin', 'home', 'project', 'secrets'] as $name) {
            mkdir("$dir/$name");
        }
        file_put_contents("$dir/project/active-drupal.yml", "project: my-site\ndomain: example.com\n");
        // gh keeps the secrets as files; the arguments of all programs are logged.
        $this->program('gh', <<<'SH'
            case "$1 $2" in
              "secret list") printf '['; s=; for f in "$D"/secrets/*; do [ -f "$f" ] || continue; printf '%s{"name":"%s"}' "$s" "$(basename "$f")"; s=,; done; printf ']' ;;
              "secret set") cat > "$D/secrets/$3" ;;
              *) exit 1 ;;
            esac
            SH);
        $this->program('ssh', '[ -f "$D/key-allowed" ]');
        $this->program('ssh-keyscan', 'echo "# banner"; echo "[host.example]:2222 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIAABAgMEBQYHCAkKCwwNDg8QERITFBUWFxgZGhscHR4f"');
        $this->program('curl', 'printf "$(cat "$D/status" 2>/dev/null || echo 404)"');
        putenv("PATH=$dir/bin:" . $this->environment['PATH']);
        putenv("HOME=$dir/home");
        putenv("ACTIVE_DRUPAL_PROJECT_DIR=$dir/project");
        putenv('ACTIVE24_API_KEY=the-key');
        putenv('ACTIVE24_API_SECRET=the-secret');
        SetupCommand::$apiFactory = fn (string $key, string $secret): Active24Api => new Active24Api($key, $secret, $this->provider(...));
    }

    protected function tearDown(): void
    {
        SetupCommand::$apiFactory = null;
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

    /**
     * @param list<string> $headers
     *
     * @return array{int, string}
     */
    private function provider(string $method, string $url, array $headers, ?string $body): array
    {
        self::assertStringNotContainsString('the-secret', implode("\n", $headers) . $body);
        $path = (string) parse_url($url, PHP_URL_PATH);
        if ($method === 'POST' && preg_match('#^/v2/service/(\d+)/assign-domain$#', $path, $matches) === 1) {
            $domain = (string) (json_decode((string) $body, true)['domain'] ?? '');
            $this->hostings[(int) $matches[1]][] = $domain;
            $this->changes[] = "$matches[1] $domain";

            return [200, '{"assignmentId":1}'];
        }
        if ($path === '/v1/user/self/hosting') {
            return [200, (string) json_encode(['items' => array_map(static fn (int $id): array => ['id' => $id], array_keys($this->hostings))])];
        }
        if (preg_match('#^/v1/user/self/hosting/(\d+)/vhost$#', $path, $matches) === 1) {
            return [200, (string) json_encode(['items' => array_map(static fn (string $domain): array => ['domain' => $domain], $this->hostings[(int) $matches[1]])])];
        }

        return [404, '{"message":"unknown"}'];
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{int, string}
     */
    private function setUpProject(array $options = ['--yes' => true, '--host-key' => self::FINGERPRINT]): array
    {
        $application = new Application();
        $application->setAutoExit(false);
        $input = new ArrayInput(['command' => 'setup', '--ssh' => 'me@host.example:2222', ...$options]);
        $input->setInteractive(false);
        $output = new BufferedOutput();
        $code = $application->run($input, $output);

        return [$code, $output->fetch()];
    }

    private function secret(string $name): string
    {
        return (string) @file_get_contents($this->tempDir() . '/secrets/' . $name);
    }

    public function testConnectsEverythingAndCanBeRepeated(): void
    {
        touch($this->tempDir() . '/key-allowed');
        [$code, $text] = $this->setUpProject();
        self::assertSame(0, $code, $text);
        self::assertSame(['22 example.com'], $this->changes);
        self::assertSame('22', $this->secret('ACTIVE24_HOSTING_ID'));
        self::assertSame('the-secret', $this->secret('ACTIVE24_API_SECRET'));
        self::assertSame(['host.example', '2222', 'me'], [$this->secret('DEPLOY_SSH_HOST'), $this->secret('DEPLOY_SSH_PORT'), $this->secret('DEPLOY_SSH_USER')]);
        self::assertStringStartsWith('[host.example]:2222 ssh-ed25519 ', $this->secret('DEPLOY_SSH_KNOWN_HOSTS'));
        $key = $this->secret('DEPLOY_SSH_KEY');
        self::assertStringContainsString('BEGIN OPENSSH PRIVATE KEY', $key);
        $auth = $this->secret('PREVIEW_AUTH');
        self::assertMatchesRegularExpression('/^preview:[0-9a-f]{24}$/', $auth);
        self::assertSame(0600, fileperms($this->tempDir() . '/home/.config/active-drupal/my-site/preview-auth.txt') & 0777);

        // The key of the host is trusted by now.
        [$code, $text] = $this->setUpProject(['--yes' => true]);
        self::assertSame(0, $code, $text);
        self::assertSame(['22 example.com'], $this->changes, 'The domain is assigned once.');
        self::assertSame([$key, $auth], [$this->secret('DEPLOY_SSH_KEY'), $this->secret('PREVIEW_AUTH')]);

        // Neither the screen nor the list of processes shows a secret.
        $calls = (string) file_get_contents($this->tempDir() . '/calls');
        foreach (['the-secret', $auth, 'PRIVATE KEY'] as $value) {
            self::assertStringNotContainsString($value, $text . $calls);
        }
    }

    public function testTellsDdevWhereTheHostIsOnce(): void
    {
        touch($this->tempDir() . '/key-allowed');
        mkdir($this->tempDir() . '/project/.ddev');
        $file = $this->tempDir() . '/project/.ddev/active-drupal.local.env';
        [$code, $text] = $this->setUpProject();
        self::assertSame(0, $code, $text);
        $settings = (string) file_get_contents($file);
        self::assertStringContainsString("ACTIVE_DRUPAL_SSH_HOST=host.example\nACTIVE_DRUPAL_SSH_USER=me\nACTIVE_DRUPAL_SSH_PORT=2222\n", $settings);
        self::assertStringContainsString("/home/.ssh/my-site_deploy_rsa'\n", $settings);
        self::assertStringEndsWith("ACTIVE_DRUPAL_PROJECT_ROOT='active-drupal/my-site'\n", $settings);

        file_put_contents($file, 'mine');
        [$code, $text] = $this->setUpProject(['--yes' => true]);
        self::assertSame(0, $code, $text);
        self::assertSame('mine', file_get_contents($file));
    }

    public function testAKeyTheHostDoesNotKnowStopsBeforeAnySecretIsStored(): void
    {
        [$code, $text] = $this->setUpProject();
        self::assertSame(1, $code);
        self::assertStringContainsString('Add this public key', $text);
        self::assertStringContainsString('ssh-rsa ', $text);
        self::assertSame([], glob($this->tempDir() . '/secrets/*'));
    }

    public function testKeepsAnEd25519KeyFromBeforeUntilItIsReplaced(): void
    {
        touch($this->tempDir() . '/key-allowed');
        mkdir($this->tempDir() . '/home/.ssh', 0700);
        $old = $this->tempDir() . '/home/.ssh/my-site_deploy_ed25519';
        exec('ssh-keygen -q -t ed25519 -N "" -f ' . escapeshellarg($old), $output, $code);
        self::assertSame(0, $code);
        [$code, $text] = $this->setUpProject();
        self::assertSame(0, $code, $text);
        self::assertStringContainsString('It is an Ed25519 key', $text);
        self::assertSame(file_get_contents($old), $this->secret('DEPLOY_SSH_KEY'));

        rename($old, $old . '.old');
        [$code, $text] = $this->setUpProject(['--yes' => true]);
        self::assertSame(0, $code, $text);
        self::assertStringNotContainsString('It is an Ed25519 key', $text);
        self::assertSame(file_get_contents($this->tempDir() . '/home/.ssh/my-site_deploy_rsa'), $this->secret('DEPLOY_SSH_KEY'));
    }

    public function testNothingChangesWithoutAgreement(): void
    {
        [$code, $text] = $this->setUpProject([]);
        self::assertSame(1, $code);
        self::assertStringContainsString('--yes', $text);
        self::assertSame([], $this->changes);
    }

    public function testDoesNotGuessTheHosting(): void
    {
        $this->hostings[33] = [];
        [$code, $text] = $this->setUpProject();
        self::assertSame(1, $code);
        self::assertStringContainsString('2 hostings have no domain yet', (string) preg_replace('/\s+/', ' ', $text));
        self::assertSame([], $this->changes);
    }

    public function testExplainsACertificateCloudflareRefuses(): void
    {
        touch($this->tempDir() . '/key-allowed');
        file_put_contents($this->tempDir() . '/status', '526');
        [$code, $text] = $this->setUpProject();
        self::assertSame(0, $code, $text);
        self::assertStringContainsString('error 526', $text);
    }

    public function testAgreeingToEverythingDoesNotTrustAHost(): void
    {
        touch($this->tempDir() . '/key-allowed');
        [$code, $text] = $this->setUpProject(['--yes' => true]);
        self::assertSame(1, $code);
        self::assertStringContainsString(self::FINGERPRINT, $text);

        [$code, $text] = $this->setUpProject(['--yes' => true, '--host-key' => 'SHA256:other']);
        self::assertSame(1, $code);
        self::assertStringContainsString('does not present the key', $text);
        self::assertSame([], glob($this->tempDir() . '/secrets/*'));
    }

    public function testStopsWhenTheHostKeyChanged(): void
    {
        touch($this->tempDir() . '/key-allowed');
        mkdir($this->tempDir() . '/home/.ssh', 0700);
        file_put_contents($this->tempDir() . '/home/.ssh/known_hosts', '[host.example]:2222 ssh-ed25519 ' . base64_encode("\0\0\0\x0bssh-ed25519\0\0\0 " . str_repeat('x', 32)) . "\n");
        [$code, $text] = $this->setUpProject();
        self::assertSame(1, $code);
        self::assertStringContainsString('are not the ones this computer knows', $text);
        self::assertSame([], glob($this->tempDir() . '/secrets/*'));
    }

    public function testANamedKeyCountsForAKnownHostToo(): void
    {
        touch($this->tempDir() . '/key-allowed');
        self::assertSame(0, $this->setUpProject()[0]);
        [$code, $text] = $this->setUpProject(['--yes' => true, '--host-key' => 'SHA256:other']);
        self::assertSame(1, $code);
        self::assertStringContainsString('does not present the key', $text);
    }

    public function testRefusesARevokedKey(): void
    {
        touch($this->tempDir() . '/key-allowed');
        self::assertSame(0, $this->setUpProject()[0]);
        $file = $this->tempDir() . '/home/.ssh/known_hosts';
        file_put_contents($file, '@revoked ' . $this->secret('DEPLOY_SSH_KNOWN_HOSTS'));
        [$code, $text] = $this->setUpProject();
        self::assertSame(1, $code);
        self::assertStringContainsString('marked as revoked', $text);
    }

    #[TestWith(['ssh me@host.example -p2222', '2222'])]
    #[TestWith([' ssh me@host.example -p 2222 ', '2222'])]
    #[TestWith(['ssh -p 2222 me@host.example', '2222'])]
    #[TestWith(['me@host.example:2222', '2222'])]
    #[TestWith(['me@host.example', '22'])]
    public function testTakesTheSshAccessTheWayThePanelShowsIt(string $access, string $port): void
    {
        touch($this->tempDir() . '/key-allowed');
        [$code, $text] = $this->setUpProject(['--yes' => true, '--host-key' => self::FINGERPRINT, '--ssh' => $access]);
        self::assertSame(0, $code, $text);
        self::assertSame(['me', 'host.example', $port], [$this->secret('DEPLOY_SSH_USER'), $this->secret('DEPLOY_SSH_HOST'), $this->secret('DEPLOY_SSH_PORT')]);
    }

    #[TestWith(['ssh me@host.example -p 2222 -o ProxyCommand=x'])]
    #[TestWith(['me@-oProxyCommand=x'])]
    #[TestWith(['host.example'])]
    public function testRefusesAnythingElseAsSshAccess(string $access): void
    {
        [$code, $text] = $this->setUpProject(['--yes' => true, '--ssh' => $access]);
        self::assertSame(1, $code);
        self::assertStringContainsString('has to look like', $text);
    }
}
