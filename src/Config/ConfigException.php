<?php

declare(strict_types=1);

namespace ActiveDrupal\Config;

/**
 * Thrown when active-drupal.yml is missing, malformed or inconsistent.
 */
final class ConfigException extends \RuntimeException
{
}
