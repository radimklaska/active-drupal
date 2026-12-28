<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Drupal;

use ActiveDrupal\Drupal\Database;
use ActiveDrupal\Host\Shell;
use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\TestCase;

/**
 * Runs against a real MariaDB or MySQL server. Skipped unless the connection
 * is given in ACTIVE_DRUPAL_TEST_DB_HOST, _NAME, _USER and _PASSWORD.
 */
final class DatabaseTest extends TestCase
{
    use TempDirTrait;

    /** @var array<string, mixed> */
    private array $db = [];
    private Database $database;

    protected function setUp(): void
    {
        $host = getenv('ACTIVE_DRUPAL_TEST_DB_HOST');
        if (!is_string($host) || $host === '') {
            self::markTestSkipped('No test database configured.');
        }
        $this->db = [
            'host' => $host,
            'port' => (int) (getenv('ACTIVE_DRUPAL_TEST_DB_PORT') ?: 3306),
            'name' => (string) getenv('ACTIVE_DRUPAL_TEST_DB_NAME'),
            'user' => (string) getenv('ACTIVE_DRUPAL_TEST_DB_USER'),
            'password' => (string) getenv('ACTIVE_DRUPAL_TEST_DB_PASSWORD'),
        ];
        $this->database = new Database(new Shell(), $this->tempDir() . '/tmp');
        $this->database->waitUntilReachable($this->db, 60);
        $this->database->dropAllTables($this->db);
    }

    private function createSite(): void
    {
        foreach ([
            'CREATE TABLE config (name VARCHAR(255) PRIMARY KEY, data TEXT) DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE key_value (name VARCHAR(128) PRIMARY KEY, value TEXT)',
            'CREATE TABLE users_field_data (uid INT PRIMARY KEY, name VARCHAR(60), pass VARCHAR(255), mail VARCHAR(254))',
            'CREATE TABLE cache_render (cid VARCHAR(255) PRIMARY KEY, data TEXT)',
            'CREATE TABLE sessions (sid VARCHAR(128) PRIMARY KEY, session TEXT)',
            "INSERT INTO config VALUES ('system.site', 'Příliš žluťoučký kůň 🐎')",
            "INSERT INTO users_field_data VALUES (1, 'admin', 'hash', 'admin@example.com')",
            "INSERT INTO cache_render VALUES ('page', 'cached markup')",
            "INSERT INTO sessions VALUES ('abc', 'session data')",
            'CREATE VIEW user_names AS SELECT name FROM users_field_data',
        ] as $statement) {
            $this->database->execute($this->db, $statement);
        }
    }

    public function testDumpAndImportKeepDataButNotCachesOrSessions(): void
    {
        self::assertFalse($this->database->hasDrupal($this->db));
        $this->createSite();
        self::assertTrue($this->database->hasDrupal($this->db));
        self::assertNotContains('user_names', $this->database->tables($this->db));

        $dump = $this->tempDir() . '/dumps/site.sql.gz';
        $this->database->dump($this->db, $dump);
        self::assertSame('0600', substr(sprintf('%o', fileperms($dump)), -4));
        $sql = (string) gzdecode((string) file_get_contents($dump));
        self::assertStringNotContainsString('cached markup', $sql);
        self::assertStringNotContainsString('session data', $sql);
        self::assertStringNotContainsString($this->db['password'], $sql);
        // No file with credentials is left behind.
        self::assertSame([], glob($this->tempDir() . '/tmp/.db-*') ?: []);

        self::assertSame(6, $this->database->dropAllTables($this->db));
        self::assertSame([], $this->database->tables($this->db));

        $this->database->import($this->db, $dump);
        $pdo = $this->database->connect($this->db);
        self::assertSame('Příliš žluťoučký kůň 🐎', $pdo->query("SELECT data FROM config WHERE name = 'system.site'")->fetchColumn());
        self::assertSame('admin', $pdo->query('SELECT name FROM user_names')->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM cache_render')->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn());
        self::assertSame([], glob($this->tempDir() . '/tmp/.db-*') ?: []);
    }

    public function testStreamedDumpCanBeImportedAgain(): void
    {
        $this->createSite();
        $stream = $this->database->dumpCommand($this->db);
        try {
            $sql = (new Shell())->mustRun($stream['command'])->output;
        } finally {
            $stream['cleanup']();
        }
        self::assertStringContainsString('cached markup', $sql, 'A backup holds every table in full.');
        file_put_contents($this->tempDir() . '/full.sql', $sql);

        $this->database->dropAllTables($this->db);
        $this->database->importStream($this->db, ['cat', $this->tempDir() . '/full.sql']);

        self::assertTrue($this->database->hasDrupal($this->db));
        self::assertSame(1, (int) $this->database->connect($this->db)->query('SELECT COUNT(*) FROM sessions')->fetchColumn());
    }

    public function testFingerprintSeesUpdatesAndConfigurationOnly(): void
    {
        foreach ([
            'CREATE TABLE config (collection VARCHAR(128), name VARCHAR(255), data LONGBLOB, PRIMARY KEY (collection, name))',
            'CREATE TABLE key_value (collection VARCHAR(128), name VARCHAR(128), value LONGBLOB, PRIMARY KEY (collection, name))',
            "INSERT INTO config VALUES ('', 'system.site', 'a')",
            "INSERT INTO key_value VALUES ('system.schema', 'node', 'i:1;'), ('post_update', 'existing_updates', 'a'), ('deploy_hook', 'existing_updates', 'a'), ('state', 'system.cron_last', 'i:1;')",
        ] as $statement) {
            $this->database->execute($this->db, $statement);
        }
        $before = $this->database->fingerprint($this->db);
        $this->database->execute($this->db, "UPDATE key_value SET value = 'i:2;' WHERE collection = 'state'");
        self::assertSame($before, $this->database->fingerprint($this->db));

        foreach (['system.schema', 'post_update', 'deploy_hook'] as $collection) {
            $this->database->execute($this->db, "UPDATE key_value SET value = 'b' WHERE collection = '$collection'");
            $after = $this->database->fingerprint($this->db);
            self::assertNotSame($before['updates'], $after['updates'], $collection);
            self::assertSame($before['configuration'], $after['configuration']);
            $before = $after;
        }
        $this->database->execute($this->db, "UPDATE config SET data = 'b'");
        $after = $this->database->fingerprint($this->db);
        self::assertSame($before['updates'], $after['updates']);
        self::assertNotSame($before['configuration'], $after['configuration']);
    }

    public function testFailuresAreReported(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->database->import($this->db, $this->tempDir() . '/missing.sql.gz');
    }

    public function testEmptyDatabaseDoesNotDumpSilently(): void
    {
        $wrong = ['password' => 'not-the-password'] + $this->db;
        $this->expectException(\Throwable::class);
        $this->database->dump($wrong, $this->tempDir() . '/never.sql.gz');
    }
}
