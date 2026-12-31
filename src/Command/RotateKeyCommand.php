<?php

declare(strict_types=1);

namespace ActiveDrupal\Command;

use ActiveDrupal\Application;
use ActiveDrupal\Config\ProjectConfig;
use ActiveDrupal\Host\Shell;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Replaces the deploy key: on the host, in the repository secret and on this computer.
 *
 * Runs on the computer that ran "setup". The current key lets the new one in, so nobody needs the
 * SSH password. The old key stays valid until --remove-old, so running deploys do not break and
 * the new key can be tried first. Every step can be repeated after an interruption.
 */
#[AsCommand(name: 'rotate-key', description: 'Replace the SSH deploy key on the host, in the repository secret and on this computer')]
final class RotateKeyCommand extends BaseCommand
{
    // Both read the key, its type and data without the comment, from standard input.
    private const ADD = 'set -e; umask 077; IFS= read -r key; [ -n "$key" ]; f="$HOME/.ssh/authorized_keys"; mkdir -p "$HOME/.ssh"; touch "$f";'
        . ' if ! grep -qF -- "$key" "$f"; then if [ -n "$(tail -c 1 "$f")" ]; then echo >> "$f"; fi; printf "%s\n" "$key active-drupal deploy key" >> "$f"; fi';
    private const REMOVE = 'set -e; umask 077; IFS= read -r key; [ -n "$key" ]; f="$HOME/.ssh/authorized_keys"; [ -f "$f" ] || exit 0;'
        . ' grep -vF -- "$key" "$f" > "$f.active-drupal" || [ $? -eq 1 ]; mv "$f.active-drupal" "$f"';

