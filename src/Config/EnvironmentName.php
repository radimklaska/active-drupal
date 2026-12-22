<?php

declare(strict_types=1);

namespace ActiveDrupal\Config;

/**
 * Validates environment names.
 *
 * Names end up in directory names, host names, database names and shell
 * commands, so the accepted alphabet is deliberately small.
 */
final class EnvironmentName
{
    public const SCRATCH = 'scratch';

    private const PATTERN = '/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/D';
    private const MAX_LENGTH = 24;

    public static function isValid(string $name): bool
    {
        return strlen($name) <= self::MAX_LENGTH && preg_match(self::PATTERN, $name) === 1;
    }

    /**
     * @throws ConfigException when the name is not acceptable
     */
    public static function assertValid(string $name): string
    {
        if (!self::isValid($name)) {
            throw new ConfigException(sprintf(
                'Invalid environment name "%s". Use lower-case letters, digits and single dashes, starting with a letter, at most %d characters.',
                self::printable($name),
                self::MAX_LENGTH
            ));
        }

        return $name;
    }

    /**
     * Returns the pull request number of a preview name such as "pr-12".
     */
    public static function previewNumber(string $name): ?int
    {
        return preg_match('/^pr-([1-9][0-9]{0,8})$/D', $name, $matches) === 1 ? (int) $matches[1] : null;
    }

    private static function printable(string $value): string
    {
        return substr((string) preg_replace('/[^\x20-\x7E]/', '?', $value), 0, 40);
    }
}
