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

    public function __construct(private readonly Layout $layout)
    {
    }

    /**
     * @return array<string, array<string, mixed>> settings by database name
     */
    public function all(): array
    {
        $file = $this->layout->databasePoolFile();

        return is_file($file) ? EnvFile::read($file) : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $name): ?array
    {
        return $this->all()[$name] ?? null;
    }

    /**
     * Stores, or replaces, the settings of one database.
     *
     * @param array<string, mixed> $settings keys: host, port, name, user, password
     */
    public function put(array $settings, string $kind): void
    {
        Database::assertComplete($settings);
        if (!in_array($kind, [self::KIND_ENVIRONMENT, self::KIND_PREVIEW, self::KIND_SCRATCH], true)) {
            throw new \InvalidArgumentException('Unknown kind of database.');
        }
        $all = $this->all();
        $name = (string) $settings['name'];
        $all[$name] = [
            'host' => (string) $settings['host'],
            'port' => (int) $settings['port'],
            'name' => $name,
            'user' => (string) $settings['user'],
            'password' => (string) $settings['password'],
            'kind' => $kind,
            'added' => $all[$name]['added'] ?? gmdate('Y-m-d\TH:i:s\Z'),
        ];
        ksort($all);
        $file = $this->layout->databasePoolFile();
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }
        EnvFile::write($file, $all);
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
