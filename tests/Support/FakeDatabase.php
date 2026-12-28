<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Support;

use ActiveDrupal\Drupal\Database;
use ActiveDrupal\Host\Shell;

/**
 * Keeps each "database" as a JSON file, shared with the fake Drush script.
 */
final class FakeDatabase extends Database
{
    public function __construct(private readonly string $storage)
    {
        parent::__construct(new Shell(), $storage);
    }

    /**
     * @param array<string, mixed> $db
     *
     * @return array{tables: list<string>, log: list<string>}
     */
    public function content(array $db): array
    {
        $file = $this->file($db);

        return is_file($file) ? json_decode((string) file_get_contents($file), true) : ['tables' => [], 'log' => []];
    }

    /**
     * @param array<string, mixed> $db
     * @param array{tables: list<string>, log: list<string>} $content
     */
    public function put(array $db, array $content): void
    {
        file_put_contents($this->file($db), json_encode($content));
    }

    public function waitUntilReachable(array $db, int $seconds = 120): void
    {
        self::assertComplete($db);
    }

    public function tables(array $db): array
    {
        return $this->content($db)['tables'];
    }

    public function fingerprint(array $db): array
    {
        $content = $this->content($db);

        return ['updates' => $content['updates'] ?? '', 'configuration' => $content['configuration'] ?? ''];
    }

    public function dropAllTables(array $db): int
    {
        $count = count($this->tables($db));
        $this->put($db, ['tables' => [], 'log' => []]);

        return $count;
    }

    public function execute(array $db, string $statement): void
    {
        $content = $this->content($db);
        $content['log'][] = 'sql: ' . $statement;
        $this->put($db, $content);
    }

    public function dump(array $db, string $targetFile, array $structureOnly = self::DEFAULT_STRUCTURE_ONLY): void
    {
        // Like the real dump: readable by the account only.
        touch($targetFile);
        chmod($targetFile, 0600);
        file_put_contents($targetFile, (string) gzencode((string) json_encode($this->content($db))));
    }

    public function import(array $db, string $sourceFile): void
    {
        if (!is_file($sourceFile)) {
            throw new \RuntimeException(sprintf('Dump file not found: %s', $sourceFile));
        }
        $this->put($db, json_decode((string) gzdecode((string) file_get_contents($sourceFile)), true));
    }

    public function importStream(array $db, array $producer, array $env = []): void
    {
        $result = (new Shell())->mustRun($producer, null, $env);
        $this->put($db, json_decode($result->output, true));
    }

    public function dumpCommand(array $db): array
    {
        return ['command' => ['cat', $this->file($db)], 'cleanup' => static function (): void {
        }];
    }

    /**
     * @param array<string, mixed> $db
     */
    private function file(array $db): string
    {
        return $this->storage . '/db-' . $db['name'] . '.json';
    }
}
