<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Integration;

use ActiveDrupal\Application;
use ActiveDrupal\Config\ProjectConfig;
use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class InitTest extends TestCase
{
    use TempDirTrait {
        tearDown as private removeTempDir;
    }

    private string $path = '';

    /** The settings the pretended GitHub repository has; null when gh cannot reach it. */
    private function pretendGitHub(?string $settings, bool $mayChange = true): string
    {
        $directory = $this->tempDir() . '/gh';
        if (!is_dir($directory)) {
            mkdir($directory);
        }
        @unlink($directory . '/settings');
        if ($settings !== null) {
            file_put_contents($directory . '/settings', $settings);
        }
        file_put_contents($directory . '/gh', "#!/bin/sh\ncd " . escapeshellarg($directory) . "\n" . <<<'SH'
            echo "$*" >> calls
            [ -f settings ] || { echo 'gh: Not Found (HTTP 404)' >&2; exit 1; }
            case "$*" in
              *PUT*) [ -f read-only ] && exit 1; sed -i 's/false/true/' settings ;;
              *) cat settings ;;
            esac
            SH);
        chmod($directory . '/gh', 0755);
        $mayChange ? @unlink($directory . '/read-only') : touch($directory . '/read-only');
        putenv('PATH=' . $directory . ':' . $this->path);

        return $directory;
    }

    protected function setUp(): void
    {
        // Tests must not reach GitHub, also where gh is installed and signed in.
        $this->path = (string) getenv('PATH');
        $this->pretendGitHub(null);
    }

    protected function tearDown(): void
    {
        putenv('PATH=' . $this->path);
        putenv('ACTIVE_DRUPAL_PROJECT_DIR');
        $this->removeTempDir();
    }

    /**
     * @param array<string, mixed> $options
     */
    private function init(string $project, array $options = []): string
    {
        putenv('ACTIVE_DRUPAL_PROJECT_DIR=' . $project);
        $application = new Application();
        $application->setAutoExit(false);
        $output = new BufferedOutput();
        $code = $application->run(new ArrayInput(['command' => 'init'] + $options), $output);
        $text = $output->fetch();
        self::assertSame(0, $code, $text);

        return $text;
    }

    public function testAddsTheFilesToAProject(): void
    {
        $project = $this->tempDir() . '/my-site';
        mkdir($project . '/web/sites/default', 0755, true);
        file_put_contents($project . '/web/sites/default/settings.php', "<?php\n\$settings['existing'] = TRUE;\n");

        $output = $this->init($project, ['--project' => 'My Site', '--domain' => 'Example.org']);

        $config = ProjectConfig::load($project . '/active-drupal.yml');
        self::assertSame('my-site', $config->project);
        self::assertSame('example.org', $config->domain);
        self::assertSame('my_site', $config->databasePrefix);
        foreach (['ci', 'deploy', 'notifications', 'operations', 'updates', 'watchdog'] as $workflow) {
            self::assertFileExists($project . '/.github/workflows/' . $workflow . '.yml');
        }
        // A new project gets updates that go live by themselves, and the tests they depend on.
        self::assertSame(['enabled' => true, 'auto_merge' => true, 'major' => true, 'deploy' => ['dev', 'prod']], $config->updates());
        // GitHub reads the branches from the workflow, everything else from the configuration.
        self::assertSame(['prod' => 'main', 'dev' => 'dev'], $config->branches());
        self::assertStringContainsString('branches: [main, dev]', (string) file_get_contents($project . '/.github/workflows/deploy.yml'));
        self::assertFileExists($project . '/tests/playwright/package-lock.json');
        self::assertTrue($config->visual()['enabled']);
        self::assertTrue($config->refreshBeforeDeploy('dev'));
        // The update workflow leaves this name out when it looks for the project's own tests.
        self::assertSame(['.', '..', 'starter.spec.ts'], scandir($project . '/tests/playwright/specs'));
        self::assertStringContainsString('starter.spec.ts does not count', $output);
        self::assertTrue(is_executable($project . '/.ddev/commands/host/pull-sanitized'));
        self::assertTrue(is_executable($project . '/.ddev/commands/host/dr'));
        self::assertTrue(is_executable($project . '/.ddev/commands/host/preview'));
        self::assertStringContainsString('domain="example.org"', (string) file_get_contents($project . '/.ddev/commands/host/preview'));
        self::assertStringContainsString('active-drupal/my-site}', (string) file_get_contents($project . '/.ddev/commands/host/dr'));
        self::assertFileDoesNotExist($project . '/gitignore');
        self::assertStringContainsString("/vendor/\n", (string) file_get_contents($project . '/.gitignore'));
        self::assertStringContainsString('names no configuration directory', $output);
        self::assertStringContainsString('active-drupal/my-site', (string) file_get_contents($project . '/.ddev/commands/host/pull-sanitized'));
        $settings = (string) file_get_contents($project . '/web/sites/default/settings.php');
        self::assertStringContainsString("\$settings['existing'] = TRUE;", $settings);
        self::assertSame(1, substr_count($settings, 'active-drupal/drupal/settings.php'));
        // The appended lines are valid PHP.
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($project . '/web/sites/default/settings.php'), $lines, $code);
        self::assertSame(0, $code);

        // A second run changes nothing that is there.
        file_put_contents($project . '/active-drupal.yml', "project: my-site\ndomain: example.org\n# edited\n");
        $this->init($project, ['--project' => 'other', '--domain' => 'other.example']);
        self::assertStringContainsString('# edited', (string) file_get_contents($project . '/active-drupal.yml'));
        self::assertSame(1, substr_count((string) file_get_contents($project . '/web/sites/default/settings.php'), 'active-drupal/drupal/settings.php'));
    }

    public function testExistingIgnoreFileGetsOnlyTheMissingLines(): void
    {
        $project = $this->tempDir() . '/site';
        mkdir($project . '/web/sites/default', 0755, true);
        file_put_contents($project . '/.gitignore', "/vendor/\nweb/core/\n/notes.txt\n");
        file_put_contents($project . '/web/sites/default/settings.php', "<?php\n\$settings['config_sync_directory'] = '../config/sync';\n");

        $output = $this->init($project, ['--project' => 'site', '--domain' => 'example.org']);

        $ignore = (string) file_get_contents($project . '/.gitignore');
        self::assertStringStartsWith("/vendor/\nweb/core/\n/notes.txt\n", $ignore);
        self::assertSame(1, substr_count($ignore, '/vendor/'));
        self::assertSame(1, substr_count($ignore, 'web/core/'));
        self::assertStringContainsString('/web/sites/*/settings.local.php', $ignore);
        self::assertStringNotContainsString('names no configuration directory', $output);

        // Nothing is added twice.
        $this->init($project, ['--project' => 'site', '--domain' => 'example.org']);
        self::assertSame($ignore, (string) file_get_contents($project . '/.gitignore'));
    }

    public function testNoTemplateKeepsAPlaceholder(): void
    {
        $project = $this->tempDir() . '/site';
        mkdir($project);
        $this->init($project, ['--project' => 'site', '--domain' => 'example.org']);

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($project, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            self::assertStringNotContainsString('__PROJECT__', (string) file_get_contents((string) $file), (string) $file);
            self::assertStringNotContainsString('__DOMAIN__', (string) file_get_contents((string) $file), (string) $file);
        }
    }

    public function testLetsGitHubActionsOpenPullRequests(): void
    {
        $project = $this->tempDir() . '/site';
        mkdir($project);
        $options = ['--project' => 'site', '--domain' => 'example.org'];

        // Without access to the repository, for example before it exists, it says what to do.
        self::assertStringContainsString('could not be turned on from here', $this->init($project, $options));

        // An administrator gets it turned on. The other setting is sent as it was.
        $gh = $this->pretendGitHub('{"default_workflow_permissions":"write","can_approve_pull_request_reviews":false}');
        self::assertStringContainsString('may now create pull requests', $this->init($project, $options));
        self::assertStringContainsString('PUT --field can_approve_pull_request_reviews=true --raw-field default_workflow_permissions=write', (string) file_get_contents($gh . '/calls'));

        // The next run finds it on and changes nothing.
        unlink($gh . '/calls');
        self::assertStringContainsString('GitHub Actions may create pull requests', $this->init($project, $options));
        self::assertStringNotContainsString('PUT', (string) file_get_contents($gh . '/calls'));

        // An organization can refuse the change.
        $this->pretendGitHub('{"default_workflow_permissions":"read","can_approve_pull_request_reviews":false}', false);
        self::assertStringContainsString('could not be turned on from here', $this->init($project, $options));
    }

    public function testLeavesGitHubAloneWhenItIsNotNeeded(): void
    {
        $project = $this->tempDir() . '/site';
        mkdir($project);
        $gh = $this->pretendGitHub('{"default_workflow_permissions":"read","can_approve_pull_request_reviews":false}');

        $this->init($project, ['--project' => 'site', '--domain' => 'example.org', '--no-github' => true]);
        self::assertFileDoesNotExist($gh . '/calls');

        file_put_contents($project . '/active-drupal.yml', "project: site\ndomain: example.org\n");
        $this->init($project, ['--project' => 'site', '--domain' => 'example.org']);
        self::assertFileDoesNotExist($gh . '/calls');
    }
}
