<?php

declare(strict_types=1);

namespace ActiveDrupal\Drupal;

use ActiveDrupal\Host\EnvFile;
use ActiveDrupal\Host\Shell;

/**
 * Database work that does not need Drupal: checks, dumps, imports, wipes.
 *
 * Credentials are handed to the MariaDB/MySQL client programs through a
 * private option file, never through arguments or the environment.
 */
class Database
{
    /**
     * Shell lines that set $dump and the options this dump program needs.
     *
     * The dump program of MySQL 8 asks the server for column statistics, which
     * MariaDB does not have; the option that turns the question off is unknown
     * to the program of MariaDB, so it is given only where it exists.
     */
    private const FIND_DUMP_PROGRAM = 'dump="$(command -v mariadb-dump || command -v mysqldump)"; extra=(); '
        . 'case "$("$dump" --help 2>/dev/null || true)" in *--column-statistics*) extra+=(--column-statistics=0);; esac; ';

    /** Tables whose content is not worth keeping in a dump; only their structure is saved. */
    public const DEFAULT_STRUCTURE_ONLY = ['cache', 'cache_*', 'cachetags', 'sessions', 'watchdog', 'flood', 'semaphore', 'search_index', 'search_dataset', 'search_total', 'queue'];

    public function __construct(private readonly Shell $shell, private readonly string $tmpDir)
    {
    }

