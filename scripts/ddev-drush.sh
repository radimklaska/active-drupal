#!/usr/bin/env bash
#
# Runs a Drush command in the DDEV of the project in the current directory.
# Takes the commands and options of Drush 13. Drush 15 runs as "dr" with other
# ones; the toolkit in the project translates.
set -euo pipefail

if [ -f vendor/drush/drush/drush.php ]; then
  exec ddev drush "$@"
fi
exec ddev exec --raw -- vendor/bin/active-drupal drush:local -- "$@"
