<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Support;

use ActiveDrupal\Service\SmokeTest;

/**
 * Answers smoke tests from a list instead of the network.
 */
final class FakeSmoke extends SmokeTest
{
    /** @var list<string|null> results to return, in order; the last one repeats */
    public array $results = [null];

    /** @var list<array{url: string, auth: ?array{user: string, password: string}}> */
    public array $calls = [];

    public function check(string $url, ?array $auth, int $expectedStatus = 200, string $contains = '', int $attempts = 5, bool $verifyTls = true): ?string
    {
        $this->calls[] = ['url' => $url, 'auth' => $auth];

        return count($this->results) > 1 ? array_shift($this->results) : $this->results[0];
    }
}
