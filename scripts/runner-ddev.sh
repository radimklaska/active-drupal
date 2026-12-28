#!/usr/bin/env bash
# Installs DDEV on a GitHub Actions runner, from its release on GitHub.
#
#   runner-ddev.sh

set -euo pipefail

DDEV_VERSION='1.25.6'
DDEV_SHA256='6bb2e9f136f34d13c1a2b3d96d2e52e9cadc76c10e6962ec5f65ec9db4570f4f'

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source-path=SCRIPTDIR
# shellcheck source=lib/common.sh
. "$HERE/lib/common.sh"

need curl docker tar sudo
ensure_work_dir
curl --fail --silent --show-error --location --retry 3 --output "$WORK_DIR/ddev.tar.gz" \
  "https://github.com/ddev/ddev/releases/download/v${DDEV_VERSION}/ddev_linux-amd64.v${DDEV_VERSION}.tar.gz"
echo "${DDEV_SHA256}  $WORK_DIR/ddev.tar.gz" | sha256sum --check
tar --extract --gzip --file "$WORK_DIR/ddev.tar.gz" --directory "$WORK_DIR" ddev ddev-hostname mkcert
sudo install "$WORK_DIR/ddev" "$WORK_DIR/ddev-hostname" "$WORK_DIR/mkcert" /usr/local/bin/
ddev config global --instrumentation-opt-in=false --omit-containers=ddev-ssh-agent > /dev/null
ddev --version
