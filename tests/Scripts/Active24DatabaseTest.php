<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Scripts;

use ActiveDrupal\Tests\TempDirTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Which hosting of the account the script works with.
 */
final class Active24DatabaseTest extends TestCase
{
    use TempDirTrait;

    /**
     * Runs "exists" against a pretended provider.
     *
     * @param array<string, string> $answers path of the API => JSON
     * @param array<string, string> $env
     *
     * @return array{int, string}
     */
    private function exists(array $answers, array $env): array
    {
        $dir = $this->tempDir() . '/' . bin2hex(random_bytes(3));
        mkdir($dir . '/answers', 0755, true);
        foreach ($answers as $path => $json) {
            file_put_contents($dir . '/answers/' . str_replace('/', '_', $path), $json);
        }
        // Stands in for curl: writes the answer to the --output file and prints the status.
        file_put_contents($dir . '/curl', <<<'SH'
            #!/usr/bin/env bash
            while [ $# -gt 1 ]; do
              if [ "$1" = --output ]; then output="$2"; fi
              shift
            done
            path="${1#https://rest.active24.cz}"
            answer="$FAKE_ANSWERS/${path//\//_}"
            if [ -f "$answer" ]; then cat "$answer" > "$output"; printf 200; else printf '{}' > "$output"; printf 404; fi
            SH);
        chmod($dir . '/curl', 0755);
        $process = new Process(
            ['bash', dirname(__DIR__, 2) . '/scripts/active24-db.sh', 'exists', 'my_dev'],
            null,
            $env + [
                'PATH' => $dir . ':' . getenv('PATH'),
                'TMPDIR' => $dir,
                'FAKE_ANSWERS' => $dir . '/answers',
                'ACTIVE24_API_KEY' => 'key',
                'ACTIVE24_API_SECRET' => 'secret',
                'ACTIVE24_HOSTING_ID' => '',
                'ACTIVE24_DOMAIN' => '',
            ],
        );
        $process->run();

        return [(int) $process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    }

    /**
     * An account with two hostings; the database is on the second one.
     *
     * @return array<string, string>
     */
    private function twoHostings(string $secondDomain = 'example.com'): array
    {
        return [
            '/v1/user/self/hosting' => '{"items":[{"id":11},{"id":22}]}',
            '/v1/user/self/hosting/11/vhost' => '{"items":[{"id":1,"domain":"other.example"}]}',
            '/v1/user/self/hosting/22/vhost' => '{"items":[{"id":2,"domain":"' . $secondDomain . '"}]}',
            '/v1/user/self/hosting/11/db' => '{"items":[]}',
            '/v1/user/self/hosting/22/db' => '{"items":[{"id":5,"dbName":"my_dev"}]}',
        ];
    }

    public function testTheOnlyHostingIsUsed(): void
    {
        [$code, $output] = $this->exists([
            '/v1/user/self/hosting' => '{"items":[{"id":11}]}',
            '/v1/user/self/hosting/11/db' => '{"items":[{"id":5,"dbName":"my_dev"}]}',
        ], []);
        self::assertSame(0, $code, $output);
    }

    public function testTheHostingOfTheDomainIsUsed(): void
    {
        [$code, $output] = $this->exists($this->twoHostings(), ['ACTIVE24_DOMAIN' => 'example.com']);
        self::assertSame(0, $code, $output);

        [$code, $output] = $this->exists($this->twoHostings(), ['ACTIVE24_DOMAIN' => 'other.example']);
        self::assertSame(3, $code, $output);
    }

    public function testTheNamedHostingWins(): void
    {
        [$code, $output] = $this->exists($this->twoHostings(), ['ACTIVE24_DOMAIN' => 'example.com', 'ACTIVE24_HOSTING_ID' => '11']);
        self::assertSame(3, $code, $output);
    }

    public function testItStopsWhenTheHostingIsNotClear(): void
    {
        [$code, $output] = $this->exists($this->twoHostings(), []);
        self::assertSame(1, $code, $output);
        self::assertStringContainsString('set ACTIVE24_HOSTING_ID', $output);

        [$code, $output] = $this->exists($this->twoHostings(), ['ACTIVE24_DOMAIN' => 'unknown.example']);
        self::assertSame(1, $code, $output);
        self::assertStringContainsString('0 of them serve unknown.example', $output);

        [$code, $output] = $this->exists($this->twoHostings('other.example'), ['ACTIVE24_DOMAIN' => 'other.example']);
        self::assertSame(1, $code, $output);
        self::assertStringContainsString('2 of them serve other.example', $output);
    }
}
