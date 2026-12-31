<?php

/**
 * @file
 * active-drupal release handover. Keep this block at the top of index.php.
 *
 * An environment goes live by pointing its "current" link at a new release.
 * PHP may keep following the old target of that link for several minutes, so a
 * request can still start in a release that is no longer live. When that
 * happens, this block passes the request on to the release that is live.
 *
 * This file must not end with a line break: Composer adds one, and a second one
 * would be sent before every response and cut off its last character.
 */

(static function (): void {
  $releases = dirname(__DIR__, 2);
  if (basename($releases) !== 'releases') {
    // Not a deployed release, for example a developer's machine.
    return;
  }
  $environment = dirname($releases);
  $own = basename(dirname(__DIR__));
  $live = @readlink($environment . '/current');
  if (!is_string($live)) {
    return;
  }
  $live = basename($live);
  if ($live !== $own) {
    $target = $releases . '/' . $live . '/web/index.php';
    if (!defined('ACTIVE_DRUPAL_HANDOVER') && preg_match('/^\d{8}-\d{6}-[0-9a-f]{7,40}$/D', $live) === 1 && is_file($target)) {
      define('ACTIVE_DRUPAL_HANDOVER', $own);
      clearstatcache(TRUE);
      chdir(dirname($target));
      require $target;
      exit;
    }
    return;
  }
  // First request served by a new release: drop compiled code of older releases,
  // which would otherwise fill the shared cache.
  if (function_exists('apcu_fetch') && function_exists('apcu_store') && function_exists('opcache_reset')) {
    $key = 'active-drupal.release.' . $environment;
    if (apcu_fetch($key) !== $own && apcu_store($key, $own)) {
      @opcache_reset();
    }
  }
})();
?>