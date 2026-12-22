<?php

declare(strict_types=1);

namespace ActiveDrupal\Service;

/**
 * Requests a page of the deployed site and checks the answer.
 */
class SmokeTest
{
    private const MAX_REDIRECTS = 4;

    /**
     * @param array{user: string, password: string}|null $auth HTTP basic credentials
     *
     * @return string|null null when the check passed, otherwise what went wrong
     */
    public function check(string $url, ?array $auth, int $expectedStatus = 200, string $contains = '', int $attempts = 5, bool $verifyTls = true): ?string
    {
        $problem = null;
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $problem = $this->request($url, $auth, $expectedStatus, $contains, $verifyTls);
            if ($problem === null) {
                return null;
            }
            if ($attempt < $attempts) {
                $this->pause(min(3 * $attempt, 10));
            }
        }

        return $problem;
    }

    /**
     * @param array{user: string, password: string}|null $auth
     */
    private function request(string $url, ?array $auth, int $expectedStatus, string $contains, bool $verifyTls): ?string
    {
        $origin = self::origin($url);
        if ($origin === null) {
            return sprintf('%s is not an http(s) address.', $url);
        }
        $current = $url;
        for ($hop = 0; ; $hop++) {
            // Credentials belong to the site under test only: they are never sent to another
            // scheme, host or port that a redirect may point at.
            $response = $this->fetch($current, self::origin($current) === $origin ? $auth : null, $verifyTls);
            if ($response['error'] !== null) {
                return sprintf('No answer from %s: %s', $current, $response['error']);
            }
            $location = $response['location'];
            if ($response['status'] === $expectedStatus || $location === null || !in_array($response['status'], [301, 302, 303, 307, 308], true)) {
                break;
            }
            if ($hop >= self::MAX_REDIRECTS) {
                return sprintf('%s redirects more than %d times.', $url, self::MAX_REDIRECTS);
            }
            $next = self::resolve($current, $location);
            if ($next === null) {
                return sprintf('%s redirects to an address that cannot be followed.', $current);
            }
            if (str_starts_with($current, 'https://') && !str_starts_with($next, 'https://')) {
                return sprintf('%s redirects from https to an unencrypted address.', $current);
            }
            $current = $next;
        }
        if ($response['status'] !== $expectedStatus) {
            return sprintf('%s answered with HTTP %d, expected %d.', $current, $response['status'], $expectedStatus);
        }
        if ($contains !== '' && !str_contains($response['body'], $contains)) {
            return sprintf('%s answered with HTTP %d but the page does not contain "%s".', $current, $response['status'], $contains);
        }

        return null;
    }

    /**
     * Performs one request without following redirects.
     *
     * @param array{user: string, password: string}|null $auth
     *
     * @return array{status: int, location: ?string, body: string, error: ?string}
     */
    protected function fetch(string $url, ?array $auth, bool $verifyTls): array
    {
        $headers = ['User-Agent: active-drupal-smoke-test', 'Cache-Control: no-cache', 'Accept: text/html,*/*'];
        if ($auth !== null) {
            $headers[] = 'Authorization: Basic ' . base64_encode($auth['user'] . ':' . $auth['password']);
        }
        $context = stream_context_create([
            'http' => ['method' => 'GET', 'header' => implode("\r\n", $headers), 'timeout' => 45, 'ignore_errors' => true, 'follow_location' => 0],
            'ssl' => ['verify_peer' => $verifyTls, 'verify_peer_name' => $verifyTls],
        ]);
        $error = null;
        set_error_handler(static function (int $severity, string $message) use (&$error): bool {
            $error = $message;

            return true;
        });
        try {
            $body = file_get_contents($url, false, $context);
            // PHP 8.4 added the function; older versions only fill the local variable.
            $responseHeaders = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        } finally {
            restore_error_handler();
        }
        if ($body === false) {
            return ['status' => 0, 'location' => null, 'body' => '', 'error' => $error ?? 'unknown error'];
        }
        $status = 0;
        $location = null;
        foreach ($responseHeaders as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $matches) === 1) {
                $status = (int) $matches[1];
            } elseif (stripos($header, 'Location:') === 0) {
                $location = trim(substr($header, 9));
            }
        }

        return ['status' => $status, 'location' => $location, 'body' => $body, 'error' => null];
    }

    protected function pause(int $seconds): void
    {
        sleep($seconds);
    }

    /**
     * Scheme, host and port of an http(s) address, e.g. "https://example.com:443".
     */
    public static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!is_array($parts) || !in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
            return null;
        }

        return sprintf('%s://%s:%d', $scheme, strtolower((string) $parts['host']), (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80)));
    }

    /**
     * Turns the value of a Location header into an absolute http(s) address.
     */
    public static function resolve(string $base, string $location): ?string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return self::origin($location) === null ? null : $location;
        }
        $origin = self::origin($base);
        $parts = parse_url($base);
        if ($origin === null || !is_array($parts) || $location === '' || preg_match('#^[a-z][a-z0-9+.-]*:#i', $location) === 1) {
            return null;
        }
        $authority = strtolower((string) $parts['scheme']) . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($location, '//')) {
            return strtolower((string) $parts['scheme']) . ':' . $location;
        }
        if ($location[0] === '/') {
            return $authority . $location;
        }
        $path = (string) ($parts['path'] ?? '/');

        return $authority . substr($path, 0, (int) strrpos($path, '/') + 1) . $location;
    }
}
