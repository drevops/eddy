#!/usr/bin/env bash
##
# Install an extension with an installer in an empty 'installer-check/'
# directory, as a user does, and check that it verified the template archive.
#
# With an archive, the installer reads that local copy and verifies it against
# the checksum passed, as a draft release can't serve its archive yet. Without
# one, the installer downloads the archive of its release, so it is the
# published installer, and the errors call it that.
#
# Usage: check-installer.sh <installer> [<archive> <sha256>]
#
# <archive> is an absolute path, since the installer runs in 'installer-check/'.
#
# Environment: INSTALL_* answers of the installer.
# Output: 'installer-check/' and 'installer-check.log'.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

installer="${1}"
archive="${2:-}"

subject='The published installer'
if [ -n "${archive}" ]; then
  subject='The installer'
  export INSTALL_TEMPLATE_ARCHIVE="${archive}"
  export INSTALL_TEMPLATE_ARCHIVE_SHA256="${3}"
fi

mkdir installer-check
cp "${installer}" installer-check/install.php
cd installer-check

if ! php install.php | tee ../installer-check.log; then
  exit 1
fi
[ -f installer_check.info.yml ] || fail "${subject} did not install the extension."
if grep -q 'so the template is not verified' ../installer-check.log; then
  fail "${subject} did not verify the template archive."
fi
