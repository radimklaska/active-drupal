<?php

/**
 * A stand-in for drupal/install-site.php: hands the installation to the fake "dr" of the release.
 */

declare(strict_types=1);

$release = dirname(substr($argv[1], strlen('--root=')));
passthru(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, $release . '/vendor/bin/dr', 'site:install', ...array_slice($argv, 2)])), $code);
exit($code);
