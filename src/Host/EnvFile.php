<?php

declare(strict_types=1);

namespace ActiveDrupal\Host;

/**
 * Reads and writes the per-environment settings file (env.php).
 *
 * The file is a PHP script returning an array. It holds the database
 * credentials and other secrets, so it is always written with mode 0600 and
 * replaced atomically.
 */
final class EnvFile
{
    /**
     * @return array<string, mixed>
     */
    public static function read(string $file): array
    {
        if (!is_file($file)) {
            throw new \RuntimeException(sprintf('Environment file not found: %s', $file));
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
        $data = (static fn (string $path): mixed => require $path)($file);
        if (!is_array($data)) {
            throw new \RuntimeException(sprintf('Environment file %s does not return an array.', $file));
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function write(string $file, array $data): void
    {
        $directory = dirname($file);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Cannot create directory %s', $directory));
        }
        $content = "<?php\n\n// Written by active-drupal. Contains secrets: keep it out of version control and backups you share.\n\nreturn "
            . var_export($data, true) . ";\n";
        self::writePrivate($file, $content);
    }

    /**
     * Writes a file readable by the owner only, replacing any existing file atomically.
     */
    public static function writePrivate(string $file, string $content): void
    {
        $temporary = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $previousMask = umask(0077);
        try {
            if (file_put_contents($temporary, $content, LOCK_EX) === false) {
                throw new \RuntimeException(sprintf('Cannot write %s', $temporary));
            }
            chmod($temporary, 0600);
            if (!rename($temporary, $file)) {
                throw new \RuntimeException(sprintf('Cannot replace %s', $file));
            }
        } finally {
            umask($previousMask);
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
