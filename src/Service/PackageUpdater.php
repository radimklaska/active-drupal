<?php

declare(strict_types=1);

namespace ActiveDrupal\Service;

use Symfony\Component\Process\Process;

/**
 * Decides which Composer packages an update moves, and writes composer.json and composer.lock.
 *
 * Nothing is installed: "composer install" does that afterwards, from the lock file.
 */
final class PackageUpdater
{
    /** Everything the project allows, without a new major version of a package it asks for. */
    public const COMPATIBLE = 'compatible';

    /** Only what is needed to get rid of known vulnerabilities. */
    public const SECURITY = 'security';

    /** New major versions of the packages the project asks for. */
    public const MAJOR = 'major';

    /**
     * Composer refuses packages with known vulnerabilities. One without a fixed release would
     * hold back everything else. Malware stays blocked.
     */
    private const ALLOW_VULNERABLE = ['COMPOSER_POLICY_ADVISORIES_BLOCK' => '0'];

    private const CORE = 'drupal/core';

    private string $lastError = '';

    /**
     * @param \Closure(string): void $log
     */
    public function __construct(
        private readonly string $directory,
        private readonly \Closure $log,
        private readonly string $composer = 'composer',
    ) {
    }

    /**
     * @return array{changed: bool, updated: list<array{package: string, from: string, to: string}>, blocked: list<array{package: string, from: string, to: string, by: list<array{package: string, version: string, allows: string}>, details: string}>}
     */
    public function update(string $kind): array
    {
        $before = $this->files();
        $result = match ($kind) {
            self::COMPATIBLE => $this->updateCompatible(),
            self::SECURITY => $this->updateSecurity(),
            self::MAJOR => $this->updateMajor(),
            default => throw new \InvalidArgumentException(sprintf('Unknown kind of update: %s.', $kind)),
        };

        $after = $this->files();
        $changed = $after[0] !== $before[0] || self::installed($after[1]) !== self::installed($before[1]);
        if (!$changed && $after !== $before) {
            ($this->log)('Only the information about packages in composer.lock changed, such as a date. That is no update, so it stays as it was.');
            $this->restore($before);
        }

        return ['changed' => $changed] + $result;
    }

    /**
     * @return array{updated: list<never>, blocked: list<never>}
     */
    private function updateCompatible(): array
    {
        $arguments = ['update', '--with-all-dependencies', ...$this->belowNextMajor()];
        if (!$this->resolve($arguments, [])) {
            ($this->log)('Trying again and allowing packages with known vulnerabilities, because a fixed release may not exist yet.');
            if (!$this->resolve($arguments, self::ALLOW_VULNERABLE)) {
                throw new \RuntimeException("Composer found no way to update the packages.\n" . $this->lastError);
            }
        }

        return ['updated' => [], 'blocked' => []];
    }

    /**
     * @return array{updated: list<never>, blocked: list<never>}
     */
    private function updateSecurity(): array
    {
        $nothing = ['updated' => [], 'blocked' => []];
        $advisories = $this->advisories();
        if ($advisories === []) {
            return $nothing;
        }
        $vulnerable = array_keys($advisories);
        ($this->log)('Packages with known vulnerabilities: ' . implode(', ', $vulnerable));

        // drupal/core-recommended pins core and many libraries, so a fix may need a new release of it.
        $withCore = array_values(array_unique([...$vulnerable, ...$this->corePackages()]));
        $attempts = [[$vulnerable, true], [$vulnerable, false], [$withCore, true], [$withCore, false]];
        $original = $this->files();
        $best = $original;
        $fewest = self::count($advisories);
        foreach ($attempts as [$packages, $patchOnly]) {
            $this->restore($original);
            $arguments = ['update', ...$packages, '--with-all-dependencies', '--minimal-changes', ...($patchOnly ? ['--patch-only'] : []), ...$this->belowNextMajor()];
            if (!$this->resolve($arguments, self::ALLOW_VULNERABLE)) {
                continue;
            }
            $remaining = self::count($this->advisories());
            if ($remaining < $fewest) {
                $fewest = $remaining;
                $best = $this->files();
            }
            if ($remaining === 0) {
                break;
            }
        }
        $this->restore($best);

        return $nothing;
    }

