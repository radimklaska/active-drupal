<?php

declare(strict_types=1);

namespace ActiveDrupal\Host;

final class ShellException extends \RuntimeException
{
    public function __construct(string $message, public readonly ShellResult $result)
    {
        parent::__construct($message, $result->exitCode);
    }
}
