<?php

declare(strict_types=1);

namespace ActiveDrupal\Host;

/**
 * Closes an environment to visitors while its database is being replaced.
 *
 * The marker is a file in the environment's directory. The Drupal settings
 * include answers every web request with "503 Service Unavailable" while it
 * exists, so nobody reaches a site whose database is empty or half loaded.
 */
final class Maintenance
{
    public function __construct(private readonly Layout $layout)
    {
    }

    /**
     * Closes the environment unless it is closed already.
     *
     * @return bool true when this call closed it. Only then may the caller reopen it:
     *              a closure that was there before, for example one made by hand, stays.
     */
    public function enable(string $env, string $reason): bool
    {
        $file = $this->layout->maintenanceFile($env);
        clearstatcache(true, $file);
        // "x" creates the file and fails when it exists, so two operations cannot both own the closure.
        $handle = @fopen($file, 'x');
        if ($handle === false) {
            if (is_file($file)) {
                return false;
            }
            throw new \RuntimeException(sprintf('Cannot close "%s" for maintenance (%s is not writable).', $env, $file));
        }
        fwrite($handle, $reason . "\n" . gmdate('Y-m-d\TH:i:s\Z') . "\n");
        fclose($handle);
        clearstatcache(true, $file);

        return true;
    }

    /**
     * Reopens the environment. Operations call this only for a closure they made themselves.
     */
    public function disable(string $env): void
    {
        $file = $this->layout->maintenanceFile($env);
        clearstatcache(true, $file);
        if (is_file($file) && !unlink($file)) {
            throw new \RuntimeException(sprintf('Cannot reopen "%s": remove %s by hand.', $env, $file));
        }
    }

    public function active(string $env): bool
    {
        clearstatcache(true, $this->layout->maintenanceFile($env));

        return is_file($this->layout->maintenanceFile($env));
    }

    /**
     * Why the environment is closed, or null when it is open.
     */
    public function reason(string $env): ?string
    {
        return $this->active($env) ? trim((string) strtok((string) file_get_contents($this->layout->maintenanceFile($env)), "\n")) : null;
    }
}
