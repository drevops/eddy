#!/usr/bin/env bash
##
# Stamp the release version, the template archive URL and its checksum into
# '.release/install.php', and check that the stamped installer holds them.
#
# Environment: GITHUB_REPOSITORY, RELEASE_ARCHIVE, RELEASE_ARCHIVE_SHA256,
# RELEASE_VERSION.
# Output: '.release/install.php'.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

archive_url="https://github.com/${GITHUB_REPOSITORY}/releases/download/${RELEASE_VERSION}/${RELEASE_ARCHIVE}"
node --disable-warning=MODULE_TYPELESS_PACKAGE_JSON .eddy/docs/scripts/stamp-installer.mjs install.php .release/install.php "${RELEASE_VERSION}" "${archive_url}" "${RELEASE_ARCHIVE_SHA256}"

reported="$(php .release/install.php --version)"
[ "${reported}" = "${RELEASE_VERSION}" ] || fail "The installer reports version '${reported}', not '${RELEASE_VERSION}'."
grep -qxF "const TEMPLATE_ARCHIVE_URL = '${archive_url}';" .release/install.php || fail "The installer does not hold the archive URL ${archive_url}."
grep -qxF "const TEMPLATE_ARCHIVE_SHA256 = '${RELEASE_ARCHIVE_SHA256}';" .release/install.php || fail "The installer does not hold the archive checksum ${RELEASE_ARCHIVE_SHA256}."
