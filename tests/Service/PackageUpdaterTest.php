<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Service;

use ActiveDrupal\Service\PackageUpdater;
use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs the real Composer against a package repository in a local directory.
 */
final class PackageUpdaterTest extends TestCase
{
    use TempDirTrait;

    private string $project;

    private string $repository;

    protected function setUp(): void
    {
        if ((new ExecutableFinder())->find('composer') === null) {
            self::markTestSkipped('Composer is not available.');
        }
        $this->project = $this->tempDir() . '/project';
        $this->repository = $this->tempDir() . '/repository';
        mkdir($this->project);
        mkdir($this->repository . '/p2', 0755, true);
        file_put_contents($this->repository . '/packages.json', json_encode([
            'packages' => [],
            'metadata-url' => 'file://' . $this->repository . '/p2/%package%.json',
            'available-package-patterns' => ['acme/*', 'drupal/*', 'drush/*'],
            'security-advisories' => ['metadata' => true],
        ]));
    }

    /**
     * @param array<string, array<string, string>> $versions   requirements by version
     * @param array<string, string>                $advisories affected versions by id
     */
    private function release(string $name, array $versions, array $advisories = []): void
    {
        $packages = [];
        foreach ($versions as $version => $requirements) {
            $packages[] = ['name' => $name, 'version' => (string) $version, 'type' => 'metapackage', 'require' => (object) $requirements];
        }
        $list = [];
        foreach ($advisories as $id => $affected) {
            $list[] = ['advisoryId' => $id, 'affectedVersions' => $affected, 'packageName' => $name, 'title' => $id, 'link' => null, 'cve' => null, 'reportedAt' => '2026-12-01T00:00:00+00:00', 'sources' => [['name' => 'test', 'remoteId' => $id]]];
        }
        [$vendor] = explode('/', $name);
        @mkdir($this->repository . '/p2/' . $vendor, 0755, true);
        file_put_contents($this->repository . '/p2/' . $name . '.json', json_encode(['packages' => [$name => $packages], 'security-advisories' => $list]));
        file_put_contents($this->repository . '/p2/' . $name . '~dev.json', json_encode(['packages' => [$name => []]]));
    }

    /**
     * Publishes a commit of the branch "main".
     */
    private function develop(string $name, string $commit, string $time): void
    {
        $this->release($name, []);
        file_put_contents($this->repository . '/p2/' . $name . '~dev.json', json_encode(['packages' => [$name => [[
            'name' => $name,
            'version' => 'dev-main',
            'type' => 'library',
            'time' => $time,
            'source' => ['type' => 'git', 'url' => 'https://example.com/toolkit.git', 'reference' => str_repeat($commit, 40)],
        ]]]]));
    }

    /**
     * Locks exactly the given versions, then sets the constraints of the project.
     *
     * @param array<string, string> $locked
     * @param array<string, string> $require
     * @param array<string, string> $requireDev
     */
    private function project(array $locked, array $require, array $requireDev = []): void
    {
        $composer = static fn (array $require, array $requireDev): string => (string) json_encode([
            'name' => 'test/site',
            'version' => '1.0.0',
            'repositories' => [['type' => 'composer', 'url' => 'file://' . '%REPOSITORY%'], ['packagist.org' => false]],
            'require' => (object) $require,
            'require-dev' => (object) $requireDev,
        ], JSON_UNESCAPED_SLASHES);
        $write = fn (string $content) => file_put_contents($this->project . '/composer.json', str_replace('%REPOSITORY%', $this->repository, $content));
        $write($composer(array_diff_key($locked, $requireDev), array_intersect_key($locked, $requireDev)));
        $this->composer(['update', '--no-install', '--no-audit']);
        $write($composer($require, $requireDev));
        $this->composer(['update', '--lock', '--no-install', '--no-audit']);
        self::assertEquals($locked, array_intersect_key($this->locked(), $locked));
    }

    /**
     * @param list<string> $arguments
     */
    private function composer(array $arguments): void
    {
        (new Process(['composer', ...$arguments, '--no-interaction'], $this->project, ['COMPOSER_POLICY_ADVISORIES_BLOCK' => '0', 'COMPOSER_NO_SECURITY_BLOCKING' => '1']))->mustRun();
    }

    /**
     * @return array<string, string>
     */
    private function locked(): array
    {
        $lock = json_decode((string) file_get_contents($this->project . '/composer.lock'), true);

        return array_column([...$lock['packages'], ...$lock['packages-dev']], 'version', 'name');
    }

    /**
     * @return array<string, mixed>
     */
    private function update(string $kind): array
    {
        return (new PackageUpdater($this->project, static function (): void {}))->update($kind);
    }

