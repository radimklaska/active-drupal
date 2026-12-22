<?php

declare(strict_types=1);

namespace ActiveDrupal\Adapter;

use ActiveDrupal\Config\Environment;
use ActiveDrupal\Config\ProjectConfig;
use ActiveDrupal\Host\Layout;

/**
 * Active24 shared hosting.
 *
 * The domain's directory holds "web" (the domain itself) and "sub/<name>"
 * (served as <name>.<domain> as soon as it exists). Both may be symbolic
 * links, so an environment goes live by linking its "current/web" there.
 * Links are relative: they must stay valid wherever the provider mounts the
 * account's home directory.
 */
final class Active24Adapter implements HostAdapter
{
    private readonly string $domainDir;

    public function __construct(private readonly ProjectConfig $config, string $home)
    {
        $this->domainDir = $config->domainDir[0] === '/' ? $config->domainDir : rtrim($home, '/') . '/' . $config->domainDir;
    }

    /**
     * The path the web server serves for the environment, or null for a host name outside the domain.
     */
    public function routePath(Environment $environment): ?string
    {
        $host = $environment->host;
        if ($host === null) {
            return null;
        }
        if ($host === $this->config->domain) {
            return $this->domainDir . '/web';
        }
        $suffix = '.' . $this->config->domain;
        if (str_ends_with($host, $suffix)) {
            $label = substr($host, 0, -strlen($suffix));
            if (preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D', $label) === 1) {
                return $this->domainDir . '/sub/' . $label;
            }
        }

        return null;
    }

    public function linkRoute(Environment $environment, string $webDirectory): string
    {
        $route = $this->routePath($environment);
        if ($route === null) {
            return sprintf('%s is not a direct subdomain of %s: point it to %s in the hosting panel.', (string) $environment->host, $this->config->domain, $webDirectory);
        }
        if (!is_dir($this->domainDir)) {
            throw new \RuntimeException(sprintf('Domain directory %s does not exist. Check "host.domain_dir" and that the domain is assigned to the hosting.', $this->domainDir));
        }
        $target = Layout::relativePath(dirname($route), $webDirectory);
        if (is_link($route) && readlink($route) === $target) {
            return sprintf('%s already serves %s.', (string) $environment->host, $target);
        }
        if (!is_dir(dirname($route))) {
            mkdir(dirname($route), 0755, true);
        }
        $note = '';
        if (file_exists($route) && !is_link($route)) {
            // A real directory (for example the provider's placeholder page): keep it next to the link.
            $aside = $route . '.before-active-drupal-' . gmdate('Ymd-His');
            if (!rename($route, $aside)) {
                throw new \RuntimeException(sprintf('Cannot move the existing directory %s out of the way.', $route));
            }
            $note = sprintf(' The previous content was moved to %s.', basename($aside));
        }
        $temporary = $route . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (!symlink($target, $temporary) || !rename($temporary, $route)) {
            @unlink($temporary);
            throw new \RuntimeException(sprintf('Cannot link %s to %s.', $route, $target));
        }

        return sprintf('%s now serves %s.%s', (string) $environment->host, $target, $note);
    }

    public function unlinkRoute(Environment $environment): string
    {
        $route = $this->routePath($environment);
        if ($route === null || !is_link($route)) {
            return sprintf('No route to remove for %s.', (string) $environment->host);
        }
        unlink($route);

        return sprintf('%s is no longer served.', (string) $environment->host);
    }

    public function environmentDefaults(): array
    {
        // Requests arrive through the provider's proxy, which sets X-Forwarded-For.
        return ['reverse_proxy' => true];
    }
}
