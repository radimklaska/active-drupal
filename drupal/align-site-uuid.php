<?php

/**
 * @file
 * Gives a freshly installed site the identity of its exported configuration.
 *
 * Drupal imports configuration only into the site it was exported from, which
 * it tells by the UUID in system.site. A site installed from a profile gets a
 * new UUID. Run with "drush php:script" straight after the install, before the
 * first configuration import. Does nothing when there is no export or when the
 * site was installed from the export itself.
 */

declare(strict_types=1);

(static function (): void {
  $exported = \Drupal::service('config.storage.sync')->read('system.site');
  if (!is_array($exported) || empty($exported['uuid']) || !is_string($exported['uuid'])) {
    print "No exported configuration: the site keeps its own UUID.\n";
    return;
  }
  $site = \Drupal::configFactory()->getEditable('system.site');
  if ($site->get('uuid') === $exported['uuid']) {
    print "The site already has the UUID of the exported configuration.\n";
    return;
  }
  $site->set('uuid', $exported['uuid'])->save();
  print "Site UUID set to the one in the exported configuration.\n";
})();