    /**
     * @return array{updated: list<array{package: string, from: string, to: string}>, blocked: list<array{package: string, from: string, to: string, by: list<array{package: string, version: string, allows: string}>, details: string}>}
     */
    private function updateMajor(): array
    {
        $pending = $this->majorReleases();
        $updated = [];
        // Some only fit together, such as Drupal core and Drush, so begin with all of them.
        if (count($pending) > 1 && $this->raise($pending)) {
            $updated = $pending;
            $pending = [];
        }
        do {
            $progress = false;
            foreach ($pending as $name => $release) {
                if ($this->raise([$name => $release])) {
                    $updated[$name] = $release;
                    unset($pending[$name]);
                    $progress = true;
                }
            }
        } while ($progress && $pending !== []);

        $describe = static fn (string $name, array $release): array => ['package' => $name, 'from' => $release['from'], 'to' => $release['to']];
        $blocked = [];
        foreach ($pending as $name => $release) {
            // The reason has to fit the state that the others left behind.
            $this->raise([$name => $release]);
            $details = $this->lastError;
            $blocked[] = $describe($name, $release) + ['by' => $this->blockers($name, $release), 'details' => $details];
        }

        return ['updated' => array_map($describe, array_keys($updated), array_values($updated)), 'blocked' => $blocked];
    }

    /**
     * New major versions of what composer.json asks for. The packages of Drupal core move as one.
     *
     * @return array<string, array{from: string, to: string, packages: list<string>}>
     */
    private function majorReleases(): array
    {
        $process = $this->composer(['outdated', '--direct', '--locked', '--major-only', '--format=json'], self::ALLOW_VULNERABLE);
        $data = json_decode($process->getOutput(), true);
        if (!$process->isSuccessful() || !is_array($data)) {
            throw new \RuntimeException("Composer could not list the new major versions.\n" . $process->getErrorOutput());
        }
        $releases = [];
        foreach ($data['locked'] ?? [] as $package) {
            $to = ltrim((string) ($package['latest'] ?? ''), 'v');
            $from = ltrim((string) $package['version'], 'v');
            // A preview of the next major version is not a release yet.
            if (preg_match('/^\d+(\.\d+)+$/D', $to) !== 1 || preg_match('/^\d/', $from) !== 1 || version_compare($to, $from, '<=')) {
                continue;
            }
            $name = self::isCore($package['name']) ? self::CORE : $package['name'];
            $releases[$name] ??= ['from' => $from, 'to' => $to, 'packages' => []];
            $releases[$name]['packages'][] = $package['name'];
        }

        return $releases;
    }

    /**
     * Moves packages to a new major version, or leaves the files as they were.
     *
     * @param array<string, array{from: string, to: string, packages: list<string>}> $releases
     */
    private function raise(array $releases): bool
    {
        $before = $this->files();
        $development = array_keys($this->json('composer.json')['require-dev'] ?? []);
        $constraints = ['require' => [], 'require-dev' => []];
        $packages = [];
        foreach ($releases as $release) {
            [$major, $minor] = explode('.', $release['to']);
            foreach ($release['packages'] as $package) {
                $constraints[in_array($package, $development, true) ? 'require-dev' : 'require'][] = sprintf('%s:^%s.%s', $package, $major, $minor);
                $packages[] = $package;
            }
        }
        if (isset($releases[self::CORE])) {
            // A module may need a newer release for the new core.
            $packages[] = 'drupal/*';
        }
        foreach ($constraints as $section => $list) {
            if ($list === []) {
                continue;
            }
            $process = $this->composer(['require', ...($section === 'require-dev' ? ['--dev'] : []), '--no-update', ...$list], self::ALLOW_VULNERABLE);
            if (!$process->isSuccessful()) {
                $this->lastError = trim($process->getErrorOutput());
                $this->restore($before);

                return false;
            }
        }
        if ($this->resolve(['update', ...$packages, '--with-all-dependencies', '--minimal-changes'], self::ALLOW_VULNERABLE)) {
            return true;
        }
        $this->restore($before);

        return false;
    }

    /**
     * Installed packages that do not allow a release.
     *
     * @param array{from: string, to: string, packages: list<string>} $release
     *
     * @return list<array{package: string, version: string, allows: string}>
     */
    private function blockers(string $name, array $release): array
    {
        // The exit code only says whether there are any.
        $output = $this->composer(['prohibits', '--locked', $name, $release['to']], self::ALLOW_VULNERABLE)->getOutput();
        $pattern = '/^(?<package>\S+\/\S+)\s+(?<version>\S+)\s+requires\s+' . preg_quote($name, '/') . ' \((?<allows>.*)\)\s*$/m';
        preg_match_all($pattern, $output, $matches, PREG_SET_ORDER);
        $root = $this->json('composer.json')['name'] ?? '__root__';
        $blockers = [];
        foreach ($matches as $match) {
            if ($match['package'] === $root || $match['version'] === '-' || ($name === self::CORE && self::isCore($match['package']))) {
                continue;
            }
            $blockers[] = ['package' => $match['package'], 'version' => $match['version'], 'allows' => $match['allows']];
        }

        return $blockers;
    }

