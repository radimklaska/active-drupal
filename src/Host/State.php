<?php

declare(strict_types=1);

namespace ActiveDrupal\Host;

/**
 * Small JSON record of what happened to an environment (deploys, backups, syncs).
 */
final class State
{
    private const MAX_DEPLOYMENTS = 30;

    /** @var array<string, mixed> */
    private array $data;

    public function __construct(private readonly string $file)
    {
        $this->data = [];
        if (is_file($file)) {
            $decoded = json_decode((string) file_get_contents($file), true);
            $this->data = is_array($decoded) ? $decoded : [];
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value): self
    {
        $this->data[$key] = $value;

        return $this;
    }

    /**
     * @param array<string, mixed> $entry
     */
    public function addDeployment(array $entry): self
    {
        $deployments = $this->deployments();
        $deployments[] = $entry + ['at' => self::now()];
        $this->data['deployments'] = array_slice($deployments, -self::MAX_DEPLOYMENTS);

        return $this;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function deployments(): array
    {
        $deployments = $this->data['deployments'] ?? [];

        return is_array($deployments) ? array_values($deployments) : [];
    }

    /**
     * The last successfully deployed release other than $current, newest first.
     */
    public function previousSuccessful(?string $current): ?string
    {
        foreach (array_reverse($this->deployments()) as $deployment) {
            $release = $deployment['release'] ?? null;
            if (($deployment['result'] ?? null) === 'ok' && is_string($release) && $release !== $current) {
                return $release;
            }
        }

        return null;
    }

    public function save(): void
    {
        $directory = dirname($this->file);
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        $temporary = $this->file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($temporary, json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
        chmod($temporary, 0600);
        rename($temporary, $this->file);
    }

    public static function now(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }
}
