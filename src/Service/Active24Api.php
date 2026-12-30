<?php

declare(strict_types=1);

namespace ActiveDrupal\Service;

/**
 * The few calls the setup makes to the REST API of Active24.
 *
 * Docs: https://rest.active24.cz/docs (v1) and https://rest.active24.cz/v2/docs (v2).
 * The API has no calls for SSH consoles, SSH keys, certificates or the PHP version.
 */
final class Active24Api
{
    private const BASE = 'https://rest.active24.cz';

    /** @var \Closure(string, string, list<string>, ?string): array{int, string} */
    private readonly \Closure $transport;

    /**
     * @param (\Closure(string, string, list<string>, ?string): array{int, string})|null $transport
     *   method, address, headers, body => status, body
     */
    public function __construct(
        private readonly string $key,
        #[\SensitiveParameter]
        private readonly string $secret,
        ?\Closure $transport = null,
    ) {
        $this->transport = $transport ?? self::http(...);
    }

    /**
     * @return array<int, list<string>> the domains each hosting of the account serves, by hosting id
     */
    public function hostings(): array
    {
        $hostings = [];
        foreach ($this->items($this->request('GET', '/v1/user/self/hosting')) as $hosting) {
            $id = (int) ($hosting['id'] ?? 0);
            if ($id > 0) {
                $hostings[$id] = array_values(array_filter(array_map(
                    static fn (array $host): string => (string) ($host['domain'] ?? ''),
                    $this->items($this->request('GET', "/v1/user/self/hosting/$id/vhost")),
                )));
            }
        }

        return $hostings;
    }

    public function assignDomain(int $hosting, string $domain): void
    {
        $this->request('POST', "/v2/service/$hosting/assign-domain", ['domain' => $domain]);
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<mixed>
     */
    private function request(string $method, string $path, ?array $body = null): array
    {
        $time = time();
        $date = gmdate('Ymd\THis\Z', $time);
        // The secret signs the request and is never sent.
        $signature = hash_hmac('sha1', "$method $path $time", $this->secret);
        [$status, $answer] = ($this->transport)($method, self::BASE . $path, [
            'Authorization: Basic ' . base64_encode($this->key . ':' . $signature),
            'Accept: application/json',
            'Content-Type: application/json',
            // The first version of the API reads one, the second version the other.
            'Date: ' . $date,
            'X-Date: ' . $date,
        ], $body === null ? null : (string) json_encode($body));
        $data = json_decode($answer, true);
        // Some changes that failed are answered with HTTP 200 and an error in the body.
        if ($status < 200 || $status > 299 || (is_array($data) && ($data['status'] ?? null) === 'error')) {
            $message = is_array($data) && is_string($data['message'] ?? null) ? ': ' . mb_substr($data['message'], 0, 200) : '';
            if ($status === 401 || $status === 403) {
                $message .= '. Check the API key and secret.';
            }
            throw new \RuntimeException(sprintf('Active24 refused "%s %s" (HTTP %d)%s', $method, $path, $status, $message));
        }

        return is_array($data) ? $data : [];
    }

    /**
     * Lists come either as an array or wrapped as {"items": [...]}.
     *
     * @param array<mixed> $answer
     *
     * @return list<array<string, mixed>>
     */
    private function items(array $answer): array
    {
        return array_values(array_filter(is_array($answer['items'] ?? null) ? $answer['items'] : $answer, is_array(...)));
    }

    /**
     * @param list<string> $headers
     *
     * @return array{int, string}
     */
    private static function http(string $method, string $url, array $headers, ?string $body): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $body ?? '',
            'timeout' => 60,
            'ignore_errors' => true,
            'follow_location' => 0,
        ]]);
        $stream = @fopen($url, 'r', false, $context);
        $answer = $stream === false ? false : stream_get_contents($stream);
        if ($stream === false || $answer === false) {
            throw new \RuntimeException('No answer from ' . parse_url($url, PHP_URL_HOST) . '.');
        }
        $lines = (array) (stream_get_meta_data($stream)['wrapper_data'] ?? []);
        fclose($stream);
        preg_match('#^HTTP/\S+\s+(\d{3})#', (string) ($lines[0] ?? ''), $matches);

        return [(int) ($matches[1] ?? 0), $answer];
    }
}