    /**
     * Keeps the packages that composer.json asks for, and everything of Drupal, on their major
     * version when the constraints of the project are wide enough to allow the next one.
     *
     * @return list<string>
     */
    private function belowNextMajor(): array
    {
        $project = $this->json('composer.json');
        $direct = ($project['require'] ?? []) + ($project['require-dev'] ?? []);
        $arguments = [];
        foreach ($this->locked() as $name => $version) {
            if ((isset($direct[$name]) || str_starts_with($name, 'drupal/')) && preg_match('/^v?(\d+)\.\d/', $version, $match) === 1) {
                $arguments[] = sprintf('--with=%s:<%d', $name, (int) $match[1] + 1);
            }
        }

        return $arguments;
    }

    /**
     * @return array<string, list<string>> Ids of the known vulnerabilities of each package in composer.lock.
     */
    private function advisories(): array
    {
        // The exit code only says whether there are any.
        $process = $this->composer(['audit', '--locked', '--no-dev', '--format=json']);
        $data = json_decode($process->getOutput(), true);
        if (!is_array($data) || !is_array($data['advisories'] ?? null)) {
            throw new \RuntimeException("Composer could not look up known vulnerabilities.\n" . $process->getErrorOutput());
        }

        return array_map(static fn (array $list): array => array_values(array_column($list, 'advisoryId')), $data['advisories']);
    }

    /**
     * @param array<string, list<string>> $advisories
     */
    private static function count(array $advisories): int
    {
        return array_sum(array_map(count(...), $advisories));
    }

    private static function isCore(string $package): bool
    {
        return $package === self::CORE || str_starts_with($package, self::CORE . '-');
    }

    /**
     * @return list<string>
     */
    private function corePackages(): array
    {
        return array_values(array_filter(array_keys($this->locked()), self::isCore(...)));
    }

    /**
     * What Composer installs from a lock file, without what the file only tells about the packages.
     *
     * @return array<string, array<string, array{mixed, mixed, mixed}>>
     */
    private static function installed(string $lock): array
    {
        $lock = json_decode($lock, true, 512, JSON_THROW_ON_ERROR);
        $installed = [];
        foreach (['packages', 'packages-dev'] as $section) {
            $installed[$section] = [];
            foreach ($lock[$section] ?? [] as $package) {
                $installed[$section][$package['name']] = [$package['version'], $package['source'] ?? null, $package['dist'] ?? null];
            }
            ksort($installed[$section]);
        }

        return $installed;
    }

    /**
     * @return array<string, string>
     */
    private function locked(): array
    {
        $lock = $this->json('composer.lock');

        return array_column([...($lock['packages'] ?? []), ...($lock['packages-dev'] ?? [])], 'version', 'name');
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $env
     */
    private function resolve(array $arguments, array $env): bool
    {
        $process = $this->composer([...$arguments, '--no-install', '--no-audit', '--no-progress'], $env);
        ($this->log)(trim($process->getErrorOutput()));
        $this->lastError = $process->isSuccessful() ? '' : trim($process->getErrorOutput());

        return $process->isSuccessful();
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $env
     */
    private function composer(array $arguments, array $env = []): Process
    {
        ($this->log)('$ composer ' . implode(' ', $arguments));
        $process = new Process([$this->composer, ...$arguments, '--no-interaction', '--no-ansi'], $this->directory, $env, null, 600);
        $process->run();

        return $process;
    }

    /**
     * @return array{string, string}
     */
    private function files(): array
    {
        return [$this->read('composer.json'), $this->read('composer.lock')];
    }

    /**
     * @param array{string, string} $files
     */
    private function restore(array $files): void
    {
        file_put_contents($this->directory . '/composer.json', $files[0]);
        file_put_contents($this->directory . '/composer.lock', $files[1]);
    }

    private function read(string $file): string
    {
        $path = $this->directory . '/' . $file;
        $content = is_file($path) ? file_get_contents($path) : false;
        if ($content === false) {
            throw new \RuntimeException(sprintf('%s cannot be read.', $path));
        }

        return $content;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(string $file): array
    {
        return json_decode($this->read($file), true, 512, JSON_THROW_ON_ERROR);
    }
}
