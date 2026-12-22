<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Host;

use ActiveDrupal\Config\ConfigException;
use ActiveDrupal\Config\ProjectConfig;
use ActiveDrupal\Host\Layout;
use ActiveDrupal\Host\ReleaseId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LayoutTest extends TestCase
{
    public function testPaths(): void
    {
        $layout = new Layout('/home/u/active-drupal/site/');

        self::assertSame('/home/u/active-drupal/site', $layout->projectRoot);
        self::assertSame('/home/u/active-drupal/site/envs/dev', $layout->envDir('dev'));
        self::assertSame('/home/u/active-drupal/site/envs/dev/current', $layout->currentLink('dev'));
        self::assertSame('/home/u/active-drupal/site/envs/dev/releases/20260131-235959-0a1b2c3', $layout->releaseDir('dev', '20260131-235959-0a1b2c3'));
        self::assertSame('/home/u/active-drupal/site/envs/pr-7/env.php', $layout->envFile('pr-7'));
        self::assertSame('/home/u/active-drupal/site/shared/sanitized/latest.sql.gz', $layout->sanitizedDump());
        self::assertSame('/home/u/active-drupal/site/bin/active-drupal', $layout->wrapper());
    }

    public function testForProjectUsesHomeForRelativeRoots(): void
    {
        $config = ProjectConfig::fromArray(['project' => 'site', 'domain' => 'example.com']);
        self::assertSame('/home/u/active-drupal/site', Layout::forProject($config, '/home/u/')->projectRoot);

        $absolute = ProjectConfig::fromArray(['project' => 'site', 'domain' => 'example.com', 'host' => ['root' => '/srv/apps']]);
        self::assertSame('/srv/apps/site', Layout::forProject($absolute, '/home/u')->projectRoot);
    }

    public function testFromReleasePath(): void
    {
        $layout = Layout::fromReleasePath('/data/x/active-drupal/site/envs/dev/releases/20260131-235959-0a1b2c3/vendor/bin');
        self::assertNotNull($layout);
        self::assertSame('/data/x/active-drupal/site', $layout->projectRoot);
        self::assertNull(Layout::fromReleasePath('/home/u/projects/site'));
    }

    public function testUnsafeNamesNeverBecomePaths(): void
    {
        $layout = new Layout('/home/u/active-drupal/site');

        try {
            $layout->envDir('../../etc');
            self::fail('Expected the environment name to be rejected.');
        } catch (ConfigException) {
        }

        $this->expectException(\InvalidArgumentException::class);
        $layout->releaseDir('dev', '../current');
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function relativePaths(): iterable
    {
        yield 'sibling' => ['/a/b', '/a/c', '../c'];
        yield 'child' => ['/a/b', '/a/b/c/d', 'c/d'];
        yield 'same' => ['/a/b', '/a/b', '.'];
        yield 'domain web link' => ['/home/u/example.com', '/home/u/active-drupal/site/envs/prod/current/web', '../active-drupal/site/envs/prod/current/web'];
        yield 'subdomain link' => ['/home/u/example.com/sub', '/home/u/active-drupal/site/envs/dev/current/web', '../../active-drupal/site/envs/dev/current/web'];
        yield 'trailing slashes' => ['/a/b/', '/a/c/', '../c'];
        yield 'files link inside a release' => [
            '/r/envs/dev/releases/20260131-235959-0a1b2c3/web/sites/default',
            '/r/envs/dev/files/public',
            '../../../../../files/public',
        ];
    }

    #[DataProvider('relativePaths')]
    public function testRelativePath(string $from, string $to, string $expected): void
    {
        self::assertSame($expected, Layout::relativePath($from, $to));
    }

    public function testReleaseIds(): void
    {
        $id = ReleaseId::create('0a1b2c3d4e5f', new \DateTimeImmutable('2026-01-31 23:59:59', new \DateTimeZone('UTC')));
        self::assertSame('20260131-235959-0a1b2c3', $id);
        self::assertTrue(ReleaseId::isValid($id));
        foreach (['', 'current', '../x', '20260131-235959', '20260131-235959-XYZ1234', "20260131-235959-0a1b2c3\n"] as $bad) {
            self::assertFalse(ReleaseId::isValid($bad), $bad);
        }
        $this->expectException(\InvalidArgumentException::class);
        ReleaseId::create('not-a-hash');
    }
}
