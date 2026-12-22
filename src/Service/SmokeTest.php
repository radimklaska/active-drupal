<?php

declare(strict_types=1);

namespace ActiveDrupal\Service;

/**
 * Requests a page of the deployed site and checks the answer.
 */
class SmokeTest
{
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
                sleep(min(3 * $attempt, 10));
            }
        }

        return $problem;
    }

    /**
     * @param array{user: string, password: string}|null $auth
     */
    protected function request(string $url, ?array $auth, int $expectedStatus, string $contains, bool $verifyTls): ?string
    {
        $headers = ['User-Agent: active-drupal-smoke-test', 'Cache-Control: no-cache', 'Accept: text/html,*/*'];
        if ($auth !== null) {
            $headers[] = 'Authorization: Basic ' . base64_encode($auth['user'] . ':' . $auth['password']);
        }
        $context = stream_context_create([
            'http' => ['method' => 'GET', 'header' => implode("\r\n", $headers), 'timeout' => 45, 'ignore_errors' => true, 'follow_location' => 1, 'max_redirects' => 4],
            'ssl' => ['verify_peer' => $verifyTls, 'verify_peer_name' => $verifyTls],
        ]);
        $error = null;
        set_error_handler(static function (int $severity, string $message) use (&$error): bool {
            $error = $message;

            return true;
        });
        try {
            $body = file_get_contents($url, false, $context);
        } finally {
            restore_error_handler();
        }
        if ($body === false) {
            return sprintf('No answer from %s: %s', $url, $error ?? 'unknown error');
        }
        $status = 0;
        // PHP 8.4 added the function; older versions only fill the local variable.
        $responseHeaders = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        foreach ($responseHeaders as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $matches) === 1) {
                $status = (int) $matches[1];
            }
        }
        if ($status !== $expectedStatus) {
            return sprintf('%s answered with HTTP %d, expected %d.', $url, $status, $expectedStatus);
        }
        if ($contains !== '' && !str_contains($body, $contains)) {
            return sprintf('%s answered with HTTP %d but the page does not contain "%s".', $url, $status, $contains);
        }

        return null;
    }
}
