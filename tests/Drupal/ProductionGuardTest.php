<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Drupal;

use ActiveDrupal\Drupal\ProductionGuard;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ProductionGuardTest extends TestCase
{
    #[TestWith([['sql:drop']])]
    #[TestWith([['sql-drop', '--no-interaction']])]
    #[TestWith([['--no-interaction', '--url=https://example.com', 'sql:drop']])]
    #[TestWith([['-e', 'prod', '--url', 'https://example.com', 'sql:drop']])]
    #[TestWith([['sql:dr']])]
    #[TestWith([['s:dr']])]
    #[TestWith([['SQL:drop']])]
    #[TestWith([['install', 'standard']])]
    #[TestWith([['quick-start']])]
    #[TestWith([['site:install', '--existing-config']])]
    public function testRefusesWhatEmptiesTheDatabase(array $arguments): void
    {
        self::assertStringContainsString('refuses', (string) ProductionGuard::refusal($arguments));
    }

    #[TestWith([[]])]
    #[TestWith([['--version']])]
    #[TestWith([['status']])]
    #[TestWith([['cache:rebuild']])]
    #[TestWith([['sql:dump']])]
    #[TestWith([['sql:query', 'select 1']])]
    #[TestWith([['php:eval', 'print "sql:drop";']])]
    #[TestWith([['help', 'sql:drop']])]
    public function testAllowsTheRest(array $arguments): void
    {
        self::assertNull(ProductionGuard::refusal($arguments));
    }
}
