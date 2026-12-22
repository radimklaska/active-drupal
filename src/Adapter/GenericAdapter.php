<?php

declare(strict_types=1);

namespace ActiveDrupal\Adapter;

use ActiveDrupal\Config\Environment;

/**
 * For hosts where document roots are configured by hand.
 */
final class GenericAdapter implements HostAdapter
{
    public function linkRoute(Environment $environment, string $webDirectory): string
    {
        return sprintf('Point the document root of %s to %s (set once, by hand).', (string) $environment->host, $webDirectory);
    }

    public function unlinkRoute(Environment $environment): string
    {
        return sprintf('Remove the web server configuration of %s by hand.', (string) $environment->host);
    }

    public function environmentDefaults(): array
    {
        return [];
    }
}
