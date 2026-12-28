<?php

/**
 * @file
 * Gives the first account of a throwaway copy of the site a new password.
 *
 * Browser tests sign in with it. Run with Drush; prints the name and the
 * password as JSON:
 *
 *   drush php:script vendor/radimklaska/active-drupal/drupal/test-login.php
 */

declare(strict_types=1);

use Drupal\user\Entity\User;

// Deployed environments have a settings file of their own; a throwaway copy has none.
if (is_array(\Drupal\Core\Site\Settings::get('active_drupal'))) {
  throw new \RuntimeException('This is a deployed site. Log in with "drush user:login" instead.');
}
$account = User::load(1);
if ($account === NULL) {
  throw new \RuntimeException('The site has no first account.');
}
$password = bin2hex(random_bytes(16));
$account->setPassword($password)->activate()->save();
print json_encode(['name' => $account->getAccountName(), 'password' => $password]) . "\n";
