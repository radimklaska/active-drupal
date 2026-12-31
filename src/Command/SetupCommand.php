<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Application;
use ActiveDrupal\Config\ProjectConfig;
use ActiveDrupal\Host\Shell;
use ActiveDrupal\Service\Active24Api;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

/**
 * Connects the project, the hosting account and the GitHub repository.
 *
 * Runs on a developer's computer. Every step looks first at what is there, so the command can
 * be repeated: after an interruption, or when something was missing.
 */
#[AsCommand(name: 'setup', description: 'Connect the hosting account and the GitHub repository: domain, deploy key, repository secrets')]
final class SetupCommand extends BaseCommand
{
    public const LOCAL_SETTINGS = '.ddev/active-drupal.local.env';

    /** @var (\Closure(string, string): Active24Api)|null makes the API client; tests replace it */
    public static ?\Closure $apiFactory = null;

    protected function configure(): void
    {
        $this
            ->addOption('ssh', null, InputOption::VALUE_REQUIRED, 'SSH access of the hosting, as the panel shows it: "ssh user@host -p PORT", or user@host:port')
            ->addOption('host-key', null, InputOption::VALUE_REQUIRED, 'Fingerprint of the SSH host key (SHA256:...), instead of being asked to trust it')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Do not ask before changes; host keys are asked for anyway')
            ->setHelp(<<<'HELP'
                Run it on your computer, in the root of the project, after "init". It needs the gh tool, signed in
                as an administrator of the repository, and OpenSSH.

                It assigns the domain to the hosting, makes a deploy key and lets it in, and stores the repository
                secrets. Repeat it as often as you like: what is done already is left alone.

                The API key of Active24 is asked for, or read from ACTIVE24_API_KEY and ACTIVE24_API_SECRET.
                What has no API you still do in the panel; the command says when and where.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $projectDir = Application::projectDir();
        $config = ProjectConfig::load($projectDir . '/' . ProjectConfig::FILE_NAME);
        $shell = new Shell($output);

        $io->section('GitHub repository');
        $listed = $shell->run(['gh', 'secret', 'list', '--json', 'name'], $projectDir, [], null, 60.0);
        if (!$listed->successful()) {
            throw new \RuntimeException('The gh tool cannot reach the repository of this directory. Sign in with "gh auth login" and check the Git remote. ' . trim($listed->errorOutput));
        }
        $stored = array_column((array) json_decode($listed->output, true), 'name');
        $io->writeln('The repository is reachable.');
        $secrets = [];

        if ($config->adapter === 'active24') {
            $io->section('Active24');
            [$key, $secret] = $this->apiAccess($io, $input);
            $shell->mask($secret);
            $api = self::$apiFactory !== null ? (self::$apiFactory)($key, $secret) : new Active24Api($key, $secret);
            $hosting = $this->hosting($api, $config->domain, $io, $input);
            $secrets += ['ACTIVE24_API_KEY' => $key, 'ACTIVE24_API_SECRET' => $secret, 'ACTIVE24_HOSTING_ID' => (string) $hosting];
        }

        $io->section('SSH');
        [$user, $host, $port] = $this->sshAccess($config, $io, $input);
        $home = rtrim((string) getenv('HOME'), '/');
        $keyFile = $home . '/.ssh/' . $config->project . '_deploy_rsa';
        $oldKeyFile = $home . '/.ssh/' . $config->project . '_deploy_ed25519';
        if (!is_file($keyFile) && is_file($oldKeyFile)) {
            $keyFile = $oldKeyFile;
            $io->writeln("The deploy key exists: $keyFile");
            $io->writeln('It is an Ed25519 key, which NIST disallows after 2027. Replace it with "vendor/bin/active-drupal rotate-key".');
        } elseif (is_file($keyFile)) {
            $io->writeln("The deploy key exists: $keyFile");
        } else {
            if (!is_dir($home . '/.ssh')) {
                mkdir($home . '/.ssh', 0700, true);
            }
            $shell->mustRun(self::makeKey($config->project, $keyFile));
            $io->writeln("Made a deploy key: $keyFile");
        }
        $knownHosts = $this->hostKeys($shell, $host, $port, $home . '/.config/active-drupal/' . $config->project, $io, $input);
        $knownHostsFile = (string) tempnam(sys_get_temp_dir(), 'active-drupal-');
        try {
            file_put_contents($knownHostsFile, $knownHosts);
            $options = ['-o', 'UserKnownHostsFile=' . $knownHostsFile, '-o', 'GlobalKnownHostsFile=/dev/null', '-o', 'StrictHostKeyChecking=yes'];
            $login = ['ssh', '-i', $keyFile, '-p', $port, ...$options, '-o', 'IdentitiesOnly=yes', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=20', "$user@$host"];
            if (!$this->mayLogIn($shell, $login)) {
                $this->letKeyIn($keyFile, ['-p', $port, ...$options, "$user@$host"], $io, $input);
                if (!$this->mayLogIn($shell, $login)) {
                    throw new \RuntimeException(
                        "The host does not accept the deploy key yet. Add this public key to the SSH keys in the hosting panel, then run \"setup\" again:\n\n"
                        . trim((string) file_get_contents($keyFile . '.pub'))
                    );
                }
            }
            $io->writeln('The deploy key may log in.');
            $this->checkTools($shell, $login, $config->hostPhp);
        } finally {
            unlink($knownHostsFile);
        }
        $secrets += [
            'DEPLOY_SSH_HOST' => $host,
            'DEPLOY_SSH_PORT' => $port,
            'DEPLOY_SSH_USER' => $user,
            'DEPLOY_SSH_KEY' => (string) file_get_contents($keyFile),
            'DEPLOY_SSH_KNOWN_HOSTS' => $knownHosts,
        ];

        $io->section('Repository secrets');
        if (!in_array('PREVIEW_AUTH', $stored, true)) {
            $secrets['PREVIEW_AUTH'] = $this->previewAuth($home, $config->project, $io);
        }
        foreach ($secrets as $name => $value) {
            // On standard input, so that no value appears in the list of processes.
            $shell->mustRun(['gh', 'secret', 'set', $name], $projectDir, [], $value, 60.0);
            $io->writeln((in_array($name, $stored, true) ? '  updated  ' : '  stored   ') . $name);
        }

        $io->section('DDEV');
        $this->localAccess($projectDir, $user, $host, $port, $keyFile, $config->hostRoot . '/' . $config->project, $io);

        $io->section('Address');
        $development = $config->developmentEnvironment();
        $name = $development === null ? $config->domain : (string) $config->environment($development)->host;
        $problem = $this->addressProblem($shell, $name);
        if ($problem === null) {
            $io->writeln("https://$name answers.");
        } else {
            $io->warning([$problem, 'A deploy checks this address at the end and fails until it answers. See "Point the domain at the hosting" in https://github.com/radimklaska/active-drupal/wiki/Active24-setup']);
        }
        $io->success('The hosting and the repository are connected. Push the branch of the development site to deploy it.');

        return self::SUCCESS;
    }

    /**
     * @return array{string, string}
     */
    private function apiAccess(SymfonyStyle $io, InputInterface $input): array
    {
        $key = trim((string) getenv('ACTIVE24_API_KEY'));
        $secret = trim((string) getenv('ACTIVE24_API_SECRET'));
        if ($key === '' || $secret === '') {
            if (!$input->isInteractive()) {
                throw new \RuntimeException('Set ACTIVE24_API_KEY and ACTIVE24_API_SECRET.');
            }
            $io->writeln('Generate an API access at https://admin.active24.cz/cs/auth/security-settings ("API authentication").');
            $key = trim((string) $io->askQuestion(new Question('API key')));
            $secret = trim((string) $io->askQuestion((new Question('API secret (not shown)'))->setHidden(true)->setHiddenFallback(false)));
        }
        if (preg_match('/^[A-Za-z0-9_-]+$/D', $key) !== 1 || $secret === '') {
            throw new \RuntimeException('That does not look like an API key and its secret.');
        }

        return [$key, $secret];
    }

    /**
     * The hosting that serves the domain. Assigns the domain when no hosting does.
     */
    private function hosting(Active24Api $api, string $domain, SymfonyStyle $io, InputInterface $input): int
    {
        $hostings = $api->hostings();
        $serving = array_keys(array_filter($hostings, static fn (array $domains): bool => in_array($domain, $domains, true)));
        if (count($serving) === 1) {
            $io->writeln("Hosting $serving[0] serves $domain.");

            return $serving[0];
        }
        if ($serving !== []) {
            throw new \RuntimeException("Several hostings serve $domain. Remove it from all but one in the panel.");
        }
        $empty = array_keys(array_filter($hostings, static fn (array $domains): bool => $domains === []));
        if (count($empty) !== 1) {
            throw new \RuntimeException("No hosting serves $domain, and " . count($empty) . ' hostings have no domain yet. Assign the domain to the right one in the panel (https://admin.active24.cz/cs/services), then run "setup" again.');
        }
        if (!$this->agreed($io, $input, "Assign $domain to hosting $empty[0]?")) {
            throw new \RuntimeException("The domain has to be assigned to the hosting first.");
        }
        $api->assignDomain($empty[0], $domain);
        if (!in_array($domain, $api->hostings()[$empty[0]] ?? [], true)) {
            throw new \RuntimeException("Active24 took the assignment of $domain, but does not list it yet. Run \"setup\" again in a few minutes.");
        }
        $io->writeln("Assigned $domain to hosting $empty[0].");

        return $empty[0];
    }

    /**
     * @return array{string, string, string} user, host and port
     */
    private function sshAccess(ProjectConfig $config, SymfonyStyle $io, InputInterface $input): array
    {
        $value = (string) $input->getOption('ssh');
        if ($value === '') {
            if (!$input->isInteractive()) {
                throw new \RuntimeException('Name the SSH access of the hosting with --ssh="ssh user@host -p PORT".');
            }
            if ($config->adapter === 'active24') {
                $io->writeln([
                    'In the panel, open the hosting, the domain, "Shell console". A deploy needs the premium console, which',
                    'costs extra: the basic one stops after an hour and its port changes. Then copy the SSH details from there.',
                ]);
            }
            $value = trim((string) $io->ask('SSH access, e.g. "ssh user@host -p PORT"'));
        }

        return self::parseSshAccess($value);
    }

    /**
     * RSA, because NIST disallows Ed25519 and P-256 after 2027 and hosts with an older OpenSSH take no post-quantum keys.
     *
     * @return list<string> the command that makes a deploy key
     */
    public static function makeKey(string $project, string $file): array
    {
        return ['ssh-keygen', '-q', '-t', 'rsa', '-b', '4096', '-N', '', '-C', $project . ' deploy key', '-f', $file];
    }

    /**
     * @return array{string, string, string} user, host and port
     */
    public static function parseSshAccess(string $value): array
    {
        // The panel of Active24 shows a command to copy: ssh user@host -p12345
        $pattern = '/^(?:ssh\s+)?(?:-p\s*(?<before>\d{1,5})\s+)?(?<user>[A-Za-z0-9_][A-Za-z0-9_.-]*)@(?<host>[A-Za-z0-9][A-Za-z0-9.-]*)(?::(?<colon>\d{1,5})|\s+-p\s*(?<after>\d{1,5}))?$/D';
        if (preg_match($pattern, trim($value), $matches, PREG_UNMATCHED_AS_NULL) !== 1) {
            throw new \RuntimeException('The SSH access has to look like "ssh user@host -p PORT" or user@host:port.');
        }

        return [(string) $matches['user'], (string) $matches['host'], $matches['before'] ?? $matches['colon'] ?? $matches['after'] ?? '22'];
    }

    /**
     * The keys of the host that are trusted: known from before, named with --host-key, or agreed to.
     *
     * --yes does not cover this. Whoever answers instead of the host would get the SSH password.
     */
    private function hostKeys(Shell $shell, string $host, string $port, string $directory, SymfonyStyle $io, InputInterface $input): string
    {
        $scan = $shell->run(['ssh-keyscan', '-T', '20', '-p', $port, $host], null, [], null, 60.0);
        $presented = self::keyLines($scan->output);
        if ($presented === []) {
            throw new \RuntimeException("No SSH server answers at $host, port $port.");
        }
        ksort($presented);
        $name = $port === '22' ? $host : "[$host]:$port";
        $wanted = (string) $input->getOption('host-key');
        if ($wanted !== '') {
            $presented = array_filter($presented, static fn (string $key): bool => self::fingerprint($key) === $wanted, ARRAY_FILTER_USE_KEY);
            if ($presented === []) {
                throw new \RuntimeException("$name does not present the key named with --host-key.");
            }
        }

        $file = $directory . '/known_hosts';
        $userFile = rtrim((string) getenv('HOME'), '/') . '/.ssh/known_hosts';
        $known = [];
        foreach ([$file, $userFile] as $source) {
            if (is_file($source)) {
                $found = $shell->run(['ssh-keygen', '-F', $name, '-f', $source])->output;
                $known += self::keyLines($found);
                if (array_intersect_key($presented, self::keyLines((string) preg_replace('/^@revoked\s+/m', '', implode("\n", preg_grep('/^@revoked\s/', preg_split('/\R/', $found) ?: []) ?: [])))) !== []) {
                    throw new \RuntimeException("$name presents a key that is marked as revoked in $source.");
                }
            }
        }
        $trusted = array_intersect_key($presented, $known);
        if ($known !== [] && $trusted === []) {
            throw new \RuntimeException("The keys of $name are not the ones this computer knows. Somebody may be answering in place of the host. If the provider changed the keys, remove the old ones from $file and $userFile, then run \"setup\" again.");
        }
        if ($trusted !== []) {
            $io->writeln('The host presents a key this computer already trusts.');
        } elseif ($wanted !== '') {
            $trusted = $presented;
        } else {
            $io->writeln(['The host presents these keys:', ...array_map(static fn (string $key): string => '  ' . strtok($key, ' ') . '  ' . self::fingerprint($key), array_keys($presented))]);
            if (!$input->isInteractive()) {
                throw new \RuntimeException('Compare a fingerprint with the one your provider names, then repeat the command with --host-key=SHA256:...');
            }
            if (!$io->confirm('Trust them? Compare them with the ones your provider names.', false)) {
                throw new \RuntimeException('Without trusted host keys nothing can be deployed.');
            }
            $trusted = $presented;
        }
        $keys = implode("\n", $trusted) . "\n";
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        file_put_contents($file, $keys);

        return $keys;
    }

    /**
     * @return array<string, string> lines of a known_hosts file, by type and key
     */
    private static function keyLines(string $text): array
    {
        $lines = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (preg_match('#^[^\#@\s]\S*\s+(\S+)\s+([A-Za-z0-9+/=]+)#', $line, $matches) === 1) {
                $lines["$matches[1] $matches[2]"] = $line;
            }
        }

        return $lines;
    }

    private static function fingerprint(string $key): string
    {
        return 'SHA256:' . rtrim(base64_encode(hash('sha256', (string) base64_decode(explode(' ', $key)[1]), true)), '=');
    }

    /**
     * @param list<string> $login
     */
    private function mayLogIn(Shell $shell, array $login): bool
    {
        return $shell->run([...$login, 'true'], null, [], null, 60.0)->successful();
    }

    /**
     * Copies the public key to the host. OpenSSH asks for the password itself: this program never sees it.
     *
     * @param list<string> $target
     */
    private function letKeyIn(string $keyFile, array $target, SymfonyStyle $io, InputInterface $input): void
    {
        if (!$input->isInteractive() || !Process::isTtySupported()) {
            return;
        }
        $io->writeln('The host does not know the deploy key yet. Enter the SSH password from the panel to add it:');
        // Without keys: SSH would offer every key of the person first, and hosts hang up after a few
        // of them ("Too many authentication failures"), before they ask for the password.
        $process = new Process(['ssh-copy-id', '-i', $keyFile . '.pub', '-o', 'PubkeyAuthentication=no', ...$target], null, null, null, 300.0);
        $process->setTty(true);
        $process->run();
    }

    /**
     * @param list<string> $login
     */
    private function checkTools(Shell $shell, array $login, string $php): void
    {
        $missing = [];
        foreach ([$php, 'rsync', 'crontab'] as $program) {
            if (!$shell->run([...$login, 'command -v ' . escapeshellarg($program)], null, [], null, 60.0)->successful()) {
                $missing[] = $program;
            }
        }
        if ($missing !== []) {
            throw new \RuntimeException('The host has no command named ' . implode(', ', $missing) . '. The PHP command is "host.php" in ' . ProjectConfig::FILE_NAME . '.');
        }
    }

    /**
     * User and password of the sites that are not public. Kept on this computer too, because GitHub never shows it again.
     */
    private function previewAuth(string $home, string $project, SymfonyStyle $io): string
    {
        $directory = $home . '/.config/active-drupal/' . $project;
        $file = $directory . '/preview-auth.txt';
        if (!is_file($file)) {
            if (!is_dir($directory)) {
                mkdir($directory, 0700, true);
            }
            touch($file);
            chmod($file, 0600);
            file_put_contents($file, 'preview:' . bin2hex(random_bytes(12)));
        }
        $io->writeln("User and password of the development and preview sites: $file");

        return trim((string) file_get_contents($file));
    }

    /**
     * Tells the DDEV commands of the project where the host is. What somebody wrote there stays.
     */
    private function localAccess(string $projectDir, string $user, string $host, string $port, string $keyFile, string $root, SymfonyStyle $io): void
    {
        $file = $projectDir . '/' . self::LOCAL_SETTINGS;
        if (!is_dir(dirname($file))) {
            $io->writeln('The project has no DDEV.');

            return;
        }
        if (is_file($file)) {
            $io->writeln('Kept ' . self::LOCAL_SETTINGS);

            return;
        }
        file_put_contents($file, "# SSH access for \"ddev dr @dev\" and \"ddev pull-sanitized\". Not committed.\n"
            . "ACTIVE_DRUPAL_SSH_HOST=$host\nACTIVE_DRUPAL_SSH_USER=$user\nACTIVE_DRUPAL_SSH_PORT=$port\n"
            . 'ACTIVE_DRUPAL_SSH_KEY=' . escapeshellarg($keyFile) . "\n"
            . 'ACTIVE_DRUPAL_PROJECT_ROOT=' . escapeshellarg($root) . "\n");
        $io->writeln('Wrote ' . self::LOCAL_SETTINGS . '. "ddev dr @dev status" uses it.');
    }

    private function addressProblem(Shell $shell, string $host): ?string
    {
        $answer = $shell->run(['curl', '--silent', '--show-error', '--head', '--max-time', '20', '--output', '/dev/null', '--write-out', '%{http_code}', "https://$host/"], null, [], null, 30.0);
        if (!$answer->successful()) {
            return "https://$host does not answer: " . trim($answer->errorOutput);
        }
        // Cloudflare answers for a hosting it cannot reach (520 to 525) or whose certificate it does not accept (526).
        $status = (int) $answer->output;
        if ($status === 526) {
            return "Cloudflare does not accept the certificate of the hosting for https://$host (error 526). Install a certificate for this name on the hosting, or choose another encryption mode in Cloudflare.";
        }

        return $status >= 520 && $status <= 530 ? "Cloudflare cannot reach the hosting for https://$host (error $status)." : null;
    }
}
