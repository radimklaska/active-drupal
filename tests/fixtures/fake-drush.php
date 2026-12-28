<?php

/**
 * A stand-in for Drush used by the integration tests.
 *
 * It records every call and keeps a pretend database as a JSON file, so the
 * tests can follow what a deployment did without a real Drupal site.
 */

declare(strict_types=1);

$release = dirname(__DIR__, 2);
$arguments = array_values(array_filter(array_slice($argv, 1), static fn (string $a): bool => !str_starts_with($a, '--root=') && !str_starts_with($a, '--uri=') && $a !== '--no-interaction'));
$command = $arguments[0] ?? '';
$storage = trim((string) file_get_contents($release . '/.fake-storage'));
$env = include getenv('ACTIVE_DRUPAL_ENV_FILE');
$databaseFile = $storage . '/db-' . $env['database']['name'] . '.json';
$database = is_file($databaseFile) ? json_decode((string) file_get_contents($databaseFile), true) : ['tables' => [], 'log' => []];

file_put_contents($storage . '/drush.log', json_encode([
    'release' => basename($release),
    'env' => $env['env'],
    'command' => $command,
    'arguments' => array_slice($arguments, 1),
    'new_password_in_environment' => getenv('ACTIVE_DRUPAL_NEW_PASSWORD') !== false,
]) . "\n", FILE_APPEND);

$failing = is_file($release . '/.fake-fail') ? array_filter(array_map('trim', file($release . '/.fake-fail') ?: [])) : [];
if (in_array($command, $failing, true)) {
    fwrite(STDERR, "fake drush: $command failed on purpose\n");
    exit(1);
}

switch ($command) {
    case 'site:install':
        echo "Installing with " . implode(' ', array_slice($arguments, 1)) . "\n";
        $database['tables'] = ['cache_default', 'config', 'key_value', 'node', 'users_field_data'];
        $database['log'][] = 'installed by ' . basename($release);
        break;

    case 'deploy':
        $database['log'][] = 'deployed ' . basename($release);
        // What a test wants this deploy to change: "updates", "configuration".
        foreach (is_file($release . '/.fake-changes') ? file($release . '/.fake-changes', FILE_IGNORE_NEW_LINES) : [] as $changed) {
            $database[$changed] = basename($release);
        }
        break;

    case 'sql:sanitize':
        $database['log'][] = 'sanitized';
        break;

    case 'php:eval':
        $database['log'][] = 'administrator password replaced';
        break;

    case 'cron':
        $database['log'][] = 'cron';
        break;
}
file_put_contents($databaseFile, json_encode($database));
echo "fake drush: $command ok\n";
