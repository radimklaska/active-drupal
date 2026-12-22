<?php

declare(strict_types=1);

namespace ActiveDrupal;

use Symfony\Component\Console\Application as ConsoleApplication;

/**
 * The active-drupal command line application.
 */
final class Application extends ConsoleApplication
{
    public const VERSION = '0.1.0-dev';

    public function __construct()
    {
        parent::__construct('active-drupal', self::VERSION);
    }
}