    /**
     * @return array<string, mixed>
     */
    private function manifest(): array
    {
        return json_decode((string) file_get_contents($this->project . '/composer.json'), true);
    }

    public function testCompatibleUpdatesStayBelowTheNextMajorVersion(): void
    {
        $this->release('drupal/core', ['11.5.0' => [], '11.6.0' => [], '12.0.0' => []]);
        $this->release('acme/library', ['1.0.0' => [], '1.2.0' => []]);
        // The constraint of the project would let the next major version in.
        $this->project(['drupal/core' => '11.5.0', 'acme/library' => '1.0.0'], ['drupal/core' => '^11 || ^12', 'acme/library' => '^1.0']);

        self::assertTrue($this->update(PackageUpdater::COMPATIBLE)['changed']);
        self::assertEquals(['drupal/core' => '11.6.0', 'acme/library' => '1.2.0'], $this->locked());
        self::assertFalse($this->update(PackageUpdater::COMPATIBLE)['changed']);
    }

    public function testCorrectedDateIsNoUpdate(): void
    {
        $this->develop('acme/toolkit', 'a', '2026-12-28T20:53:36+00:00');
        $this->project(['acme/toolkit' => 'dev-main'], ['acme/toolkit' => 'dev-main']);
        $before = (string) file_get_contents($this->project . '/composer.lock');

        $this->develop('acme/toolkit', 'a', '2026-12-28T22:07:53+00:00');
        self::assertFalse($this->update(PackageUpdater::COMPATIBLE)['changed']);
        self::assertSame($before, file_get_contents($this->project . '/composer.lock'));
    }

    public function testNewCommitOfABranchIsAnUpdate(): void
    {
        $this->develop('acme/toolkit', 'a', '2026-12-28T20:53:36+00:00');
        $this->project(['acme/toolkit' => 'dev-main'], ['acme/toolkit' => 'dev-main']);

        $this->develop('acme/toolkit', 'b', '2026-12-28T22:07:53+00:00');
        self::assertTrue($this->update(PackageUpdater::COMPATIBLE)['changed']);
        $lock = (string) file_get_contents($this->project . '/composer.lock');
        self::assertStringContainsString(str_repeat('b', 40), $lock);
        self::assertStringContainsString('2026-12-28T22:07:53', $lock);
    }

    public function testVulnerablePackageWithoutAFixHoldsNothingBack(): void
    {
        $this->release('acme/broken', ['1.0.0' => []], ['ADV-1' => '<2.0.0']);
        $this->release('acme/library', ['1.0.0' => [], '1.2.0' => []]);
        $this->project(['acme/broken' => '1.0.0', 'acme/library' => '1.0.0'], ['acme/broken' => '^1.0', 'acme/library' => '^1.0']);

        $this->update(PackageUpdater::COMPATIBLE);
        self::assertSame('1.2.0', $this->locked()['acme/library']);
    }

    public function testSecurityUpdatesLeaveOtherPackagesAlone(): void
    {
        $this->release('acme/vulnerable', ['1.0.0' => [], '1.0.1' => [], '1.1.0' => []], ['ADV-1' => '<1.0.1']);
        $this->release('acme/library', ['1.0.0' => [], '1.2.0' => []]);
        $this->project(['acme/vulnerable' => '1.0.0', 'acme/library' => '1.0.0'], ['acme/vulnerable' => '^1.0', 'acme/library' => '^1.0']);

        self::assertTrue($this->update(PackageUpdater::SECURITY)['changed']);
        // The smallest step that fixes it, not the newest minor version.
        self::assertEquals(['acme/vulnerable' => '1.0.1', 'acme/library' => '1.0.0'], $this->locked());
        self::assertFalse($this->update(PackageUpdater::SECURITY)['changed']);
    }

    public function testSecurityFixPinnedByCoreMovesCore(): void
    {
        $this->release('acme/pinned', ['1.0.0' => [], '1.0.1' => []], ['ADV-1' => '<1.0.1']);
        $this->release('drupal/core', ['11.5.0' => [], '11.5.1' => [], '11.6.0' => []]);
        $this->release('drupal/core-recommended', [
            '11.5.0' => ['drupal/core' => '11.5.0', 'acme/pinned' => '1.0.0'],
            '11.5.1' => ['drupal/core' => '11.5.1', 'acme/pinned' => '1.0.1'],
            '11.6.0' => ['drupal/core' => '11.6.0', 'acme/pinned' => '1.0.1'],
        ]);
        $this->project(['drupal/core-recommended' => '11.5.0'], ['drupal/core-recommended' => '^11.5']);

        $this->update(PackageUpdater::SECURITY);
        self::assertEquals(['acme/pinned' => '1.0.1', 'drupal/core' => '11.5.1', 'drupal/core-recommended' => '11.5.1'], $this->locked());
    }

