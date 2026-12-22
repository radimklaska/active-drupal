<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Support;

use ActiveDrupal\Host\Shell;
use ActiveDrupal\Host\ShellResult;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs commands for real, except the ones that would touch this machine's
 * scheduled jobs or the network.
 */
final class InterceptingShell extends Shell
{
    public function __construct(OutputInterface $output, private readonly string $storage)
    {
        parent::__construct($output);
    }

    public function run(array $command, ?string $cwd = null, array $env = [], ?string $input = null, ?float $timeout = 3600.0, bool $stream = false): ShellResult
    {
        if ($command[0] === 'crontab') {
            $file = $this->storage . '/crontab';
            switch ($command[1] ?? '') {
                case '-l':
                    return is_file($file) ? new ShellResult(0, (string) file_get_contents($file), '') : new ShellResult(1, '', 'no crontab for test');

                case '-r':
                    @unlink($file);

                    return new ShellResult(0, '', '');

                case '-':
                    file_put_contents($file, (string) $input);

                    return new ShellResult(0, '', '');
            }
        }
        if ($command[0] === 'curl') {
            throw new \LogicException('Tests must not use the network: ' . implode(' ', $command));
        }

        return parent::run($command, $cwd, $env, $input, $timeout, $stream);
    }
}
