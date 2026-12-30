<?php

declare(strict_types=1);

namespace ActiveDrupal\Drupal;

/**
 * Tells which "dr" commands would empty or replace the database of production.
 *
 * It protects from slips, such as a name mixed up with that of another environment. It is no
 * access control: who may log in to the host may do anything there.
 */
final class ProductionGuard
{
    private const EMPTYING = ['sql:drop', 'sql-drop', 'install', 'quick-start', 'site:install'];

    /** Options of "dr" whose value can be an argument of its own. */
    private const WITH_VALUE = ['--url', '--env', '-e'];

    /**
     * @param list<string> $arguments what follows "dr"
     */
    public static function refusal(array $arguments): ?string
    {
        $command = self::commandName($arguments);
        if ($command === null) {
            return null;
        }
        // "dr" also takes the beginning of a name when only one command fits, such as "sql:dr".
        $pattern = '{^' . implode('[^:]*:', array_map(preg_quote(...), explode(':', $command))) . '[^:]*$}Di';
        foreach (self::EMPTYING as $name) {
            if (preg_match($pattern, $name) === 1) {
                return sprintf('"%s" can empty the database of production, so active-drupal refuses it there. An earlier state comes back with "restore".', $command);
            }
        }

        return null;
    }

    /**
     * @param list<string> $arguments
     */
    private static function commandName(array $arguments): ?string
    {
        $isValue = false;
        foreach ($arguments as $argument) {
            if ($isValue) {
                $isValue = false;
            } elseif (in_array($argument, self::WITH_VALUE, true)) {
                $isValue = true;
            } elseif ($argument !== '' && $argument[0] !== '-') {
                return $argument;
            }
        }

        return null;
    }
}