    protected function configure(): void
    {
        $this
            ->addOption('ssh', null, InputOption::VALUE_REQUIRED, 'SSH access of the hosting, instead of the one in ' . SetupCommand::LOCAL_SETTINGS . ': "ssh user@host -p PORT", or user@host:port')
            ->addOption('remove-old', null, InputOption::VALUE_NONE, 'Second step: remove the old key from the host and from this computer')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Do not ask before changes')
            ->setHelp(<<<'HELP'
                Run it on the computer that ran "setup", in the root of the project. It needs the gh tool, signed in
                as an administrator of the repository, and OpenSSH.

                  <info>%command.full_name%</info>
                  makes a new key, lets it in with the current one, checks that it may log in, and stores it as the
                  repository secret DEPLOY_SSH_KEY. The old key stays valid.

                  <info>%command.full_name% --remove-old</info>
                  removes the old key. Run it after a workflow succeeded with the new one.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $projectDir = Application::projectDir();
        $config = ProjectConfig::load($projectDir . '/' . ProjectConfig::FILE_NAME);
        $shell = new Shell($output);
        $home = rtrim((string) getenv('HOME'), '/');
        $files = $home . '/.ssh/' . $config->project . '_deploy';
        $current = is_file($files . '_rsa') ? $files . '_rsa' : $files . '_ed25519';
        if (!is_file($current)) {
            throw new \RuntimeException("This computer has no deploy key: neither {$files}_rsa nor {$files}_ed25519 exists. Run the command where \"setup\" ran, or run \"setup\" here.");
        }
        [$user, $host, $port] = $this->sshAccess($projectDir, (string) $input->getOption('ssh'));
        $knownHosts = $home . '/.config/active-drupal/' . $config->project . '/known_hosts';
        if (!is_file($knownHosts)) {
            throw new \RuntimeException("$knownHosts is missing, so the host cannot be recognized. Run \"setup\" first.");
        }
        // Without the person's own SSH configuration: a key named there could log in in place of the one that is checked.
        $login = static fn (string $keyFile): array => ['ssh', '-F', 'none', '-i', $keyFile, '-p', $port,
            '-o', 'UserKnownHostsFile=' . $knownHosts, '-o', 'GlobalKnownHostsFile=/dev/null', '-o', 'StrictHostKeyChecking=yes',
            '-o', 'IdentitiesOnly=yes', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=20', "$user@$host"];
        $old = $files . '_old';

        return $input->getOption('remove-old')
            ? $this->removeOld($shell, $login, $current, $old, "$user@$host", $io, $input)
            : $this->rotate($shell, $login, $current, $old, $files . '_rsa', $config->project, $projectDir, "$user@$host", $io, $input);
    }

    /**
     * @param \Closure(string): list<string> $login
     */
    private function rotate(Shell $shell, \Closure $login, string $current, string $old, string $keyFile, string $project, string $projectDir, string $target, SymfonyStyle $io, InputInterface $input): int
    {
        // The same key in both places is a rotation that stopped just before the end.
        if (is_file($old) && file_get_contents($old) !== file_get_contents($current)) {
            throw new \RuntimeException("The key from before the last rotation is still there: $old. Remove it with \"rotate-key --remove-old\" first.");
        }
        if (!$shell->run(['gh', 'secret', 'list', '--json', 'name'], $projectDir, [], null, 60.0)->successful()) {
            throw new \RuntimeException('The gh tool cannot reach the repository of this directory. Sign in with "gh auth login" and check the Git remote.');
        }
        if (!$this->mayLogIn($shell, $login($current))) {
            throw new \RuntimeException("The current deploy key $current may not log in as $target, so it cannot let a new one in.");
        }
        if (!$this->agreed($io, $input, "Replace the deploy key of $project on $target and in the repository secret DEPLOY_SSH_KEY?")) {
            return self::FAILURE;
        }

        $new = $keyFile . '.new';
        if (!is_file($new) || !is_file($new . '.pub')) {
            foreach ([$new, $new . '.pub'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            $shell->mustRun(SetupCommand::makeKey($project, $new));
        }
        $shell->mustRun([...$login($current), 'sh -c ' . escapeshellarg(self::ADD)], null, [], self::publicKey($shell, $new) . "\n", 60.0);
        if (!$this->mayLogIn($shell, $login($new))) {
            throw new \RuntimeException("The host does not accept the new key. Nothing else changed and the current key still works. If the host takes keys only from its panel, add this one there and run the command again:\n\n" . trim((string) file_get_contents($new . '.pub')));
        }
        $io->writeln('The new key may log in.');
        // On standard input, so that the key does not appear in the list of processes.
        $shell->mustRun(['gh', 'secret', 'set', 'DEPLOY_SSH_KEY'], $projectDir, [], (string) file_get_contents($new), 60.0);
        $io->writeln('Stored the repository secret DEPLOY_SSH_KEY.');

        // The current key is copied before it is replaced: at no moment is a key that is in use missing here.
        $public = self::publicKey($shell, $current);
        if (is_file($old)) {
            unlink($old);
        }
        $umask = umask(0077);
        try {
            if (!copy($current, $old) || file_put_contents($old . '.pub', $public . "\n") === false) {
                throw new \RuntimeException("Cannot write $old.");
            }
        } finally {
            umask($umask);
        }
        rename($new . '.pub', $keyFile . '.pub');
        rename($new, $keyFile);
        if ($current !== $keyFile) {
            $this->delete($current);
            $this->pointDdevAt($projectDir, $current, $keyFile, $io);
        }

        $io->success("The deploy key is replaced: $keyFile");
        $io->writeln([
            'The old key still works. Check the new one with a workflow, for example:',
            '',
            '  gh workflow run watchdog.yml',
            '',
            'When it succeeded, and no older run is still going, remove the old key:',
            '',
            '  vendor/bin/active-drupal rotate-key --remove-old',
        ]);

        return self::SUCCESS;
    }

    /**
     * @param \Closure(string): list<string> $login
     */
    private function removeOld(Shell $shell, \Closure $login, string $current, string $old, string $target, SymfonyStyle $io, InputInterface $input): int
    {
        if (!is_file($old)) {
            $io->writeln('There is no old deploy key to remove.');

            return self::SUCCESS;
        }
        $key = self::publicKey($shell, $old);
        if ($key === self::publicKey($shell, $current)) {
            throw new \RuntimeException('The last rotation did not finish. Run "rotate-key" again first.');
        }
        if (!$this->mayLogIn($shell, $login($current))) {
            throw new \RuntimeException("The deploy key $current may not log in as $target, so the old key stays.");
        }
        if (!$this->agreed($io, $input, "Remove the old deploy key from $target and from this computer?")) {
            return self::FAILURE;
        }
        $shell->mustRun([...$login($current), 'sh -c ' . escapeshellarg(self::REMOVE)], null, [], $key . "\n", 60.0);
        if (!$this->mayLogIn($shell, $login($current))) {
            throw new \RuntimeException("The deploy key $current may no longer log in as $target. The old key is still in $old. Check the SSH keys in the hosting panel.");
        }
        $probe = $shell->run([...$login($old), 'true'], null, [], null, 60.0);
        if ($probe->successful()) {
            throw new \RuntimeException("The host still accepts the old key. Remove it from the SSH keys in the hosting panel, then run the command again:\n\n$key");
        }
        if (!str_contains($probe->errorOutput, 'Permission denied')) {
            throw new \RuntimeException('Cannot tell whether the host still accepts the old key. Run the command again. ' . trim($probe->errorOutput));
        }
        $this->delete($old);
        $io->success('The host no longer accepts the old key, and it is deleted here.');

        return self::SUCCESS;
    }

    /**
     * @return array{string, string, string} user, host and port
     */
    private function sshAccess(string $projectDir, string $option): array
    {
        if ($option !== '') {
            return SetupCommand::parseSshAccess($option);
        }
        $file = $projectDir . '/' . SetupCommand::LOCAL_SETTINGS;
        $values = [];
        foreach (is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
            if (preg_match('/^ACTIVE_DRUPAL_SSH_(HOST|USER|PORT)=[\'"]?([^\'"\s]*)[\'"]?\s*$/D', $line, $matches) === 1) {
                $values[$matches[1]] = $matches[2];
            }
        }
        if (($values['HOST'] ?? '') === '' || ($values['USER'] ?? '') === '') {
            throw new \RuntimeException('Name the SSH access of the hosting with --ssh="ssh user@host -p PORT": ' . SetupCommand::LOCAL_SETTINGS . ' does not have it.');
        }

        return SetupCommand::parseSshAccess("$values[USER]@$values[HOST]:" . (($values['PORT'] ?? '') === '' ? '22' : $values['PORT']));
    }

    /**
     * Type and data of a key, without the comment: that is how the host finds it again.
     */
    private static function publicKey(Shell $shell, string $keyFile): string
    {
        $parts = explode(' ', trim($shell->mustRun(['ssh-keygen', '-y', '-P', '', '-f', $keyFile])->output));
        if (count($parts) < 2) {
            throw new \RuntimeException("Cannot read the key $keyFile.");
        }

        return "$parts[0] $parts[1]";
    }

    private function pointDdevAt(string $projectDir, string $from, string $to, SymfonyStyle $io): void
    {
        $file = $projectDir . '/' . SetupCommand::LOCAL_SETTINGS;
        if (!is_file($file)) {
            return;
        }
        $text = (string) file_get_contents($file);
        $pattern = '/^(ACTIVE_DRUPAL_SSH_KEY=)([\'"]?)' . preg_quote($from, '/') . '\2[ \t]*$/m';
        $changed = (string) preg_replace_callback($pattern, static fn (array $m): string => $m[1] . escapeshellarg($to), $text);
        if ($changed !== $text) {
            file_put_contents($file, $changed);
            $io->writeln('Updated ' . SetupCommand::LOCAL_SETTINGS);
        }
    }

    private function delete(string $keyFile): void
    {
        foreach ([$keyFile, $keyFile . '.pub'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * @param list<string> $login
     */
    private function mayLogIn(Shell $shell, array $login): bool
    {
        return $shell->run([...$login, 'true'], null, [], null, 60.0)->successful();
    }
}
