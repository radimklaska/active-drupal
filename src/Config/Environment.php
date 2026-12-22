<?php

declare(strict_types=1);

namespace ActiveDrupal\Config;

/**
 * One environment of a project, as derived from the project configuration.
 */
final class Environment
{
    public const TYPE_PRODUCTION = 'production';
    public const TYPE_DEVELOPMENT = 'development';
    public const TYPE_PREVIEW = 'preview';
    public const TYPE_SCRATCH = 'scratch';

    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly ?string $host,
        public readonly string $databaseName,
    ) {
    }

    public function isProduction(): bool
    {
        return $this->type === self::TYPE_PRODUCTION;
    }

    /**
     * Whether the environment is reachable over HTTP.
     */
    public function hasRoute(): bool
    {
        return $this->host !== null;
    }

    public function url(): ?string
    {
        return $this->host === null ? null : 'https://' . $this->host;
    }
}
