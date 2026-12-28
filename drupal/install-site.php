<?php

/**
 * @file
 * Installs a Drupal site into an empty database, from a profile or from its
 * exported configuration.
 *
 * Drush did this with "site:install" until version 13. Drush 15 leaves it to
 * "dr install" of Drupal core, which cannot install from exported configuration
 * and takes a database named in settings.php for a finished site. This script
 * takes the options of "drush site:install" that matter for that:
 *
 *   php install-site.php --root=<web root> [profile] [form.field=value ...]
 *     [--existing-config] [--url=] [--db-url=] [--locale=] [--site-name=]
 *     [--site-mail=] [--account-name=] [--account-mail=] [--account-pass=]
 *
 * It never empties a database: Drupal refuses to install over an existing site.
 */

declare(strict_types=1);

use Drupal\Core\Config\FileStorage;
use Drupal\Core\Database\Database;
use Drupal\Core\DrupalKernel;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ExtensionDiscovery;
use Drupal\Core\Site\Settings;
use Symfony\Component\HttpFoundation\Request;

if (PHP_SAPI !== 'cli') {
  exit(1);
}

(static function (array $arguments): void {
  $fail = static function (string $message): never {
    fwrite(STDERR, 'Error: ' . trim(html_entity_decode(strip_tags($message), ENT_QUOTES | ENT_HTML5)) . "\n");
    exit(1);
  };

  $options = [
    'root' => NULL,
    'url' => 'http://default',
    'db-url' => NULL,
    'locale' => 'en',
    'site-name' => 'Drupal',
    'site-mail' => 'admin@example.com',
    'account-name' => 'admin',
    'account-mail' => 'admin@example.com',
    'account-pass' => NULL,
  ];
  $existing_config = FALSE;
  $values = [];
  foreach ($arguments as $argument) {
    if ($argument === '--existing-config') {
      $existing_config = TRUE;
    }
    elseif (preg_match('/^--([a-z-]+)=(.*)$/s', $argument, $match) === 1 && array_key_exists($match[1], $options)) {
      $options[$match[1]] = $match[2];
    }
    elseif (str_starts_with($argument, '-')) {
      // Not the value: it may be a password.
      $fail(sprintf('Installing a site without Drush 13 does not support the option %s.', explode('=', $argument, 2)[0]));
    }
    else {
      $values[] = $argument;
    }
  }
  $root = realpath((string) $options['root']);
  if ($root === FALSE || !is_file($root . '/autoload.php') || !is_file($root . '/core/includes/install.core.inc')) {
    $fail('--root must name the web root of a Drupal site.');
  }

  // The installer builds links and picks the site directory from the request.
  $url = parse_url((string) $options['url']);
  $https = ($url['scheme'] ?? 'http') === 'https';
  $host = $url['host'] ?? 'default';
  $_SERVER = [
    'HTTP_HOST' => $host . (isset($url['port']) ? ':' . $url['port'] : ''),
    'SERVER_NAME' => $host,
    'SERVER_PORT' => $url['port'] ?? ($https ? 443 : 80),
    'SERVER_PROTOCOL' => 'HTTP/1.1',
    'SERVER_SOFTWARE' => 'active-drupal',
    'REMOTE_ADDR' => '127.0.0.1',
    'REQUEST_METHOD' => 'GET',
    'REQUEST_URI' => '/core/install.php',
    'SCRIPT_NAME' => '/core/install.php',
    'PHP_SELF' => '/core/install.php',
    'SCRIPT_FILENAME' => $root . '/core/install.php',
    'HTTP_USER_AGENT' => 'active-drupal',
  ] + ($https ? ['HTTPS' => 'on'] : []) + $_SERVER;

  chdir($root);
  $class_loader = require $root . '/autoload.php';
  if (!defined('DRUPAL_ROOT')) {
    define('DRUPAL_ROOT', $root);
  }
  // Installing takes longer than a page may.
  set_time_limit(0);

  try {
    require_once $root . '/core/includes/install.core.inc';
    $site_path = DrupalKernel::findSitePath(Request::createFromGlobals(), FALSE);
    Settings::initialize($root, $site_path, $class_loader);

    $profile = '';
    if ($values !== [] && !str_contains($values[0], '=')) {
      $profile = array_shift($values);
    }
    $recipe = NULL;
    if ($profile !== '' && preg_match('/^[a-z][a-z0-9_]*$/D', $profile) !== 1) {
      foreach ([$profile, dirname($root) . '/' . $profile] as $directory) {
        if (is_file($directory . '/recipe.yml')) {
          $recipe = $directory;
        }
      }
      if ($recipe === NULL) {
        $fail(sprintf('"%s" is neither an install profile nor a directory with a recipe.', $profile));
      }
      $profile = '';
    }
    elseif ($existing_config) {
      $directory = Settings::get('config_sync_directory');
      $extensions = is_string($directory) && is_dir($directory) ? (new FileStorage($directory))->read('core.extension') : FALSE;
      if (!is_array($extensions)) {
        $fail('There is no exported configuration to install from.');
      }
      // A site may have no profile at all.
      $profile = $profile !== '' ? $profile : (string) ($extensions['profile'] ?? '');
    }
    elseif ($profile === '') {
      $profile = 'standard';
    }

    if ($profile !== '') {
      $discovery = new ExtensionDiscovery($root, FALSE);
      $discovery->setProfileDirectories([]);
      if (!($discovery->scan('profile')[$profile] ?? NULL) instanceof Extension) {
        $fail(sprintf('There is no install profile "%s".', $profile));
      }
    }

    $password = (string) ($options['account-pass'] ?? bin2hex(random_bytes(16)));
    $state = [
      'interactive' => FALSE,
      'site_path' => $site_path,
      'parameters' => [
        'profile' => $profile,
        'langcode' => $options['locale'],
        'existing_config' => $existing_config,
      ] + ($recipe === NULL ? [] : ['recipe' => $recipe]),
      'forms' => [
        'install_configure_form' => [
          'site_name' => $options['site-name'],
          'site_mail' => $options['site-mail'],
          'account' => [
            'name' => $options['account-name'],
            'mail' => $options['account-mail'],
            'pass' => ['pass1' => $password, 'pass2' => $password],
          ],
          'enable_update_status_module' => TRUE,
          'enable_update_status_emails' => TRUE,
        ],
      ],
    ];

    if ($options['db-url'] !== NULL) {
      $connection = Database::convertDbUrlToConnectionInfo($options['db-url'], TRUE);
      $state['forms']['install_settings_form'] = [
        'driver' => $connection['namespace'],
        $connection['namespace'] => $connection,
      ];
    }
    elseif (Database::getConnectionInfo() === []) {
      $fail('settings.php names no database. Give one with --db-url.');
    }

    // Values for the forms of the profile, such as "install_configure_form.enable_update_status_emails=NULL".
    foreach ($values as $value) {
      if (!str_contains($value, '=')) {
        $fail(sprintf('Expected "form.field=value", got: %s', $value));
      }
      [$path, $content] = explode('=', $value, 2);
      $target = &$state['forms'];
      foreach (explode('.', $path) as $key) {
        $target = &$target[$key];
      }
      $target = $content === 'NULL' ? NULL : (is_numeric($content) ? (int) $content : $content);
      unset($target);
    }

    $last = NULL;
    install_drupal($class_loader, $state, static function (array $install_state) use (&$last): void {
      if (($install_state['active_task'] ?? NULL) !== $last) {
        $last = $install_state['active_task'];
        print "Performed install task: $last\n";
      }
    });
  }
  catch (\Throwable $e) {
    $fail($e->getMessage());
  }
  print "The site is installed.\n";
})(array_slice($argv, 1));
