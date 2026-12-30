<?php

declare(strict_types=1);

namespace ActiveDrupal\Host;

use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Runs external programs.
 *
 * Commands are always given as argument lists and never pass through a shell.
 * Secrets must travel in $env or $input, not in arguments: arguments are
 * printed and are visible to other processes.
 */
class Shell
{
    private OutputInterface $output;

    /** @var list<string> values replaced by *** whenever a command line is printed */
    private array $masked = [];

    public function __construct(?OutputInterface $output = null)
    {
        $this->output = $output ?? new NullOutput();
    }

    public function setOutput(OutputInterface $output): void
    {
        $this->output = $output;
    }

    /**
     * Hides a value in printed command lines and error messages.
     */
    public function mask(string $value): void
    {
        if ($value !== '') {
            $this->masked[] = $value;
        }
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env additional environment variables
     */
    public function run(
        array $command,
        ?string $cwd = null,
        array $env = [],
        ?string $input = null,
        ?float $timeout = 3600.0,
        bool $stream = false,
    ): ShellResult {
        $this->output->writeln('<comment>$ ' . $this->describe($command) . '</comment>', OutputInterface::VERBOSITY_VERBOSE);
        if ($cwd !== null) {
            // Some programs take the working directory from this variable
            // and not from the process. Over SSH it still names the home directory.
            $env += ['PWD' => $cwd];
        }
        $process = new Process($command, $cwd, $env === [] ? null : $env, $input, $timeout);
        $callback = null;
        if ($stream) {
            $callback = function (string $type, string $buffer): void {
                foreach (preg_split('/\R/', rtrim($buffer, "\r\n")) ?: [] as $line) {
                    $this->output->writeln('  | ' . str_replace($this->masked, '***', $line), OutputInterface::OUTPUT_RAW);
                }
            };
        }
        try {
            $process->run($callback);
        } catch (ProcessTimedOutException $e) {
            return new ShellResult(124, $process->getOutput(), $process->getErrorOutput() . "\nTimed out after " . (int) $timeout . ' seconds.');
        }

        return new ShellResult((int) $process->getExitCode(), $process->getOutput(), $process->getErrorOutput());
    }

    /**
     * Like run(), but a non-zero exit code raises a ShellException.
     *
     * @param list<string> $command
     * @param array<string, string> $env
     */
    public function mustRun(
        array $command,
        ?string $cwd = null,
        array $env = [],
        ?string $input = null,
        ?float $timeout = 3600.0,
        bool $stream = false,
    ): ShellResult {
        $result = $this->run($command, $cwd, $env, $input, $timeout, $stream);
        if (!$result->successful()) {
            $tail = trim(implode("\n", array_slice(preg_split('/\R/', trim($result->errorOutput . "\n" . $result->output)) ?: [], -15)));
            throw new ShellException(sprintf(
                "Command failed with exit code %d: %s%s",
                $result->exitCode,
                $this->describe($command),
                $tail === '' ? '' : "\n" . str_replace($this->masked, '***', $tail)
            ), $result);
        }

        return $result;
    }

    /**
     * Runs a program on the input, output and terminal of this process.
     *
     * @param list<string> $command
     * @param array<string, string> $env additional environment variables
     *
     * @return int exit code
     */
    public function attach(array $command, string $cwd, array $env = []): int
    {
        $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $cwd, $env + ['PWD' => $cwd] + getenv());
        if ($process === false) {
            throw new \RuntimeException('Cannot start ' . $this->describe($command));
        }

        return proc_close($process);
    }

    /**
     * @param list<string> $command
     */
    private function describe(array $command): string
    {
        $line = implode(' ', array_map(
            static fn (string $argument): string => preg_match('#^[A-Za-z0-9_./:=@%+,-]+$#D', $argument) === 1 ? $argument : escapeshellarg($argument),
            $command
        ));

        return str_replace($this->masked, '***', $line);
    }
}
