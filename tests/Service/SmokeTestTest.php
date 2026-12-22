<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Service;

use ActiveDrupal\Service\SmokeTest;
use PHPUnit\Framework\TestCase;

final class SmokeTestTest extends TestCase
{
    /**
     * @param array<string, array{status: int, location?: ?string, body?: string, error?: ?string}> $pages
     */
    private function smoke(array $pages): SmokeTest
    {
        return new class($pages) extends SmokeTest {
            /** @var list<array{url: string, auth: bool}> */
            public array $requests = [];

            public function __construct(private readonly array $pages)
            {
            }

            protected function fetch(string $url, ?array $auth, bool $verifyTls): array
            {
                $this->requests[] = ['url' => $url, 'auth' => $auth !== null];

                return ($this->pages[$url] ?? ['status' => 404]) + ['location' => null, 'body' => '', 'error' => null];
            }

            protected function pause(int $seconds): void
            {
            }
        };
    }

    public function testPassesOnTheExpectedStatusAndText(): void
    {
        $smoke = $this->smoke(['https://example.com/' => ['status' => 200, 'body' => '<title>Welcome</title>']]);

        self::assertNull($smoke->check('https://example.com/', null, 200, 'Welcome'));
        self::assertStringContainsString('does not contain "Missing"', (string) $smoke->check('https://example.com/', null, 200, 'Missing', 2));
        self::assertStringContainsString('HTTP 404, expected 200', (string) $smoke->check('https://example.com/nothing', null, 200, '', 1));
    }

    public function testRetriesBeforeGivingUp(): void
    {
        $smoke = $this->smoke(['https://example.com/' => ['status' => 503]]);

        self::assertNotNull($smoke->check('https://example.com/', null, 200, '', 3));
        self::assertCount(3, $smoke->requests);
    }

    public function testFollowsRedirectsOnTheSameSiteWithCredentials(): void
    {
        $smoke = $this->smoke([
            'https://dev.example.com/' => ['status' => 302, 'location' => '/en'],
            'https://dev.example.com/en' => ['status' => 200],
        ]);

        self::assertNull($smoke->check('https://dev.example.com/', ['user' => 'u', 'password' => 'p']));
        self::assertSame([true, true], array_column($smoke->requests, 'auth'));
    }

    public function testCredentialsAreNotSentToAnotherSite(): void
    {
        $smoke = $this->smoke([
            'https://dev.example.com/' => ['status' => 302, 'location' => 'https://elsewhere.example.net/landing'],
            'https://elsewhere.example.net/landing' => ['status' => 200],
        ]);

        self::assertNull($smoke->check('https://dev.example.com/', ['user' => 'u', 'password' => 'p']));
        self::assertSame([
            ['url' => 'https://dev.example.com/', 'auth' => true],
            ['url' => 'https://elsewhere.example.net/landing', 'auth' => false],
        ], $smoke->requests);
    }

    public function testRefusesDowngradeAndEndlessRedirects(): void
    {
        $smoke = $this->smoke(['https://dev.example.com/' => ['status' => 301, 'location' => 'http://dev.example.com/']]);
        self::assertStringContainsString('unencrypted', (string) $smoke->check('https://dev.example.com/', ['user' => 'u', 'password' => 'p'], 200, '', 1));
        self::assertCount(1, $smoke->requests);

        $loop = $this->smoke(['https://dev.example.com/' => ['status' => 302, 'location' => '/']]);
        self::assertStringContainsString('redirects more than', (string) $loop->check('https://dev.example.com/', null, 200, '', 1));
    }

    public function testAnExpectedRedirectIsNotFollowed(): void
    {
        $smoke = $this->smoke(['https://example.com/' => ['status' => 301, 'location' => 'https://www.example.com/']]);

        self::assertNull($smoke->check('https://example.com/', null, 301));
        self::assertCount(1, $smoke->requests);
    }

    public function testOriginsAndRelativeLocations(): void
    {
        self::assertSame('https://example.com:443', SmokeTest::origin('https://EXAMPLE.com/a?b'));
        self::assertSame('http://example.com:8080', SmokeTest::origin('http://example.com:8080/'));
        self::assertNull(SmokeTest::origin('ftp://example.com/'));
        self::assertNull(SmokeTest::origin('file:///etc/passwd'));
        self::assertSame('https://example.com/b', SmokeTest::resolve('https://example.com/a/x', '/b'));
        self::assertSame('https://example.com/a/b', SmokeTest::resolve('https://example.com/a/x', 'b'));
        self::assertSame('https://other.example.com/', SmokeTest::resolve('https://example.com/', '//other.example.com/'));
        self::assertNull(SmokeTest::resolve('https://example.com/', 'javascript:alert(1)'));
        self::assertNull(SmokeTest::resolve('https://example.com/', 'file:///etc/passwd'));
    }

    public function testRejectsAddressesThatAreNotHttp(): void
    {
        self::assertStringContainsString('not an http(s) address', (string) $this->smoke([])->check('file:///etc/passwd', null, 200, '', 1));
    }
}
