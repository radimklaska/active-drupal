<?php

declare(strict_types=1);

namespace ActiveDrupal\Adapter;

use ActiveDrupal\Config\Environment;

/**
 * What differs between hosting providers: how a host name reaches a directory.
 */
interface HostAdapter
{
    /**
     * Makes the environment's host name serve the given web directory.
     *
     * @return string a one-line description of what was done or has to be done by hand
     */
    public function linkRoute(Environment $environment, string $webDirectory): string;

    /**
     * Stops serving the environment's host name.
     */
    public function unlinkRoute(Environment $environment): string;

    /**
     * Additional values for the environment file, e.g. reverse proxy settings.
     *
     * @return array<string, mixed>
     */
    public function environmentDefaults(): array;
}
