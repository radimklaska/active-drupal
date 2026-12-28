<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Service;

use ActiveDrupal\Config\ProjectConfig;
use ActiveDrupal\Host\Shell;
use ActiveDrupal\Service\BranchProtection;
use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\TestCase;

final class BranchProtectionTest extends TestCase
{
    use TempDirTrait {
        tearDown as private removeTempDir;
    }

    private string $path = '';

    /** A stand-in for GitHub: a file with the rules of each branch that exists. */
    protected function setUp(): void
    {
        $this->path = (string) getenv('PATH');
        $directory = $this->tempDir();
        file_put_contents($directory . '/default', 'main');
        file_put_contents($directory . '/gh', "#!/bin/bash\ncd " . escapeshellarg($directory) . "\n" . <<<'SH'
            echo "$*" >> calls
            for word in "$@"; do
              case "$word" in
                */rulesets)
                  [ ! -f read-only ] || exit 1
                  body="$(cat)"
                  printf '%s\n' "$body" >> rulesets
                  branch="$(jq -r '.conditions.ref_name.include[0] | ltrimstr("refs/heads/")' <<< "$body")"
                  jq -c --argjson new "$(jq -c .rules <<< "$body")" '. + $new' "rules-$branch" > new && mv new "rules-$branch"
                  exit ;;
                */rules/branches/*) cat "rules-${word##*/}"; exit ;;
                */branches/*) [ -f "rules-${word##*/}" ]; exit ;;
                default_branch=*) [ ! -f read-only ] && printf '%s' "${word#*=}" > default; exit ;;
              esac
            done
            cat default
            SH);
        chmod($directory . '/gh', 0755);
        putenv('PATH=' . $directory . ':' . $this->path);
    }

    protected function tearDown(): void
    {
        putenv('PATH=' . $this->path);
        $this->removeTempDir();
    }

    private function config(): ProjectConfig
    {
        return ProjectConfig::fromArray(['project' => 'site', 'domain' => 'example.org', 'environments' => [
            'prod' => ['type' => 'production', 'branch' => 'main'],
            'dev' => ['type' => 'development', 'branch' => 'dev'],
        ]]);
    }

    private function protection(): BranchProtection
    {
        return new BranchProtection(new Shell(), $this->tempDir());
    }

    public function testAddsOnlyWhatIsMissing(): void
    {
        // Somebody protected main from deletion already.
        file_put_contents($this->tempDir() . '/rules-main', '[{"type":"deletion"}]');
        file_put_contents($this->tempDir() . '/rules-dev', '[]');

        self::assertSame(['main' => 'updated', 'dev' => 'updated'], $this->protection()->protect($this->config()));

        $rulesets = array_map(static fn (string $line): array => json_decode($line, true), file($this->tempDir() . '/rulesets') ?: []);
        self::assertSame(['non_fast_forward', 'pull_request'], array_column($rulesets[0]['rules'], 'type'));
        self::assertSame(['merge'], $rulesets[0]['rules'][1]['parameters']['allowed_merge_methods']);
        // The updates push to development, so it must not need a pull request.
        self::assertSame(['deletion', 'non_fast_forward'], array_column($rulesets[1]['rules'], 'type'));

        self::assertSame(['main' => 'kept', 'dev' => 'kept'], $this->protection()->protect($this->config()));
        self::assertCount(2, file($this->tempDir() . '/rulesets') ?: []);
    }

    public function testSaysWhatItCouldNotDo(): void
    {
        file_put_contents($this->tempDir() . '/rules-main', '[]');
        touch($this->tempDir() . '/read-only');
        self::assertSame(['main' => 'failed', 'dev' => 'absent'], $this->protection()->protect($this->config()));
        self::assertSame('failed', $this->protection()->makeDefault('dev', 'main'));
    }

    public function testDevelopmentBecomesTheDefaultBranchOnce(): void
    {
        self::assertSame('updated', $this->protection()->makeDefault('dev', 'main'));
        self::assertSame('kept', $this->protection()->makeDefault('dev', 'main'));
        file_put_contents($this->tempDir() . '/default', 'somebodys-choice');
        self::assertSame('kept', $this->protection()->makeDefault('dev', 'main'));
    }
}
