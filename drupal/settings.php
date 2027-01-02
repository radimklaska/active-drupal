<?php

/**
 * @file
 * Environment-aware Drupal settings for sites deployed with active-drupal.
 *
 * Include this file at the end of web/sites/default/settings.php:
 *
 * @code
 * $active_drupal_settings = $app_root . '/../vendor/radimklaska/active-drupal/drupal/settings.php';
 * if (file_exists($active_drupal_settings)) {
 *   include $active_drupal_settings;
 * }
 * @endcode
 *
 * On a deployed environment the values come from that environment's env.php,
 * a file outside the release that only the hosting account can read. Anywhere
 * else (a developer's machine, CI) the file does nothing.
 *
 * After the include, $settings['active_drupal'] tells the project where it
 * runs: ['environment' => 'dev', 'type' => 'development', 'release' => '...'].
 * In production 'version' is the version tag of the release, such as 'v1.4.2'.
 * Anything set here can be overridden below the include.
 */

(static function (string $app_root, array &$settings, array &$databases, array &$config): void {
  // Command line tools may point at another environment's file (the tool does
  // that to sanitize a copy of production). Web requests never can.
  $file = PHP_SAPI === 'cli' ? getenv('ACTIVE_DRUPAL_ENV_FILE') : FALSE;
  $release = dirname($app_root);
  if (!is_string($file) || $file === '') {
    if (basename(dirname($release)) !== 'releases') {
      return;
    }
    $file = dirname($release, 2) . '/env.php';
  }
  if (!is_file($file)) {
    return;
  }
  $env = include $file;
  if (!is_array($env) || !isset($env['database']) || !is_array($env['database'])) {
    return;
  }
  $directory = dirname($file);
  $type = (string) ($env['type'] ?? 'development');
  $production = $type === 'production';
  $web = PHP_SAPI !== 'cli';

  // "www.example.com" and "example.com" are one site with one address. Hosts serve both from
  // the same directory: send the other spelling to the one this environment is known by.
  if ($web) {
    $hosts = array_map('strtolower', array_map('strval', (array) ($env['hosts'] ?? [])));
    $asked = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    if ($asked !== '' && !in_array($asked, $hosts, TRUE)) {
      $other = str_starts_with($asked, 'www.') ? substr($asked, 4) : 'www.' . $asked;
      if (in_array($other, $hosts, TRUE)) {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        // Only a path on this site may follow the host name.
        if (!str_starts_with($uri, '/') || str_starts_with($uri, '//') || preg_match('/[\x00-\x20\\\\]/', $uri) === 1) {
          $uri = '/';
        }
        $scheme = str_starts_with((string) ($env['url'] ?? ''), 'http://') ? 'http' : 'https';
        header('Location: ' . $scheme . '://' . $other . $uri, TRUE, 301);
        header('Cache-Control: max-age=3600');
        exit;
      }
    }
  }

  // Keep environments that are not production away from the public and from search engines.
  if ($web && !$production) {
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    $user = (string) ($env['protect']['user'] ?? '');
    $password = (string) ($env['protect']['password'] ?? '');
    if ($user !== '' && $password !== '') {
      $given_user = $_SERVER['PHP_AUTH_USER'] ?? NULL;
      $given_password = $_SERVER['PHP_AUTH_PW'] ?? NULL;
      if ($given_user === NULL) {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (is_string($header) && stripos($header, 'basic ') === 0) {
          $decoded = base64_decode(substr($header, 6), TRUE);
          if (is_string($decoded) && str_contains($decoded, ':')) {
            [$given_user, $given_password] = explode(':', $decoded, 2);
          }
        }
      }
      $allowed = is_string($given_user) && is_string($given_password)
        && hash_equals($user, $given_user) && hash_equals($password, $given_password);
      if (!$allowed) {
        header('WWW-Authenticate: Basic realm="Restricted environment", charset="UTF-8"');
        header('Cache-Control: no-store');
        http_response_code(401);
        echo 'This environment is not public.';
        exit;
      }
      // The credentials belong to the environment, not to a Drupal account.
      unset($_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'], $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
    }
  }

  if ($web) {
    // While the database is being replaced (restore, rollback, sync) nobody gets in.
    if (is_file($directory . '/maintenance')) {
      header('Retry-After: 120');
      header('Cache-Control: no-store');
      http_response_code(503);
      echo 'The site is being updated. Please try again in a few minutes.';
      exit;
    }
    // Sites are installed from the command line by the deploy tool. The web installer
    // would hand an empty database to whoever finds it first.
    $script = strtolower(str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? '') . '|' . (string) ($_SERVER['SCRIPT_NAME'] ?? '')));
    if (str_contains($script, '/core/install.php') || (defined('MAINTENANCE_MODE') && MAINTENANCE_MODE === 'install')) {
      header('Cache-Control: no-store');
      http_response_code(403);
      echo 'The installer is disabled on this site.';
      exit;
    }
  }

  $databases['default']['default'] = [
    'driver' => 'mysql',
    'namespace' => 'Drupal\\mysql\\Driver\\Database\\mysql',
    'autoload' => 'core/modules/mysql/src/Driver/Database/mysql/',
    'host' => (string) ($env['database']['host'] ?? 'localhost'),
    'port' => (string) ($env['database']['port'] ?? '3306'),
    'database' => (string) ($env['database']['name'] ?? ''),
    'username' => (string) ($env['database']['user'] ?? ''),
    'password' => (string) ($env['database']['password'] ?? ''),
    'prefix' => '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_general_ci',
    'init_commands' => [
      'isolation_level' => 'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED',
    ],
  ];

  $settings['hash_salt'] = (string) ($env['hash_salt'] ?? '');
  $settings['trusted_host_patterns'] = [];
  foreach ((array) ($env['hosts'] ?? []) as $host) {
    $settings['trusted_host_patterns'][] = '^' . preg_quote((string) $host, '/') . '$';
  }

  // Uploaded files, private files and temporary files live outside the release.
  $settings['file_public_path'] = 'sites/default/files';
  $settings['file_private_path'] = $directory . '/files/private';
  $settings['file_temp_path'] = $directory . '/tmp';
  if (empty($settings['config_sync_directory'])) {
    $settings['config_sync_directory'] = '../config/sync';
  }

  // Each release gets its own compiled container and its own asset URLs.
  $settings['deployment_identifier'] = basename($release);
  // Releases are removed by the deploy tool: keep them writable by the account.
  $settings['skip_permissions_hardening'] = TRUE;
  $settings['update_free_access'] = FALSE;
  $settings['rebuild_access'] = FALSE;
  $config['system.logging']['error_level'] = 'hide';

  if (!empty($env['reverse_proxy']) && isset($_SERVER['REMOTE_ADDR'])) {
    // The hosting's own proxy is the only way in, so the address a request
    // arrives from is that proxy. Only the client address and the scheme are
    // taken from its headers.
    $settings['reverse_proxy'] = TRUE;
    $settings['reverse_proxy_addresses'] = [$_SERVER['REMOTE_ADDR']];
    // Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO.
    $settings['reverse_proxy_trusted_headers'] = 0b00010 | 0b01000;
  }

  // Configuration Split: enable the "prod" or the "nonprod" split, when the project has them.
  $config['config_split.config_split.prod']['status'] = $production;
  $config['config_split.config_split.nonprod']['status'] = !$production;

  // Environment Indicator: a coloured bar that tells the environments apart.
  $colors = ['production' => '#b00020', 'development' => '#1565c0', 'preview' => '#6a1b9a'];
  $config['environment_indicator.indicator']['name'] = (string) ($env['env'] ?? $type);
  $config['environment_indicator.indicator']['bg_color'] = $colors[$type] ?? '#455a64';
  $config['environment_indicator.indicator']['fg_color'] = '#ffffff';

  if ($production) {
    // Configuration on production changes through deployments only (Configuration Read-only module).
    if ($web) {
      $settings['config_readonly'] = TRUE;
    }
  }
  else {
    // Copies of production fetch missing uploaded files from it on demand (Stage File Proxy module).
    if (!empty($env['production_url'])) {
      $config['stage_file_proxy.settings']['origin'] = (string) $env['production_url'];
    }
    // Mail from copies of production must not reach real people: collect it instead of sending.
    $config['system.mail']['interface']['default'] = 'test_mail_collector';
    $config['mailsystem.settings']['defaults']['sender'] = 'test_mail_collector';
    $config['symfony_mailer.settings']['default_transport'] = 'null';
  }

  // Per-environment secrets are available through getenv().
  foreach ((array) ($env['secrets'] ?? []) as $name => $value) {
    if (is_string($name) && preg_match('/^[A-Z][A-Z0-9_]{0,63}$/D', $name) === 1 && is_string($value)) {
      putenv($name . '=' . $value);
    }
  }

  // The version is written into the release once its tag exists, shortly after it went live.
  $info = is_file($release . '/.release.json') ? json_decode((string) file_get_contents($release . '/.release.json'), TRUE) : NULL;
  $version = is_array($info) ? ($info['version'] ?? NULL) : NULL;

  $settings['active_drupal'] = [
    'environment' => (string) ($env['env'] ?? ''),
    'type' => $type,
    'release' => basename($release),
    'version' => is_string($version) ? $version : NULL,
    'url' => $env['url'] ?? NULL,
  ];
})($app_root, $settings, $databases, $config);
