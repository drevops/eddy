#!/usr/bin/env bash
##
# Check that the latest download URLs serve '.published/install.php' byte for
# byte, when the release is the latest one.
#
# Environment: GH_TOKEN, GITHUB_REPOSITORY, RELEASE_VERSION.
# Output: 'latest-install.php'.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

latest="$(gh release view --json tagName --jq .tagName)"
if [ "${latest}" != "${RELEASE_VERSION}" ]; then
  echo "Release ${RELEASE_VERSION} is not the latest release (${latest}), so the latest download is not checked."
  exit 0
fi

for url in "https://github.com/${GITHUB_REPOSITORY}/releases/latest/download/install.php" https://eddy.drevops.com/install; do
  curl -fsSL --retry 3 "${url}" -o latest-install.php
  cmp latest-install.php .published/install.php || fail "${url} does not serve the published installer."
  echo "${url} serves the published installer."
done