    /**
     * @param array<string, mixed> $db keys: host, port, name, user, password
     */
    public function connect(array $db): \PDO
    {
        self::assertComplete($db);
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], (int) $db['port'], $db['name']);

        return new \PDO($dsn, (string) $db['user'], (string) $db['password'], [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_TIMEOUT => 15,
        ]);
    }

    /**
     * Waits until the database accepts connections; a freshly created one may need a moment.
     *
     * @param array<string, mixed> $db
     */
    public function waitUntilReachable(array $db, int $seconds = 120): void
    {
        $deadline = time() + $seconds;
        while (true) {
            try {
                $this->connect($db);

                return;
            } catch (\PDOException $e) {
                if (time() >= $deadline) {
                    throw new \RuntimeException(sprintf('Cannot connect to database "%s" on %s: %s', $db['name'], $db['host'], $e->getMessage()), 0, $e);
                }
                sleep(5);
            }
        }
    }

    /**
     * @param array<string, mixed> $db
     *
     * @return list<string>
     */
    public function tables(array $db): array
    {
        $statement = $this->connect($db)->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");

        return array_values(array_map('strval', $statement->fetchAll(\PDO::FETCH_COLUMN, 0)));
    }

    /**
     * Whether the database holds an installed Drupal site.
     *
     * @param array<string, mixed> $db
     */
    public function hasDrupal(array $db): bool
    {
        $tables = $this->tables($db);

        return in_array('config', $tables, true) && in_array('key_value', $tables, true) && in_array('users_field_data', $tables, true);
    }

    /**
     * What a deploy may change in the database and older code would trip over: which update,
     * post-update and deploy hooks have run, and the active configuration. Two equal values
     * mean that nothing of the kind has changed in between.
     *
     * @param array<string, mixed> $db
     *
     * @return array{updates: string, configuration: string}
     */
    public function fingerprint(array $db): array
    {
        $pdo = $this->connect($db);
        $hash = static fn (string $query): string => hash('sha256', serialize($pdo->query($query)->fetchAll(\PDO::FETCH_NUM)));

        return [
            'updates' => $hash("SELECT collection, name, value FROM key_value WHERE collection IN ('system.schema', 'post_update', 'deploy_hook') ORDER BY collection, name"),
            'configuration' => $hash('SELECT collection, name, data FROM config ORDER BY collection, name'),
        ];
    }

    /**
     * @param array<string, mixed> $db
     */
    public function dropAllTables(array $db): int
    {
        $pdo = $this->connect($db);
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $count = 0;
        foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(\PDO::FETCH_NUM) as [$name, $type]) {
            $pdo->exec(sprintf('DROP %s IF EXISTS `%s`', $type === 'VIEW' ? 'VIEW' : 'TABLE', str_replace('`', '``', (string) $name)));
            $count++;
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        return $count;
    }

    /**
     * Runs one SQL statement that returns no rows.
     *
     * @param array<string, mixed> $db
     */
    public function execute(array $db, string $statement): void
    {
        $this->connect($db)->exec($statement);
    }

    /**
     * Writes a gzip-compressed SQL dump.
     *
     * @param array<string, mixed> $db
     * @param list<string> $structureOnly table names or patterns with "*" whose rows are left out
     */
    public function dump(array $db, string $targetFile, array $structureOnly = self::DEFAULT_STRUCTURE_ONLY): void
    {
        $tables = $this->tables($db);
        $skipData = array_values(array_filter($tables, static function (string $table) use ($structureOnly): bool {
            foreach ($structureOnly as $pattern) {
                if (fnmatch($pattern, $table)) {
                    return true;
                }
            }

            return false;
        }));

        if (!is_dir(dirname($targetFile))) {
            mkdir(dirname($targetFile), 0700, true);
        }
        $temporary = $targetFile . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $defaults = $this->writeDefaultsFile($db);
        try {
            $common = '--single-transaction --quick --no-tablespaces --skip-dump-date --default-character-set=utf8mb4';
            // $1 option file, $2 database, $3 target, $4... tables dumped without rows.
            $script = 'set -euo pipefail; defaults="$1"; database="$2"; target="$3"; shift 3; ' . self::FIND_DUMP_PROGRAM
                . '{ ignore=(); for table in "$@"; do ignore+=("--ignore-table=$database.$table"); done; '
                . 'if [ "$#" -gt 0 ]; then "$dump" --defaults-extra-file="$defaults" ' . $common . ' "${extra[@]}" --no-data "$database" "$@"; fi; '
                . '"$dump" --defaults-extra-file="$defaults" ' . $common . ' "${extra[@]}" "${ignore[@]}" "$database"; } | gzip -c > "$target"';
            $previousMask = umask(0077);
            try {
                $this->shell->mustRun(array_merge(['bash', '-c', $script, 'dump', $defaults, (string) $db['name'], $temporary], $skipData), null, [], null, 3600.0);
            } finally {
                umask($previousMask);
            }
            if (!is_file($temporary) || filesize($temporary) < 100) {
                throw new \RuntimeException('The database dump is empty.');
            }
            rename($temporary, $targetFile);
        } finally {
            @unlink($defaults);
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /**
     * Loads a gzip-compressed or plain SQL dump into the database.
     *
     * @param array<string, mixed> $db
     */
    public function import(array $db, string $sourceFile): void
    {
        if (!is_file($sourceFile)) {
            throw new \RuntimeException(sprintf('Dump file not found: %s', $sourceFile));
        }
        $defaults = $this->writeDefaultsFile($db);
        try {
            $script = 'set -euo pipefail; client="$(command -v mariadb || command -v mysql)"; '
                . 'if gzip -t "$3" 2>/dev/null; then reader="gzip -dc"; else reader="cat"; fi; '
                . '$reader "$3" | "$client" --defaults-extra-file="$1" --default-character-set=utf8mb4 "$2"';
            $this->shell->mustRun(['bash', '-c', $script, 'import', $defaults, (string) $db['name'], $sourceFile], null, [], null, 3600.0);
        } finally {
            @unlink($defaults);
        }
    }

    /**
     * Loads SQL produced by another command (for example a backup tool) into the database.
     *
     * @param array<string, mixed> $db
     * @param list<string> $producer command that writes SQL to standard output
     * @param array<string, string> $env environment for the producer
     */
    public function importStream(array $db, array $producer, array $env = []): void
    {
        $defaults = $this->writeDefaultsFile($db);
        try {
            $script = 'set -euo pipefail; defaults="$1"; database="$2"; shift 2; client="$(command -v mariadb || command -v mysql)"; '
                . '"$@" | "$client" --defaults-extra-file="$defaults" --default-character-set=utf8mb4 "$database"';
            $this->shell->mustRun(array_merge(['bash', '-c', $script, 'import', $defaults, (string) $db['name']], $producer), null, $env, null, 7200.0);
        } finally {
            @unlink($defaults);
        }
    }

    /**
     * The command line of a dump to standard output, for programs that read a stream.
     *
     * @param array<string, mixed> $db
     *
     * @return array{command: list<string>, cleanup: \Closure(): void}
     */
    public function dumpCommand(array $db): array
    {
        $defaults = $this->writeDefaultsFile($db);
        $script = self::FIND_DUMP_PROGRAM . 'exec "$dump" --defaults-extra-file="$1" --single-transaction --quick --no-tablespaces --skip-dump-date --default-character-set=utf8mb4 "${extra[@]}" "$2"';

        return [
            'command' => ['bash', '-c', $script, 'dump', $defaults, (string) $db['name']],
            'cleanup' => static function () use ($defaults): void {
                @unlink($defaults);
            },
        ];
    }

    /**
     * @param array<string, mixed> $db
     */
    private function writeDefaultsFile(array $db): string
    {
        self::assertComplete($db);
        if (!is_dir($this->tmpDir)) {
            mkdir($this->tmpDir, 0700, true);
        }
        $file = rtrim($this->tmpDir, '/') . '/.db-' . bin2hex(random_bytes(8)) . '.cnf';
        $quote = static fn (string $value): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
        EnvFile::writePrivate($file, sprintf(
            "[client]\nhost=%s\nport=%d\nuser=%s\npassword=%s\n",
            $quote((string) $db['host']),
            (int) $db['port'],
            $quote((string) $db['user']),
            $quote((string) $db['password'])
        ));

        return $file;
    }

    /**
     * @param array<string, mixed> $db
     */
    public static function assertComplete(array $db): void
    {
        foreach (['host', 'port', 'name', 'user', 'password'] as $key) {
            if (!isset($db[$key]) || $db[$key] === '') {
                throw new \RuntimeException(sprintf('Database setting "%s" is missing.', $key));
            }
        }
        if (preg_match('/^[A-Za-z0-9_]{1,64}$/D', (string) $db['name']) !== 1 || preg_match('/^[A-Za-z0-9_]{1,80}$/D', (string) $db['user']) !== 1) {
            throw new \RuntimeException('Database and user names may contain letters, digits and underscores only.');
        }
        if (preg_match('/^[A-Za-z0-9._-]+$/D', (string) $db['host']) !== 1) {
            throw new \RuntimeException('The database host must be a host name or an IP address.');
        }
        if (preg_match('/[\x00-\x1F\x7F]/', (string) $db['password']) === 1) {
            throw new \RuntimeException('The database password must not contain control characters.');
        }
    }
}
