<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Drupal;

use ActiveDrupal\Host\EnvFile;
use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\TestCase;

/**
 * Exercises the settings include and the index.php handover through real HTTP
 * requests, served by PHP's built-in web server.
 */
final class WebRequestTest extends TestCase
{
    use TempDirTrait {
        tearDown as private removeTempDir;
    }

    private const FIRST = '20260101-000001-abc0001';
    private const SECOND = '20260101-000002-abc0002';

    /** @var resource|null */
    private $server = null;
    private string $base = '';
    private string $envDir = '';

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        $this->removeTempDir();
    }

    /**
     * @param array<string, mixed> $env
     */
    private function serve(array $env): void
    {
        $this->envDir = $this->tempDir() . '/active-drupal/demo/envs/' . $env['env'];
        $root = dirname(__DIR__, 2);
        $handover = (string) file_get_contents($root . '/assets/scaffold/index-handover.php');
        // What a release's index.php looks like after scaffolding: the handover block, a line break from Composer,
        // then the application.
        $application = <<<'PHP'
            <?php
            $app_root = __DIR__;
            $site_path = 'sites/default';
            $settings = $databases = $config = [];
            include '%s/drupal/settings.php';
            header('Content-Type: application/json');
            echo json_encode([
                'release' => basename(dirname(__DIR__)),
                'settings' => $settings,
                'databases' => $databases,
                'config' => $config,
                'secret' => getenv('API_TOKEN'),
                'auth_user' => $_SERVER['PHP_AUTH_USER'] ?? null,
                'scheme_header' => $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null,
            ]);
            PHP;
        $application = sprintf($application, $root);
        foreach ([self::FIRST, self::SECOND] as $release) {
            $web = $this->envDir . '/releases/' . $release . '/web';
            mkdir($web . '/core', 0755, true);
            file_put_contents($web . '/index.php', $handover . "\n" . $application);
            // Drupal's application root is the web directory, whichever script answers.
            file_put_contents($web . '/core/install.php', str_replace('$app_root = __DIR__;', '$app_root = dirname(__DIR__);', $application));
        }
        EnvFile::write($this->envDir . '/env.php', $env);
        symlink('releases/' . self::FIRST, $this->envDir . '/current');

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $this->base = 'http://127.0.0.1:' . $port;
        $this->server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $this->envDir . '/current/web'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes
        );
        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
            if (is_resource($socket)) {
                fclose($socket);

                return;
            }
            usleep(50_000);
        }
        self::fail('The test web server did not start.');
    }

    /**
     * @param list<string> $headers
     *
     * @return array{status: int, body: string, headers: list<string>}
     */
    private function get(string $path, array $headers = []): array
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'header' => implode("\r\n", $headers), 'timeout' => 10]]);
        $body = (string) file_get_contents($this->base . $path, false, $context);
        $responseHeaders = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        preg_match('#^HTTP/\S+ (\d{3})#', $responseHeaders[0] ?? '', $matches);

        return ['status' => (int) ($matches[1] ?? 0), 'body' => $body, 'headers' => $responseHeaders];
    }

    public function testNothingIsSentBeforeTheResponse(): void
    {
        $this->serve(['protect' => null] + $this->environment('prod', 'production'));

        self::assertStringStartsWith('{', $this->get('/index.php')['body']);
    }

    /**
     * @return array<string, mixed>
     */
    private function environment(string $name, string $type): array
    {
        return [
            'project' => 'demo',
            'env' => $name,
            'type' => $type,
            'url' => 'https://' . $name . '.example.com',
            'hosts' => [$name . '.example.com'],
            'production_url' => 'https://example.com',
            'database' => ['host' => 'db.example.com', 'port' => 3306, 'name' => 'demo_' . $name, 'user' => 'demo_' . $name, 'password' => 'database-password'],
            'hash_salt' => str_repeat('s', 64),
            'protect' => ['user' => 'visitor', 'password' => 'open sesame'],
            'secrets' => ['API_TOKEN' => 'token-value', 'bad name' => 'ignored'],
            'reverse_proxy' => true,
        ];
    }

    private static function basic(string $user, string $password): string
    {
        return 'Authorization: Basic ' . base64_encode($user . ':' . $password);
    }

    public function testTheOtherSpellingOfTheHostNameIsSentToTheRightOne(): void
    {
        $this->serve(['hosts' => ['example.com'], 'url' => 'https://example.com'] + $this->environment('prod', 'production'));

        $www = $this->get('/about?page=2', ['Host: www.example.com']);
        self::assertSame(301, $www['status']);
        self::assertNotEmpty(preg_grep('#^Location: https://example\.com/about\?page=2$#i', $www['headers']), implode("\n", $www['headers']));
        self::assertSame('', $www['body']);

        // A path that would leave the site is not passed on.
        // (No dot in it: PHP's built-in server takes a path with a dot for a file and never asks the site.)
        $away = $this->get('//elsewhere/', ['Host: WWW.example.com:443']);
        self::assertNotEmpty(preg_grep('#^Location: https://example\.com/$#i', $away['headers']), implode("\n", $away['headers']));

        // The name the environment is known by is served, and unknown names are left to Drupal.
        self::assertSame(200, $this->get('/', ['Host: example.com'])['status']);
        $unknown = $this->get('/', ['Host: www.other.example.org']);
        self::assertSame(200, $unknown['status']);
        self::assertEmpty(preg_grep('#^Location:#i', $unknown['headers']));
    }

    public function testTheSiteKnowsItsVersion(): void
    {
        $this->serve($this->environment('prod', 'production'));
        $version = fn (): mixed => json_decode($this->get('/', ['Host: example.com'])['body'], true)['settings']['active_drupal']['version'];

        self::assertNull($version());
        file_put_contents($this->envDir . '/releases/' . self::FIRST . '/.release.json', '{"release": "x", "version": "v1.4.2"}');
        self::assertSame('v1.4.2', $version());
        file_put_contents($this->envDir . '/releases/' . self::FIRST . '/.release.json', 'broken');
        self::assertNull($version());
    }

    public function testASiteKnownWithWwwGetsVisitorsOfTheBareName(): void
    {
        $this->serve(['hosts' => ['www.example.com'], 'url' => 'https://www.example.com'] + $this->environment('prod', 'production'));

        $bare = $this->get('/x', ['Host: example.com']);
        self::assertSame(301, $bare['status']);
        self::assertNotEmpty(preg_grep('#^Location: https://www\.example\.com/x$#i', $bare['headers']), implode("\n", $bare['headers']));
    }

    public function testEnvironmentThatIsNotProductionAsksForItsCredentials(): void
    {
        $this->serve($this->environment('dev', 'development'));

        $anonymous = $this->get('/');
        self::assertSame(401, $anonymous['status']);
        self::assertStringNotContainsString('database-password', $anonymous['body']);
        self::assertNotEmpty(preg_grep('/^WWW-Authenticate: Basic/i', $anonymous['headers']));
        self::assertNotEmpty(preg_grep('/^X-Robots-Tag: noindex/i', $anonymous['headers']));

        self::assertSame(401, $this->get('/', [self::basic('visitor', 'wrong')])['status']);
        self::assertSame(401, $this->get('/', [self::basic('other', 'open sesame')])['status']);
        self::assertSame(401, $this->get('/', [self::basic('', '')])['status']);
        self::assertSame(401, $this->get('/core/install.php')['status']);

        $allowed = $this->get('/', [self::basic('visitor', 'open sesame'), 'X-Forwarded-Proto: https']);
        self::assertSame(200, $allowed['status']);
        $page = json_decode($allowed['body'], true);
        // The environment's credentials are not passed on to Drupal as a login attempt.
        self::assertNull($page['auth_user']);

        self::assertSame('demo_dev', $page['databases']['default']['default']['database']);
        self::assertSame('database-password', $page['databases']['default']['default']['password']);
        self::assertSame('utf8mb4', $page['databases']['default']['default']['charset']);
        self::assertSame(str_repeat('s', 64), $page['settings']['hash_salt']);
        self::assertSame(['^dev\.example\.com$'], $page['settings']['trusted_host_patterns']);
        self::assertSame($this->envDir . '/files/private', $page['settings']['file_private_path']);
        self::assertSame($this->envDir . '/tmp', $page['settings']['file_temp_path']);
        self::assertSame(self::FIRST, $page['settings']['deployment_identifier']);
        self::assertTrue($page['settings']['skip_permissions_hardening']);
        self::assertFalse($page['settings']['update_free_access']);
        self::assertTrue($page['settings']['reverse_proxy']);
        self::assertSame(10, $page['settings']['reverse_proxy_trusted_headers']);
        self::assertArrayNotHasKey('config_readonly', $page['settings']);
        self::assertSame(['environment' => 'dev', 'type' => 'development', 'release' => self::FIRST, 'version' => null, 'url' => 'https://dev.example.com'], $page['settings']['active_drupal']);
        self::assertTrue($page['config']['config_split.config_split.nonprod']['status']);
        self::assertFalse($page['config']['config_split.config_split.prod']['status']);
        self::assertSame('https://example.com', $page['config']['stage_file_proxy.settings']['origin']);
        self::assertSame('test_mail_collector', $page['config']['system.mail']['interface']['default']);
        self::assertSame('hide', $page['config']['system.logging']['error_level']);
        self::assertSame('dev', $page['config']['environment_indicator.indicator']['name']);
        self::assertSame('token-value', $page['secret']);
    }

    public function testProductionIsPublicAndReadOnlyForConfiguration(): void
    {
        $env = $this->environment('prod', 'production');
        unset($env['protect']);
        $this->serve($env);

        $response = $this->get('/');
        self::assertSame(200, $response['status']);
        self::assertEmpty(preg_grep('/^X-Robots-Tag/i', $response['headers']));
        $page = json_decode($response['body'], true);
        self::assertTrue($page['settings']['config_readonly']);
        self::assertTrue($page['config']['config_split.config_split.prod']['status']);
        self::assertFalse($page['config']['config_split.config_split.nonprod']['status']);
        self::assertArrayNotHasKey('system.mail', $page['config']);
        self::assertArrayNotHasKey('stage_file_proxy.settings', $page['config']);
    }

    public function testWebInstallerIsDisabled(): void
    {
        $env = $this->environment('prod', 'production');
        unset($env['protect']);
        $this->serve($env);

        $response = $this->get('/core/install.php');
        self::assertSame(403, $response['status']);
        self::assertStringNotContainsString('database-password', $response['body']);
        self::assertSame(403, $this->get('/core/install.php?langcode=en&profile=standard')['status']);
    }

    public function testMaintenanceMarkerClosesTheSite(): void
    {
        $env = $this->environment('prod', 'production');
        unset($env['protect']);
        $this->serve($env);
        file_put_contents($this->envDir . '/maintenance', "restore in progress\n");

        $closed = $this->get('/');
        self::assertSame(503, $closed['status']);
        self::assertNotEmpty(preg_grep('/^Retry-After: 120/i', $closed['headers']));
        self::assertStringNotContainsString('database-password', $closed['body']);
        self::assertSame(503, $this->get('/core/install.php')['status']);

        unlink($this->envDir . '/maintenance');
        self::assertSame(200, $this->get('/')['status']);
    }

    public function testRequestsFollowTheLiveReleaseRightAfterASwitch(): void
    {
        $env = $this->environment('prod', 'production');
        unset($env['protect']);
        $this->serve($env);
        self::assertSame(self::FIRST, json_decode($this->get('/')['body'], true)['release']);

        // The web server keeps the path it resolved at start, as PHP workers on a real host do for a while.
        symlink('releases/' . self::SECOND, $this->envDir . '/current.new');
        rename($this->envDir . '/current.new', $this->envDir . '/current');

        $page = json_decode($this->get('/')['body'], true);
        self::assertSame(self::SECOND, $page['release']);
        self::assertSame(self::SECOND, $page['settings']['deployment_identifier']);

        // A link that points at something odd is not followed.
        unlink($this->envDir . '/current');
        symlink('/etc', $this->envDir . '/current');
        self::assertSame(200, $this->get('/')['status']);
    }

    public function testNothingHappensOutsideADeployedRelease(): void
    {
        $directory = $this->tempDir() . '/project/web';
        mkdir($directory, 0755, true);
        $app_root = $directory;
        $settings = ['existing' => true];
        $databases = $config = [];
        include dirname(__DIR__, 2) . '/drupal/settings.php';

        self::assertSame(['existing' => true], $settings);
        self::assertSame([], $databases);
    }
}
