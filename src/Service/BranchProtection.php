<?php

declare(strict_types=1);

namespace ActiveDrupal\Service;

use ActiveDrupal\Config\ProjectConfig;
use ActiveDrupal\Host\Shell;
use Symfony\Component\Process\Exception\ExceptionInterface;

/**
 * Protects the branches of the environments on GitHub, with the gh tool of the person who runs it.
 *
 * It only adds what is missing and never changes a rule that somebody made.
 */
final class BranchProtection
{
    public function __construct(
        private readonly Shell $shell,
        private readonly string $projectDir,
    ) {
    }

    /**
     * The rules a branch needs, by type.
     *
     * No status checks are required: the pull requests of the automatic updates have none of
     * their own, because the workflow that makes them also tests them.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function rules(bool $production): array
    {
        $rules = ['deletion' => ['type' => 'deletion'], 'non_fast_forward' => ['type' => 'non_fast_forward']];
        if ($production) {
            // Everything that goes live is a merge commit, so the history of the branch lists it.
            // Development needs direct pushes: the updates bring in what went live.
            $rules['pull_request'] = ['type' => 'pull_request', 'parameters' => [
                'allowed_merge_methods' => ['merge'],
                'required_approving_review_count' => 0,
                'dismiss_stale_reviews_on_push' => false,
                'require_code_owner_review' => false,
                'require_last_push_approval' => false,
                'required_review_thread_resolution' => false,
            ]];
        }

        return $rules;
    }

    /**
     * @return array<string, 'kept'|'updated'|'absent'|'failed'> what happened, by branch
     */
    public function protect(ProjectConfig $config): array
    {
        $results = [];
        foreach ($config->branches() as $environment => $branch) {
            $production = $environment === $config->productionEnvironment();
            if ($this->gh(['repos/{owner}/{repo}/branches/' . $branch]) === null) {
                $results[$branch] = 'absent';
                continue;
            }
            $missing = $this->missing($branch, $production);
            if ($missing === []) {
                $results[$branch] = 'kept';
                continue;
            }
            $ruleset = [
                'name' => 'active-drupal: ' . $branch,
                'target' => 'branch',
                'enforcement' => 'active',
                'conditions' => ['ref_name' => ['include' => ['refs/heads/' . $branch], 'exclude' => []]],
                'rules' => array_values(array_intersect_key(self::rules($production), array_flip($missing ?? []))),
            ];
            $done = $missing !== null
                && $this->gh(['--method', 'POST', 'repos/{owner}/{repo}/rulesets', '--input', '-'], (string) json_encode($ruleset)) !== null
                && $this->missing($branch, $production) === [];
            $results[$branch] = $done ? 'updated' : 'failed';
        }

        return $results;
    }

    /**
     * Makes the development branch the default one, unless somebody chose another than production's.
     *
     * @return 'kept'|'updated'|'failed'
     */
    public function makeDefault(string $development, string $production): string
    {
        $current = trim((string) $this->gh(['repos/{owner}/{repo}', '--jq', '.default_branch']));
        if ($current !== '' && $current !== $production) {
            return 'kept';
        }
        $changed = $current !== '' && $this->gh(['--method', 'PATCH', 'repos/{owner}/{repo}', '--raw-field', 'default_branch=' . $development]) !== null;

        return $changed ? 'updated' : 'failed';
    }

    /**
     * @return list<string>|null types of rules that do not apply to the branch yet, null when GitHub does not say
     */
    private function missing(string $branch, bool $production): ?array
    {
        $active = json_decode((string) $this->gh(['repos/{owner}/{repo}/rules/branches/' . $branch]), true);

        return is_array($active) ? array_values(array_diff(array_keys(self::rules($production)), array_column($active, 'type'))) : null;
    }

    /**
     * @param list<string> $arguments
     */
    private function gh(array $arguments, ?string $input = null): ?string
    {
        try {
            // The tool fills in {owner} and {repo} from the Git remote of the directory.
            $result = $this->shell->run(['gh', 'api', ...$arguments], $this->projectDir, ['GH_PROMPT_DISABLED' => '1'], $input, 30.0);
        } catch (ExceptionInterface) {
            return null;
        }

        return $result->successful() ? $result->output : null;
    }
}