    public function testVulnerabilityWithoutAFixChangesNothing(): void
    {
        $this->release('acme/broken', ['1.0.0' => [], '1.1.0' => []], ['ADV-1' => '<2.0.0']);
        $this->project(['acme/broken' => '1.0.0'], ['acme/broken' => '^1.0']);

        self::assertFalse($this->update(PackageUpdater::SECURITY)['changed']);
        self::assertSame('1.0.0', $this->locked()['acme/broken']);
    }

    public function testMajorVersionsThatOnlyFitTogetherMoveTogether(): void
    {
        $this->release('drupal/core', ['11.5.0' => [], '12.0.1' => []]);
        $this->release('drupal/core-recommended', ['11.5.0' => ['drupal/core' => '11.5.0'], '12.0.1' => ['drupal/core' => '12.0.1']]);
        $this->release('drupal/core-dev', ['11.5.0' => ['drupal/core' => '^11'], '12.0.1' => ['drupal/core' => '^12']]);
        $this->release('drush/drush', ['13.8.0' => ['drupal/core' => '^11'], '14.1.0' => ['drupal/core' => '^12']]);
        $this->project(
            ['drupal/core-recommended' => '11.5.0', 'drupal/core-dev' => '11.5.0', 'drush/drush' => '13.8.0'],
            ['drupal/core-recommended' => '^11.5', 'drush/drush' => '^13.8'],
            ['drupal/core-dev' => '^11.5'],
        );

        $result = $this->update(PackageUpdater::MAJOR);
        self::assertSame([], $result['blocked']);
        self::assertEqualsCanonicalizing(['drupal/core', 'drush/drush'], array_column($result['updated'], 'package'));
        self::assertSame(['drupal/core-recommended' => '^12.0', 'drush/drush' => '^14.1'], $this->manifest()['require']);
        self::assertSame(['drupal/core-dev' => '^12.0'], $this->manifest()['require-dev']);
        self::assertSame('12.0.1', $this->locked()['drupal/core']);
    }

    public function testBlockedMajorVersionNamesWhatBlocksItAndLetsOthersThrough(): void
    {
        $this->release('drupal/core', ['11.5.0' => [], '12.0.1' => []]);
        $this->release('drupal/core-recommended', ['11.5.0' => ['drupal/core' => '11.5.0'], '12.0.1' => ['drupal/core' => '12.0.1']]);
        $this->release('drupal/config_split', ['2.0.2' => ['drupal/core' => '^10 || ^11']]);
        $this->release('drupal/ready', ['4.0.0' => ['drupal/core' => '^11 || ^12']]);
        $this->release('acme/library', ['1.0.0' => [], '1.1.0' => [], '2.0.0' => [], '3.0.0-beta1' => []]);
        $this->project(
            ['drupal/core-recommended' => '11.5.0', 'drupal/config_split' => '2.0.2', 'drupal/ready' => '4.0.0', 'acme/library' => '1.0.0'],
            ['drupal/core-recommended' => '^11.5', 'drupal/config_split' => '^2.0', 'drupal/ready' => '^4.0', 'acme/library' => '^1.0'],
        );

        $result = $this->update(PackageUpdater::MAJOR);
        self::assertSame([['package' => 'acme/library', 'from' => '1.0.0', 'to' => '2.0.0']], $result['updated']);
        self::assertCount(1, $result['blocked']);
        self::assertSame('drupal/core', $result['blocked'][0]['package']);
        self::assertSame('12.0.1', $result['blocked'][0]['to']);
        self::assertSame([['package' => 'drupal/config_split', 'version' => '2.0.2', 'allows' => '^10 || ^11']], $result['blocked'][0]['by']);
        self::assertNotSame('', $result['blocked'][0]['details']);
        self::assertSame('^11.5', $this->manifest()['require']['drupal/core-recommended']);
        self::assertSame('11.5.0', $this->locked()['drupal/core']);
        self::assertSame('2.0.0', $this->locked()['acme/library']);
    }

    public function testNothingChangesWithoutANewMajorVersion(): void
    {
        $this->release('acme/library', ['1.0.0' => [], '1.1.0' => [], '2.0.0-rc1' => []]);
        $this->project(['acme/library' => '1.0.0'], ['acme/library' => '^1.0']);

        self::assertSame(['changed' => false, 'updated' => [], 'blocked' => []], $this->update(PackageUpdater::MAJOR));
    }
}
