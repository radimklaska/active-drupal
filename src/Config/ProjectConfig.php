<?php

declare(strict_types=1);

namespace ActiveDrupal\Config;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The project configuration read from active-drupal.yml.
 */
final class ProjectConfig
{
    public const FILE_NAME = 'active-drupal.yml';

    private const NAME_PATTERN = '/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/D';
    private const HOST_PATTERN = '/^(?=.{1,253}\z)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D';
    private const BRANCH_PATTERN = '#^[A-Za-z0-9][A-Za-z0-9._-]*(/[A-Za-z0-9][A-Za-z0-9._-]*)*$#D';
    private const ADAPTERS = ['active24', 'generic'];

    /**
     * @param array<string, array{type: string, host: ?string, branch: ?string}> $environments
     * @param array<string, mixed> $raw
     */
    private function __construct(
        public readonly string $project,
        public readonly string $domain,
        public readonly string $adapter,
        public readonly string $hostRoot,
        public readonly string $hostPhp,
        public readonly string $domainDir,
        private readonly array $environments,
        public readonly bool $previewsEnabled,
        public readonly int $previewsMax,
        public readonly int $previewsTtlDays,
        public readonly string $databasePrefix,
        public readonly string $databaseHost,
        public readonly int $databasePort,
        public readonly string $databaseType,
        public readonly string $databaseProvision,
        private readonly array $raw,
    ) {
    }

    public static function load(string $file): self
    {
        if (!is_file($file)) {
            throw new ConfigException(sprintf('Configuration file not found: %s', $file));
        }
        try {
            $data = Yaml::parseFile($file);
        } catch (ParseException $e) {
            throw new ConfigException(sprintf('Cannot parse %s: %s', $file, $e->getMessage()), 0, $e);
        }
        if (!is_array($data)) {
            throw new ConfigException(sprintf('%s must contain a YAML mapping.', $file));
        }

        return self::fromArray($data);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $project = self::requireString($data, 'project');
        if (preg_match(self::NAME_PATTERN, $project) !== 1 || strlen($project) > 40) {
            throw new ConfigException('"project" must use lower-case letters, digits and dashes, start with a letter and be at most 40 characters.');
        }
        $domain = strtolower(self::requireString($data, 'domain'));
        self::assertHostName($domain, 'domain');

        $host = self::section($data, 'host');
        $adapter = (string) ($host['adapter'] ?? 'active24');
        if (!in_array($adapter, self::ADAPTERS, true)) {
            throw new ConfigException(sprintf('"host.adapter" must be one of: %s.', implode(', ', self::ADAPTERS)));
        }
        $hostRoot = rtrim((string) ($host['root'] ?? 'active-drupal'), '/');
        self::assertSafePath($hostRoot, 'host.root');
        $hostPhp = (string) ($host['php'] ?? 'php');
        if (preg_match('#^[A-Za-z0-9_./-]+$#D', $hostPhp) !== 1) {
            throw new ConfigException('"host.php" must be a command name or path without spaces.');
        }
        $domainDir = rtrim((string) ($host['domain_dir'] ?? $domain), '/');
        self::assertSafePath($domainDir, 'host.domain_dir');

        $environments = [];
        $declared = self::section($data, 'environments');
        if ($declared === []) {
            $declared = ['prod' => ['type' => Environment::TYPE_PRODUCTION], 'dev' => ['type' => Environment::TYPE_DEVELOPMENT]];
        }
        $productionCount = 0;
        foreach ($declared as $name => $settings) {
            $name = EnvironmentName::assertValid((string) $name);
            if ($name === EnvironmentName::SCRATCH || EnvironmentName::previewNumber($name) !== null) {
                throw new ConfigException(sprintf('Environment name "%s" is reserved.', $name));
            }
            $settings = is_array($settings) ? $settings : [];
            $type = (string) ($settings['type'] ?? ($name === 'prod' ? Environment::TYPE_PRODUCTION : Environment::TYPE_DEVELOPMENT));
            if (!in_array($type, [Environment::TYPE_PRODUCTION, Environment::TYPE_DEVELOPMENT], true)) {
                throw new ConfigException(sprintf('"environments.%s.type" must be "production" or "development".', $name));
            }
            $productionCount += $type === Environment::TYPE_PRODUCTION ? 1 : 0;
            $envHost = isset($settings['host']) ? strtolower((string) $settings['host']) : null;
            if ($envHost !== null) {
                self::assertHostName($envHost, sprintf('environments.%s.host', $name));
            }
            $branch = $settings['branch'] ?? null;
            if ($branch !== null && (!is_string($branch) || preg_match(self::BRANCH_PATTERN, $branch) !== 1 || str_contains($branch, '..'))) {
                throw new ConfigException(sprintf('"environments.%s.branch" must be the name of a Git branch.', $name));
            }
            if ($branch !== null && in_array($branch, array_column($environments, 'branch'), true)) {
                throw new ConfigException(sprintf('Branch "%s" belongs to more than one environment.', $branch));
            }
            $environments[$name] = ['type' => $type, 'host' => $envHost, 'branch' => $branch];
        }
        if ($productionCount > 1) {
            throw new ConfigException('Only one environment may have type "production".');
        }

        $previews = self::section($data, 'previews');
        $database = self::section($data, 'database');
        $prefix = (string) ($database['prefix'] ?? str_replace('-', '_', $project));
        if (preg_match('/^[a-z][a-z0-9_]{0,23}$/D', $prefix) !== 1) {
            throw new ConfigException('"database.prefix" must use lower-case letters, digits and underscores, start with a letter and be at most 24 characters.');
        }
        $databaseHost = (string) ($database['host'] ?? 'localhost');
        if (preg_match('/^[A-Za-z0-9._-]+$/D', $databaseHost) !== 1) {
            throw new ConfigException('"database.host" must be a host name or an IP address.');
        }
        $provision = (string) ($database['provision'] ?? ($adapter === 'active24' ? 'active24' : 'manual'));
        if (!in_array($provision, ['active24', 'manual'], true)) {
            throw new ConfigException('"database.provision" must be "active24" or "manual".');
        }
        $databaseType = (string) ($database['type'] ?? 'mariadb114');
        if (preg_match('/^[a-z0-9]+$/D', $databaseType) !== 1) {
            throw new ConfigException('"database.type" must use lower-case letters and digits only.');
        }

        return new self(
            $project,
            $domain,
            $adapter,
            $hostRoot,
            $hostPhp,
            $domainDir,
            $environments,
            (bool) ($previews['enabled'] ?? true),
            self::intInRange($previews['max'] ?? 3, 0, 50, 'previews.max'),
            self::intInRange($previews['ttl_days'] ?? 14, 1, 365, 'previews.ttl_days'),
            $prefix,
            $databaseHost,
            self::intInRange($database['port'] ?? 3306, 1, 65535, 'database.port'),
            $databaseType,
            $provision,
            $data,
        );
    }

