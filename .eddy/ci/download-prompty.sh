#!/usr/bin/env bash
##
# Download the 'embed.php' and the signed checksums of the Prompty release
# that the '@embed-start' marker of 'install.php' names into '.prompty'.
#
# Environment: GH_TOKEN, GITHUB_ENV.
# Output: '.prompty/embed.php', '.prompty/SHA256SUMS' and
# '.prompty/SHA256SUMS.asc', and 'PROMPTY_VERSION' in GITHUB_ENV.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

version="$(sed -n 's/.*@embed-start.* version=\([^ ]*\).*/\1/p' install.php)"
[[ "${version}" =~ ^[0-9A-Za-z.+-]+$ ]] || fail "The @embed-start marker of install.php names no Prompty version."

echo "PROMPTY_VERSION=${version}" >>"${GITHUB_ENV}"
gh release download "${version}" --repo AlexSkrypnyk/prompty --dir .prompty --pattern embed.php --pattern SHA256SUMS --pattern SHA256SUMS.asc
