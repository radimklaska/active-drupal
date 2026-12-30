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
     * @param list<string> $failingCommands commands that fail in this release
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
        mkdir($directory . '/vendor/drush/drush', 0755, true);
        file_put_contents($directory . '/vendor/autoload_runtime.php', "<?php\n");
        copy(dirname(__DIR__) . '/fixtures/fake-dr.php', $directory . '/vendor/bin/dr');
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
     * Does what the deploy workflow does before a deploy: asks which databases are
     * missing, "creates" them and registers their credentials.
     *
     * @return list<string> names of the databases registered
     */
    public function provision(string $env, string $projectDir): array
    {
        $this->run($projectDir, ['command' => 'env:preflight', 'environment' => $env]);
        $answer = json_decode($this->lastOutput, true);
        $registered = [];
        foreach ([$answer['database'] ?? null, $answer['scratch_database'] ?? null] as $name) {
            if (is_string($name) && ($answer['allowed'] ?? false)) {
                // Credentials first, the database second, confirmation last.
                if (!in_array($name, $answer['pending'] ?? [], true)) {
                    $this->run($projectDir, ['command' => 'database:register', '--pending' => true], (string) json_encode(['name' => $name, 'user' => $name, 'password' => 'pw-' . $name]));
                }
                $this->run($projectDir, ['command' => 'database:confirm', 'name' => $name]);
                $registered[] = $name;
            }
        }

        return $registered;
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
     * Deploys an uploaded release the way the workflow does.
     *
     * @param array<string, mixed>|null $settings JSON passed on standard input
     * @param bool $provision whether missing databases are created first
     */
    public function deploy(string $env, string $release, ?array $settings = null, bool $provision = true): int
    {
        $directory = $this->layout->releaseDir($env, $release);
        if ($provision) {
            $this->provision($env, $directory);
        }
        $input = ['command' => 'deploy', 'environment' => $env, 'release' => $release];
        if ($settings !== null) {
            $input['--stdin'] = true;
        }

        return $this->run($directory, $input, $settings === null ? '' : (string) json_encode($settings));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function drLog(): array
    {
        $file = $this->storage . '/dr.log';

        return is_file($file) ? array_map(static fn (string $line): array => json_decode($line, true), file($file, FILE_IGNORE_NEW_LINES) ?: []) : [];
    }

    /**
     * @return list<string>
     */
    public function drCommands(): array
    {
        return array_map(static fn (array $entry): string => $entry['env'] . ':' . $entry['command'], $this->drLog());
    }
}
