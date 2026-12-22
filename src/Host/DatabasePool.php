<?php

declare(strict_types=1);

namespace ActiveDrupal\Host;

use ActiveDrupal\Config\EnvironmentName;
use ActiveDrupal\Drupal\Database;

/**
 * The databases this project owns on the host, with their credentials.
 *
 * Databases are created once and kept: an environment that goes away leaves
 * its database behind, emptied, for the next one. Shared hosting providers
 * limit how many databases an account may have and may never free the name
 * of a deleted one, so previews share a fixed number of reusable databases.
 */
final class DatabasePool
{
    public const KIND_ENVIRONMENT = 'environment';
    public const KIND_PREVIEW = 'preview';
    public const KIND_SCRATCH = 'scratch';

    /** How long credentials that are only written down belong to the run that wrote them. */
    public const RESERVATION_SECONDS = 900;

    public function __construct(private readonly Layout $layout, private readonly int $lockWaitSeconds = 300)
    {
    }

    /**
     * Runs the callback while nobody else assigns or registers databases of this project.
     *
     * Environments have locks of their own; this one spans the project, so that two
     * environments set up at the same moment cannot be given the same database.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function locked(callable $callback): mixed
    {
        $directory = $this->layout->sharedDir();
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Cannot create %s', $directory));
        }
        try {
            $lock = Lock::acquire($directory . '/databases.lock', $this->lockWaitSeconds, 'database assignment');
        } catch (LockException $e) {
            throw new LockException('Another operation is assigning databases of this project. Try again when it has finished.', 0, $e);
        }
        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    /**
     * The databases that are ready to be used.
     *
     * @return array<string, array<string, mixed>> settings by database name
     */
    public function all(): array
    {
        return array_filter($this->read(), static fn (array $entry): bool => empty($entry['pending']));
    }

    /**
     * Credentials stored ahead of a database that is not known to exist yet.
     *
     * The credentials of a new database are written down here before the provider is asked to
     * create it. A run that stops halfway then loses nothing: the next one finds the database at
     * the provider, the password here, and confirms the two. Providers do not hand a password out
     * again, and some cannot change one, so a password that is lost makes a database useless.
     *
     * @return array<string, array<string, mixed>> settings by database name
     */
    public function pending(): array
    {
        return array_filter($this->read(), static fn (array $entry): bool => !empty($entry['pending']));
    }

    /**
     * @return array<string, mixed>|null a database that is ready to be used
     */
    public function get(string $name): ?array
    {
        return $this->all()[$name] ?? null;
    }

    /**
     * Marks pending credentials as belonging to a database that exists. Call it inside locked().
     *
     * @param array<string, mixed> $verified the settings that were just used to log in
     *
     * @return bool false when the stored credentials are no longer the verified ones
     */
    public function confirm(string $name, array $verified): bool
    {
        $all = $this->read();
        if (!isset($all[$name])) {
            throw new \RuntimeException(sprintf('No credentials are stored for database "%s".', $name));
        }
        if (empty($all[$name]['pending'])) {
            return true;
        }
        foreach (['host', 'port', 'name', 'user', 'password'] as $key) {
            if (!hash_equals((string) ($all[$name][$key] ?? ''), (string) ($verified[$key] ?? ''))) {
                return false;
            }
        }
        unset($all[$name]['pending'], $all[$name]['owner'], $all[$name]['reserved_at']);
        $this->write($all);

        return true;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function read(): array
    {
        $file = $this->layout->databasePoolFile();

        return is_file($file) ? array_filter(EnvFile::read($file), 'is_array') : [];
    }

    /**
     * @param array<string, array<string, mixed>> $all
     */
    private function write(array $all): void
    {
        ksort($all);
        $file = $this->layout->databasePoolFile();
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }
        EnvFile::write($file, $all);
    }

    /**
     * Stores, or replaces, the settings of one database. Call it inside locked().
     *
     * With $pending the credentials are only written down: see pending(). They then belong to
     * $owner for RESERVATION_SECONDS; nobody else may replace them in that time.
     *
     * @throws DatabaseBusyException
     * @param array<string, mixed> $settings keys: host, port, name, user, password
     */
    public function put(array $settings, string $kind, bool $pending = false, string $owner = ''): void
    {
        Database::assertComplete($settings);
        if (!in_array($kind, [self::KIND_ENVIRONMENT, self::KIND_PREVIEW, self::KIND_SCRATCH], true)) {
            throw new \InvalidArgumentException('Unknown kind of database.');
        }
        $all = $this->read();
        $name = (string) $settings['name'];
        if ($pending && isset($all[$name])) {
            if (empty($all[$name]['pending'])) {
                throw new \RuntimeException(sprintf('Database "%s" is registered already; its credentials are kept.', $name));
            }
            // Credentials written down by another run may be about to be used to create the
            // database. Replacing them now would leave a database with a password nobody has.
            $age = time() - (int) ($all[$name]['reserved_at'] ?? 0);
            if (($all[$name]['owner'] ?? '') !== $owner && $age < self::RESERVATION_SECONDS) {
                throw new DatabaseBusyException(sprintf('Another run is setting up database "%s" right now.', $name));
            }
        }
        $all[$name] = [
            'host' => (string) $settings['host'],
            'port' => (int) $settings['port'],
            'name' => $name,
            'user' => (string) $settings['user'],
            'password' => (string) $settings['password'],
            'kind' => $kind,
            'added' => $all[$name]['added'] ?? gmdate('Y-m-d\TH:i:s\Z'),
        ] + ($pending ? ['pending' => true, 'owner' => $owner, 'reserved_at' => time()] : []);
        $this->write($all);
    }

    /**
     * Which environment uses which database.
     *
     * @return array<string, string> environment name by database name
     */
    public function usage(): array
    {
        $usage = [];
        foreach (glob($this->layout->envsDir() . '/*/env.php') ?: [] as $file) {
            $env = basename(dirname($file));
            if (!EnvironmentName::isValid($env)) {
                continue;
            }
            $name = EnvFile::read($file)['database']['name'] ?? null;
            if (is_string($name)) {
                $usage[$name] = $env;
            }
        }

        return $usage;
    }

    /**
     * Names of the preview databases, by slot: "<prefix>_preview_1" ... "<prefix>_preview_<max>".
     *
     * @return list<string>
     */
    public static function previewNames(string $prefix, int $max): array
    {
        $names = [];
        for ($slot = 1; $slot <= $max; $slot++) {
            $names[] = $prefix . '_preview_' . $slot;
        }

        return $names;
    }

    /**
     * A preview database that exists and that no environment uses, or null.
     *
     * @return array<string, mixed>|null
     */
    public function freePreview(string $prefix, int $max): ?array
    {
        $all = $this->all();
        $usage = $this->usage();
        foreach (self::previewNames($prefix, $max) as $name) {
            if (isset($all[$name]) && !isset($usage[$name])) {
                return $all[$name];
            }
        }

        return null;
    }

    /**
     * The name to give the next preview database, or null when every slot exists.
     */
    public function nextPreviewName(string $prefix, int $max): ?string
    {
        $all = $this->all();
        foreach (self::previewNames($prefix, $max) as $name) {
            if (!isset($all[$name])) {
                return $name;
            }
        }

        return null;
    }
}
