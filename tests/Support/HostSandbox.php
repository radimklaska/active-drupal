<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Support;

use ActiveDrupal\Application;
use ActiveDrupal\Host\Layout;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A pretend hosting account in a temporary directory.
 */
final class HostSandbox
{
    public const PROJECT = 'demo';
    public const DOMAIN = 'example.com';

    public readonly Layout $layout;
    public readonly FakeDatabase $database;
    public readonly FakeSmoke $smoke;
    public readonly string $storage;
    public string $lastOutput = '';
    private int $counter = 0;

    /**
     * @param array<string, mixed> $config extra values for active-drupal.yml
     */
    public function __construct(public readonly string $home, private readonly array $config = [])
    {
        $this->layout = new Layout($home . '/active-drupal/' . self::PROJECT);
        $this->storage = $home . '/fake-storage';
        mkdir($this->storage, 0700, true);
        mkdir($home . '/' . self::DOMAIN . '/web', 0755, true);
        file_put_contents($home . '/' . self::DOMAIN . '/web/index.html', 'placeholder');
        $this->database = new FakeDatabase($this->storage);
        $this->smoke = new FakeSmoke();
        // A stand-in for the pinned backup tool: the restic installed on this machine, when there is one.
        mkdir($this->layout->binDir(), 0700, true);
        file_put_contents($this->layout->resticBinary(), "#!/bin/sh\nif [ \"\$1\" = version ]; then echo 'restic " . \ActiveDrupal\Service\HostSetup::RESTIC_VERSION . " test stand-in'; exit 0; fi\nexec restic \"\$@\"\n");
        chmod($this->layout->resticBinary(), 0700);
    }

    public function crontab(): string
    {
        $file = $this->storage . '/crontab';

        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    /**
     * Uploads a pretend release, as the workflow would with rsync.
     *
     * @param list<string> $failingCommands Drush commands that fail in this release
     */
    public function upload(string $env, array $failingCommands = [], ?array $config = null): string
    {
        $this->counter++;
        $release = sprintf('20260101-0000%02d-%07x', $this->counter, 0xabc0000 + $this->counter);
        $directory = $this->layout->releaseDir($env, $release);
        mkdir($directory . '/vendor/bin', 0755, true);
        mkdir($directory . '/web/core/lib', 0755, true);
        mkdir($directory . '/web/sites/default', 0755, true);
        file_put_contents($directory . '/active-drupal.yml', \Symfony\Component\Yaml\Yaml::dump(($config ?? $this->config) + [
            'project' => self::PROJECT,
            'domain' => self::DOMAIN,
            'database' => ['host' => 'db.example.com'],
        ], 6));
        file_put_contents($directory . '/vendor/autoload.php', "<?php\n");
        copy(dirname(__DIR__) . '/fixtures/fake-drush.php', $directory . '/vendor/bin/drush');
        file_put_contents($directory . '/web/index.php', "<?php // active-drupal release handover\n");
        file_put_contents($directory . '/web/core/lib/Drupal.php', "<?php\n");
        file_put_contents($directory . '/web/sites/default/settings.php', "<?php include 'vendor/radimklaska/active-drupal/drupal/settings.php';\n");
        file_put_contents($directory . '/.fake-storage', $this->storage);
        if ($failingCommands !== []) {
            file_put_contents($directory . '/.fake-fail', implode("\n", $failingCommands));
        }

        return $release;
    }

    /**
     * Database settings as the workflow passes them for a new environment.
     *
     * @return array<string, mixed>
     */
    public function newEnvironmentInput(string $env): array
    {
        return ['database' => ['name' => 'demo_' . str_replace('-', '_', $env), 'user' => 'demo_' . str_replace('-', '_', $env), 'password' => 'pw-' . $env]];
    }

    public function context(string $projectDir, ?OutputInterface $output = null): TestContext
    {
        return new TestContext($projectDir, $output ?? new BufferedOutput(), $this->home, $this->database, $this->smoke, $this->storage, $this->layout->projectRoot);
    }

    /**
     * Runs a console command the way the host does: from inside a release.
     *
     * @param array<string, mixed> $input
     */
    public function run(string $projectDir, array $input, string $stdin = ''): int
    {
        $application = new Application();
        $application->setAutoExit(false);
        $application->setCatchExceptions(true);
        $application->setContextFactory(fn (OutputInterface $output): TestContext => $this->context($projectDir, $output));
        $application->setStdin($stdin);
        $output = new BufferedOutput();
        $code = $application->run(new ArrayInput($input), $output);
        $this->lastOutput = $output->fetch();

        return $code;
    }

    /**
     * Deploys an uploaded release with the console command.
     *
     * @param array<string, mixed>|null $settings JSON passed on standard input
     */
    public function deploy(string $env, string $release, ?array $settings = null): int
    {
        $input = ['command' => 'deploy', 'environment' => $env, 'release' => $release];
        if ($settings !== null) {
            $input['--stdin'] = true;
        }

        return $this->run($this->layout->releaseDir($env, $release), $input, $settings === null ? '' : (string) json_encode($settings));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function drushLog(): array
    {
        $file = $this->storage . '/drush.log';

        return is_file($file) ? array_map(static fn (string $line): array => json_decode($line, true), file($file, FILE_IGNORE_NEW_LINES) ?: []) : [];
    }

    /**
     * @return list<string>
     */
    public function drushCommands(): array
    {
        return array_map(static fn (array $entry): string => $entry['env'] . ':' . $entry['command'], $this->drushLog());
    }
}