    /**
     * @return list<string> names of the environments declared in the file
     */
    public function declaredEnvironments(): array
    {
        return array_keys($this->environments);
    }

    public function productionEnvironment(): ?string
    {
        foreach ($this->environments as $name => $settings) {
            if ($settings['type'] === Environment::TYPE_PRODUCTION) {
                return $name;
            }
        }

        return null;
    }

    /**
     * The first development environment: what feature branches are compared with and get their data from.
     */
    public function developmentEnvironment(): ?string
    {
        foreach ($this->environments as $name => $settings) {
            if ($settings['type'] === Environment::TYPE_DEVELOPMENT) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Resolves a declared environment, a preview ("pr-12") or the scratch environment.
     */
    public function environment(string $name): Environment
    {
        EnvironmentName::assertValid($name);
        $databaseName = $this->databasePrefix . '_' . str_replace('-', '_', $name);

        if (isset($this->environments[$name])) {
            $settings = $this->environments[$name];
            $host = $settings['host'] ?? ($settings['type'] === Environment::TYPE_PRODUCTION ? $this->domain : $name . '.' . $this->domain);

            return new Environment($name, $settings['type'], $host, $databaseName);
        }
        if ($name === EnvironmentName::SCRATCH) {
            return new Environment($name, Environment::TYPE_SCRATCH, null, $databaseName);
        }
        if (EnvironmentName::previewNumber($name) !== null) {
            if (!$this->previewsEnabled) {
                throw new ConfigException('Preview environments are disabled in the project configuration.');
            }

            return new Environment($name, Environment::TYPE_PREVIEW, $name . '.' . $this->domain, $databaseName);
        }

        throw new ConfigException(sprintf(
            'Unknown environment "%s". Declared: %s. Previews are named "pr-<number>".',
            $name,
            implode(', ', $this->declaredEnvironments())
        ));
    }

    /**
     * Reads an optional setting by dotted path, e.g. "deploy.keep_releases".
     */
    public function get(string $path, mixed $default = null): mixed
    {
        $value = $this->raw;
        foreach (explode('.', $path) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return $default;
            }
            $value = $value[$key];
        }

        return $value;
    }

    public function int(string $path, int $default, int $min, int $max): int
    {
        return self::intInRange($this->get($path, $default), $min, $max, $path);
    }

    /**
     * @return list<string>
     */
    public function stringList(string $path): array
    {
        $value = $this->get($path, []);
        if (!is_array($value)) {
            throw new ConfigException(sprintf('"%s" must be a list.', $path));
        }

        return array_values(array_map(static function (mixed $item) use ($path): string {
            if (!is_string($item) || trim($item) === '') {
                throw new ConfigException(sprintf('"%s" must contain non-empty strings only.', $path));
            }

            return $item;
        }, $value));
    }

    /**
     * What the update workflow may do in this project. Without an "updates" section it does nothing.
     *
     * @return array{enabled: bool, auto_merge: bool, major: bool, deploy: list<string>}
     */
    public function updates(): array
    {
        $flags = [];
        // New major versions only ever get a pull request, so they need no separate consent.
        foreach (['enabled' => false, 'auto_merge' => false, 'major' => true] as $name => $default) {
            $value = $this->get('updates.' . $name, $default);
            if (!is_bool($value)) {
                throw new ConfigException(sprintf('"updates.%s" must be true or false.', $name));
            }
            $flags[$name] = $value;
        }
        $deploy = $this->stringList('updates.deploy');
        foreach ($deploy as $name) {
            if (!isset($this->environments[$name])) {
                throw new ConfigException(sprintf('"updates.deploy" names "%s", which is not one of the declared environments: %s.', $name, implode(', ', $this->declaredEnvironments())));
            }
        }

        return $flags + ['deploy' => array_values(array_unique($deploy))];
    }

    /**
     * Whether what goes live in production gets a version on GitHub, and the first number of it.
     *
     * @return array{enabled: bool, major: int}
     */
    public function releases(): array
    {
        $enabled = $this->get('releases.enabled', true);
        if (!is_bool($enabled)) {
            throw new ConfigException('"releases.enabled" must be true or false.');
        }

        return ['enabled' => $enabled, 'major' => $this->int('releases.major', 1, 0, 100000)];
    }

    /**
     * Whether a development environment gets a fresh sanitized copy of production before each deploy.
     */
    public function refreshBeforeDeploy(string $env): bool
    {
        $value = $this->get('deploy.refresh', false);
        if (!is_bool($value)) {
            throw new ConfigException('"deploy.refresh" must be true or false.');
        }

        return $value && $this->productionEnvironment() !== null && ($this->environments[$env]['type'] ?? null) === Environment::TYPE_DEVELOPMENT;
    }

    /**
     * Which pages are photographed and compared. Without a "visual" section none are.
     *
     * @return array{enabled: bool, paths: list<string>, ignore: list<string>, max_diff_pixels: int}
     */
    public function visual(): array
    {
        $enabled = $this->get('visual.enabled', false);
        if (!is_bool($enabled)) {
            throw new ConfigException('"visual.enabled" must be true or false.');
        }
        $paths = $this->stringList('visual.paths');
        foreach ($paths as $path) {
            if (preg_match('#^/(?!/)[^\s\\\\]*$#D', $path) !== 1) {
                throw new ConfigException(sprintf('"visual.paths" entries are paths on the site that start with one "/", got: %s', $path));
            }
        }
        $ignore = $this->stringList('visual.ignore');
        foreach ($ignore as $selector) {
            // They end up in a style sheet.
            if (preg_match('/[{}<;@]|\/\*/', $selector) === 1) {
                throw new ConfigException(sprintf('"visual.ignore" entries must be CSS selectors, got: %s', $selector));
            }
        }

        return [
            'enabled' => $enabled,
            'paths' => $paths === [] ? ['/'] : array_values(array_unique($paths)),
            'ignore' => $ignore,
            'max_diff_pixels' => $this->int('visual.max_diff_pixels', 100, 0, 10_000_000),
        ];
    }

    /**
     * The Git branch each environment follows, for the environments that name one.
     *
     * @return array<string, string>
     */
    public function branches(): array
    {
        return array_filter(array_map(static fn (array $settings): ?string => $settings['branch'], $this->environments));
    }

    /**
     * Which branches the update workflow works on and what it deploys from each.
     *
     * When production has a branch of its own, updates that go live by themselves are
     * made on it, like a hotfix, and are merged into the development branch afterwards.
     * A project that keeps production out of "updates.deploy" gets them on the
     * development branch. Null means that the environments do not name the branch.
     *
     * @return array{branch: ?string, development: ?string, deploy: list<string>, deploy_development: list<string>}
     */
    public function updateFlow(): array
    {
        $deploy = $this->updates()['deploy'];
        $branches = $this->branches();
        $production = $this->productionEnvironment();
        $live = $branches[$production ?? ''] ?? null;
        unset($branches[$production ?? '']);
        $development = $live === null ? null : (array_values($branches)[0] ?? null);
        if ($development === null) {
            return ['branch' => $live, 'development' => null, 'deploy' => $deploy, 'deploy_development' => []];
        }
        $follows = array_values(array_filter($deploy, fn (string $name): bool => ($this->environments[$name]['branch'] ?? null) === $development));
        if (!in_array($production, $deploy, true)) {
            return ['branch' => $development, 'development' => $development, 'deploy' => $deploy, 'deploy_development' => $follows];
        }

        return ['branch' => $live, 'development' => $development, 'deploy' => array_values(array_diff($deploy, $follows)), 'deploy_development' => $follows];
    }

    /**
     * Arguments of "site:install" that turn an empty database into the site.
     *
     * @return list<string>
     */
    public function installArguments(): array
    {
        $arguments = $this->stringList('deploy.install.arguments');

        return $arguments === [] ? ['--existing-config'] : $arguments;
    }

    /**
     * Commands of "dr" to run after a fresh install, each as its list of arguments.
     *
     * @return list<list<string>>
     */
    public function installPostSteps(): array
    {
        $steps = [];
        foreach ($this->stringList('deploy.install.post') as $step) {
            $words = array_values(array_filter(
                array_map('strval', str_getcsv(trim($step), ' ', '"', '\\')),
                static fn (string $word): bool => $word !== '',
            ));
            if (($words[0] ?? '') !== 'dr' || count($words) < 2) {
                throw new ConfigException(sprintf('"deploy.install.post" entries must be commands starting with "dr", such as "dr php:script scripts/content.php", got: %s', $step));
            }
            $steps[] = array_slice($words, 1);
        }

        return $steps;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function requireString(array $data, string $key): string
    {
        if (!isset($data[$key]) || !is_string($data[$key]) || trim($data[$key]) === '') {
            throw new ConfigException(sprintf('Missing required setting "%s".', $key));
        }

        return trim($data[$key]);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function section(array $data, string $key): array
    {
        $value = $data[$key] ?? [];
        if (!is_array($value)) {
            throw new ConfigException(sprintf('"%s" must be a mapping.', $key));
        }

        return $value;
    }

    private static function assertHostName(string $value, string $setting): void
    {
        if (preg_match(self::HOST_PATTERN, $value) !== 1) {
            throw new ConfigException(sprintf('"%s" must be a host name such as example.com.', $setting));
        }
    }

    private static function assertSafePath(string $value, string $setting): void
    {
        if ($value === '' || preg_match('#^/?[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$#D', $value) !== 1 || preg_match('#(^|/)\.\.?(/|$)#', $value) === 1) {
            throw new ConfigException(sprintf('"%s" must be a plain path (relative to the home directory, or absolute) without "..".', $setting));
        }
    }

    private static function intInRange(mixed $value, int $min, int $max, string $setting): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new ConfigException(sprintf('"%s" must be a whole number between %d and %d.', $setting, $min, $max));
        }

        return $value;
    }
}
