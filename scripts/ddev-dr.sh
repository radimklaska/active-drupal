#!/usr/bin/env bash
#
# Runs a "dr" command in the DDEV of the project in the current directory.
# It uses the toolkit the project has installed. "drush:local" is the older name
# of "dr:local", which versions from before the switch to "dr" know as well.
set -euo pipefail

exec ddev exec --raw -- vendor/bin/active-drupal drush:local -- "$@"
