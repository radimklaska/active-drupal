<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Config;

use ActiveDrupal\Config\ConfigException;
use ActiveDrupal\Config\Environment;
use ActiveDrupal\Config\EnvironmentName;
use ActiveDrupal\Config\ProjectConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProjectConfigTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function minimal(): array
    {
        return ['project' => 'my-site', 'domain' => 'example.com'];
    }

    public function testDefaultsDeclareProdAndDev(): void
    {
        $config = ProjectConfig::fromArray(self::minimal());

        self::assertSame(['prod', 'dev'], $config->declaredEnvironments());
        self::assertSame('prod', $config->productionEnvironment());
        self::assertSame('active24', $config->adapter);
        self::assertSame('active-drupal', $config->hostRoot);
        self::assertSame('example.com', $config->domainDir);
        self::assertSame('my_site', $config->databasePrefix);
        self::assertSame('active24', $config->databaseProvision);
    }

    public function testEnvironmentHostsAndDatabaseNames(): void
    {
        $config = ProjectConfig::fromArray(self::minimal());

        $prod = $config->environment('prod');
        self::assertSame(Environment::TYPE_PRODUCTION, $prod->type);
        self::assertSame('example.com', $prod->host);
        self::assertSame('https://example.com', $prod->url());
        self::assertSame('my_site_prod', $prod->databaseName);

        $dev = $config->environment('dev');
        self::assertSame('dev.example.com', $dev->host);

        $preview = $config->environment('pr-12');
        self::assertSame(Environment::TYPE_PREVIEW, $preview->type);
        self::assertSame('pr-12.example.com', $preview->host);
        self::assertSame('my_site_pr_12', $preview->databaseName);

        $scratch = $config->environment(EnvironmentName::SCRATCH);
        self::assertSame(Environment::TYPE_SCRATCH, $scratch->type);
        self::assertNull($scratch->host);
        self::assertFalse($scratch->hasRoute());
    }

    public function testCustomEnvironmentHost(): void
    {
        $config = ProjectConfig::fromArray(self::minimal() + [
            'environments' => [
                'live' => ['type' => 'production', 'host' => 'www.example.com'],
                'stage' => [],
            ],
        ]);

        self::assertSame('live', $config->productionEnvironment());
        self::assertSame('www.example.com', $config->environment('live')->host);
        self::assertSame('stage.example.com', $config->environment('stage')->host);
        self::assertSame(Environment::TYPE_DEVELOPMENT, $config->environment('stage')->type);
    }

    public function testUnknownEnvironmentIsRejected(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Unknown environment "stage"');
        ProjectConfig::fromArray(self::minimal())->environment('stage');
    }

    public function testPreviewsCanBeDisabled(): void
    {
        $config = ProjectConfig::fromArray(self::minimal() + ['previews' => ['enabled' => false]]);

        $this->expectException(ConfigException::class);
        $config->environment('pr-3');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidEnvironmentNames(): iterable
    {
        yield 'empty' => [''];
        yield 'upper case' => ['Prod'];
        yield 'path traversal' => ['../prod'];
        yield 'slash' => ['pr/1'];
        yield 'space' => ['pr 1'];
        yield 'shell' => ['pr-1;id'];
        yield 'command substitution' => ['$(id)'];
        yield 'leading dash' => ['-rf'];
        yield 'leading digit' => ['1dev'];
        yield 'double dash' => ['pr--1'];
        yield 'trailing dash' => ['dev-'];
        yield 'dot' => ['dev.example'];
        yield 'newline' => ["dev\nprod"];
        yield 'underscore' => ['pr_1'];
        yield 'trailing newline' => ["dev\n"];
        yield 'preview with trailing newline' => ["pr-1\n"];
        yield 'too long' => [str_repeat('a', 25)];
    }

    #[DataProvider('invalidEnvironmentNames')]
    public function testInvalidEnvironmentNamesAreRejected(string $name): void
    {
        self::assertFalse(EnvironmentName::isValid($name));

        $this->expectException(ConfigException::class);
        ProjectConfig::fromArray(self::minimal())->environment($name);
    }

    public function testPreviewNumber(): void
    {
        self::assertSame(12, EnvironmentName::previewNumber('pr-12'));
        self::assertNull(EnvironmentName::previewNumber('pr-0'));
        self::assertNull(EnvironmentName::previewNumber('pr-012'));
        self::assertNull(EnvironmentName::previewNumber('dev'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidConfigs(): iterable
    {
        yield 'no project' => [['domain' => 'example.com'], 'Missing required setting "project"'];
        yield 'no domain' => [['project' => 'x'], 'Missing required setting "domain"'];
        yield 'bad project' => [['project' => 'My Site', 'domain' => 'example.com'], '"project" must use'];
        yield 'bad domain' => [['project' => 'x', 'domain' => 'exa mple'], '"domain" must be a host name'];
        yield 'domain with path' => [['project' => 'x', 'domain' => 'example.com/x'], '"domain" must be a host name'];
        yield 'bad adapter' => [self::minimal() + ['host' => ['adapter' => 'ftp']], '"host.adapter" must be one of'];
        yield 'root traversal' => [self::minimal() + ['host' => ['root' => '../etc']], '"host.root" must be a plain path'];
        yield 'root with space' => [self::minimal() + ['host' => ['root' => 'my apps']], '"host.root" must be a plain path'];
        yield 'php with arguments' => [self::minimal() + ['host' => ['php' => 'php -d x=y']], '"host.php" must be a command'];
        yield 'reserved scratch' => [self::minimal() + ['environments' => ['scratch' => []]], 'is reserved'];
        yield 'reserved preview' => [self::minimal() + ['environments' => ['pr-1' => []]], 'is reserved'];
        yield 'two production' => [self::minimal() + ['environments' => ['a' => ['type' => 'production'], 'b' => ['type' => 'production']]], 'Only one environment'];
        yield 'bad type' => [self::minimal() + ['environments' => ['a' => ['type' => 'preview']]], 'must be "production" or "development"'];
        yield 'bad prefix' => [self::minimal() + ['database' => ['prefix' => 'a-b']], '"database.prefix" must use'];
        yield 'bad db host' => [self::minimal() + ['database' => ['host' => 'db;host']], '"database.host" must be'];
        yield 'bad max' => [self::minimal() + ['previews' => ['max' => 'many']], '"previews.max" must be a whole number'];
        yield 'section is scalar' => [self::minimal() + ['host' => 'active24'], '"host" must be a mapping'];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidConfigs')]
    public function testInvalidConfigsGiveClearErrors(array $data, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($message);
        ProjectConfig::fromArray($data);
    }

    public function testOptionalSettingsByPath(): void
    {
        $config = ProjectConfig::fromArray(self::minimal() + [
            'deploy' => ['keep_releases' => 5, 'install' => ['post' => ['drush cr']]],
        ]);

        self::assertSame(5, $config->int('deploy.keep_releases', 3, 2, 20));
        self::assertSame(3, $config->int('deploy.missing', 3, 2, 20));
        self::assertSame(['drush cr'], $config->stringList('deploy.install.post'));
        self::assertSame([], $config->stringList('deploy.install.missing'));
    }

    public function testLoadReportsMissingAndBrokenFiles(): void
    {
        $file = sys_get_temp_dir() . '/active-drupal-test-' . bin2hex(random_bytes(4)) . '.yml';
        try {
            ProjectConfig::load($file);
            self::fail('Expected a missing file to be reported.');
        } catch (ConfigException $e) {
            self::assertStringContainsString('not found', $e->getMessage());
        }

        file_put_contents($file, "project: [unclosed\n");
        try {
            ProjectConfig::load($file);
            self::fail('Expected a parse error to be reported.');
        } catch (ConfigException $e) {
            self::assertStringContainsString('Cannot parse', $e->getMessage());
        } finally {
            unlink($file);
        }
    }

    public function testInstallStepsAreReadAsDrushCommands(): void
    {
        $config = ProjectConfig::fromArray(['project' => 'demo', 'domain' => 'example.com']);
        self::assertSame(['--existing-config'], $config->installArguments());
        self::assertSame([], $config->installPostSteps());

        $config = ProjectConfig::fromArray(['project' => 'demo', 'domain' => 'example.com', 'deploy' => ['install' => [
            'arguments' => ['standard', '--locale=cs'],
            'post' => ['drush php:script scripts/content.php', 'drush  config:set system.site name "My site" --yes'],
        ]]]);
        self::assertSame(['standard', '--locale=cs'], $config->installArguments());
        self::assertSame(
            [['php:script', 'scripts/content.php'], ['config:set', 'system.site', 'name', 'My site', '--yes']],
            $config->installPostSteps(),
        );

        $config = ProjectConfig::fromArray(['project' => 'demo', 'domain' => 'example.com', 'deploy' => ['install' => ['post' => ['rm -rf /']]]]);
        $this->expectException(ConfigException::class);
        $config->installPostSteps();
    }

    public function testUpdatesAreOffUntilAProjectTurnsThemOn(): void
    {
        $config = ProjectConfig::fromArray(self::minimal());
        self::assertSame(['enabled' => false, 'auto_merge' => false, 'major' => true, 'deploy' => []], $config->updates());

        $config = ProjectConfig::fromArray(self::minimal() + ['updates' => ['enabled' => true, 'auto_merge' => true, 'deploy' => ['dev', 'prod', 'dev']]]);
        self::assertSame(['enabled' => true, 'auto_merge' => true, 'major' => true, 'deploy' => ['dev', 'prod']], $config->updates());
    }

    /**
     * @param list<string>         $deploy
     * @param array<string, mixed> $expected
     */
    #[DataProvider('updateFlows')]
    public function testUpdatesStartFromTheBranchThatGoesLive(?string $live, ?string $development, array $deploy, array $expected): void
    {
        $config = ProjectConfig::fromArray(self::minimal() + [
            'environments' => ['dev' => ['type' => 'development', 'branch' => $development], 'prod' => ['type' => 'production', 'branch' => $live]],
            'updates' => ['enabled' => true, 'auto_merge' => true, 'deploy' => $deploy],
        ]);
        self::assertSame(array_combine(['branch', 'development', 'deploy', 'deploy_development'], $expected), $config->updateFlow());
    }

    /**
     * @return iterable<string, array{?string, ?string, list<string>, list<mixed>}>
     */
    public static function updateFlows(): iterable
    {
        yield 'no branches: one branch for everything' => [null, null, ['dev', 'prod'], [null, null, ['dev', 'prod'], []]];
        yield 'like a hotfix' => ['main', 'dev', ['dev', 'prod'], ['main', 'dev', ['prod'], ['dev']]];
        yield 'development is not deployed' => ['main', 'dev', ['prod'], ['main', 'dev', ['prod'], []]];
        yield 'waiting for the next release' => ['main', 'dev', ['dev'], ['dev', 'dev', ['dev'], ['dev']]];
        yield 'only production has a branch' => ['live', null, ['dev', 'prod'], ['live', null, ['dev', 'prod'], []]];
    }

    /**
     * @param array<string, mixed> $environments
     */
    #[DataProvider('invalidBranches')]
    public function testInvalidBranchesAreRefused(array $environments): void
    {
        $this->expectException(ConfigException::class);
        ProjectConfig::fromArray(self::minimal() + ['environments' => $environments]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidBranches(): iterable
    {
        yield 'an option for git' => [['prod' => ['branch' => '--force']]];
        yield 'a range' => [['prod' => ['branch' => 'a..b']]];
        yield 'not a word' => [['prod' => ['branch' => true]]];
        yield 'one branch for two' => [['prod' => ['branch' => 'main'], 'dev' => ['branch' => 'main']]];
    }

    public function testReleasesAreOnFromVersionOne(): void
    {
        self::assertSame(['enabled' => true, 'major' => 1], ProjectConfig::fromArray(self::minimal())->releases());
        self::assertSame(['enabled' => false, 'major' => 3], ProjectConfig::fromArray(self::minimal() + ['releases' => ['enabled' => false, 'major' => 3]])->releases());
        $this->expectException(ConfigException::class);
        ProjectConfig::fromArray(self::minimal() + ['releases' => ['major' => '2.1']])->releases();
    }

    /**
     * @param array<string, mixed> $updates
     */
    #[DataProvider('invalidUpdates')]
    public function testInvalidUpdateSettingsAreRefused(array $updates): void
    {
        $this->expectException(ConfigException::class);
        ProjectConfig::fromArray(self::minimal() + ['updates' => $updates])->updates();
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidUpdates(): iterable
    {
        yield 'a word instead of true or false' => [['enabled' => true, 'auto_merge' => 'no']];
        yield 'an environment that is not declared' => [['deploy' => ['staging']]];
        yield 'a preview' => [['deploy' => ['pr-1']]];
    }

    public function testVisualComparisonIsOffUntilAProjectTurnsItOn(): void
    {
        $config = ProjectConfig::fromArray(self::minimal());
        self::assertSame(['enabled' => false, 'paths' => ['/'], 'ignore' => [], 'max_diff_pixels' => 100], $config->visual());
        self::assertFalse($config->refreshBeforeDeploy('dev'));
        self::assertSame('dev', $config->developmentEnvironment());

        $config = ProjectConfig::fromArray(self::minimal() + [
            'visual' => ['enabled' => true, 'paths' => ['/', '/a?b=c', '/'], 'ignore' => ['.block > p'], 'max_diff_pixels' => 5],
            'deploy' => ['refresh' => true],
        ]);
        self::assertSame(['enabled' => true, 'paths' => ['/', '/a?b=c'], 'ignore' => ['.block > p'], 'max_diff_pixels' => 5], $config->visual());
        // Only development environments are ever overwritten.
        self::assertTrue($config->refreshBeforeDeploy('dev'));
        self::assertFalse($config->refreshBeforeDeploy('prod'));
        self::assertFalse($config->refreshBeforeDeploy('pr-1'));
    }

    /**
     * @param array<string, mixed> $visual
     */
    #[DataProvider('invalidVisual')]
    public function testInvalidVisualSettingsAreRefused(array $visual): void
    {
        $this->expectException(ConfigException::class);
        ProjectConfig::fromArray(self::minimal() + ['visual' => $visual])->visual();
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidVisual(): iterable
    {
        yield 'a word instead of true or false' => [['enabled' => 'yes']];
        yield 'another site' => [['paths' => ['https://example.org/']]];
        yield 'another site without a scheme' => [['paths' => ['//example.org/']]];
        yield 'more than a selector' => [['ignore' => ['p{} body']]];
        yield 'a negative number of pixels' => [['max_diff_pixels' => -1]];
    }
}
