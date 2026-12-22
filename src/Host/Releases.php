<?php

declare(strict_types=1);

namespace ActiveDrupal\Host;

use Symfony\Component\Filesystem\Filesystem;

/**
 * Lists, activates and prunes the releases of an environment.
 */
final class Releases
{
    private readonly Filesystem $filesystem;

    public function __construct(private readonly Layout $layout, ?Filesystem $filesystem = null)
    {
        $this->filesystem = $filesystem ?? new Filesystem();
    }

    /**
     * @return list<string> release ids, oldest first
     */
    public function all(string $env): array
    {
        $directory = $this->layout->releasesDir($env);
        if (!is_dir($directory)) {
            return [];
        }
        $ids = array_values(array_filter(
            scandir($directory) ?: [],
            static fn (string $entry): bool => ReleaseId::isValid($entry) && is_dir($directory . '/' . $entry)
        ));
        sort($ids, SORT_STRING);

        return $ids;
    }

    /**
     * The release the "current" link points to, or null when nothing is live.
     */
    public function current(string $env): ?string
    {
        $link = $this->layout->currentLink($env);
        if (!is_link($link)) {
            return null;
        }
        $id = basename((string) readlink($link));

        return ReleaseId::isValid($id) && is_dir($this->layout->releasesDir($env) . '/' . $id) ? $id : null;
    }

    /**
     * Checks that an uploaded release looks complete enough to go live.
     *
     * @return list<string> problems found; empty when the release is usable
     */
    public function problems(string $env, string $release): array
    {
        $directory = $this->layout->releaseDir($env, $release);
        if (!is_dir($directory)) {
            return [sprintf('Release directory %s does not exist.', $directory)];
        }
        $problems = [];
        foreach (['vendor/autoload.php', 'web/index.php', 'web/core/lib/Drupal.php', 'vendor/bin/drush'] as $required) {
            if (!file_exists($directory . '/' . $required)) {
                $problems[] = sprintf('Release %s is incomplete: %s is missing.', $release, $required);
            }
        }

        return $problems;
    }

    /**
     * Makes a release live by replacing the "current" link in one atomic step.
     */
    public function activate(string $env, string $release): void
    {
        $target = 'releases/' . ReleaseId::assertValid($release);
        if (!is_dir($this->layout->envDir($env) . '/' . $target)) {
            throw new \RuntimeException(sprintf('Cannot activate release %s: it does not exist.', $release));
        }
        $link = $this->layout->currentLink($env);
        if (is_dir($link) && !is_link($link)) {
            throw new \RuntimeException(sprintf('%s is a directory, expected a symbolic link.', $link));
        }
        $temporary = $link . '.' . bin2hex(random_bytes(4));
        if (!symlink($target, $temporary)) {
            throw new \RuntimeException(sprintf('Cannot create symbolic link %s', $temporary));
        }
        // rename() replaces an existing link atomically; a request sees the old or the new release, never none.
        if (!rename($temporary, $link)) {
            @unlink($temporary);
            throw new \RuntimeException(sprintf('Cannot switch %s to release %s', $link, $release));
        }
    }

    /**
     * Removes old releases, keeping the newest $keep plus every protected one.
     *
     * The live release is always protected.
     *
     * @param list<string|null> $protected
     *
     * @return list<string> ids of the removed releases
     */
    public function prune(string $env, int $keep, array $protected = []): array
    {
        $keep = max(1, $keep);
        $all = $this->all($env);
        $protectedIds = array_filter(array_merge($protected, [$this->current($env)]));
        $keepIds = array_unique(array_merge(array_slice($all, -$keep), $protectedIds));
        $removed = [];
        foreach ($all as $id) {
            if (in_array($id, $keepIds, true)) {
                continue;
            }
            $this->removeTree($this->layout->releaseDir($env, $id));
            $removed[] = $id;
        }

        return $removed;
    }

    /**
     * Deletes a directory tree, including files Drupal has made read-only.
     */
    public function removeTree(string $directory): void
    {
        if (!file_exists($directory) && !is_link($directory)) {
            return;
        }
        if (is_dir($directory) && !is_link($directory)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($iterator as $item) {
                if ($item->isDir() && !$item->isLink()) {
                    @chmod($item->getPathname(), 0700);
                }
            }
            @chmod($directory, 0700);
        }
        $this->filesystem->remove($directory);
    }
}
