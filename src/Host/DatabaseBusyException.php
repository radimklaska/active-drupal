<?php

declare(strict_types=1);

namespace ActiveDrupal\Host;

/**
 * Somebody else is setting this database up right now. Trying again later is the remedy.
 */
final class DatabaseBusyException extends \RuntimeException
{
    /** Exit code of commands that stop for this reason ("temporary failure" in sysexits.h). */
    public const EXIT_CODE = 75;
}
