#!/usr/bin/env bash
##
# Read the manifest digest of a pushed image.
#
# Environment: GITHUB_OUTPUT, TAG (the image reference).
# Output: 'digest' in GITHUB_OUTPUT.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

digest="$(image_digest "${TAG}")"
echo "digest=${digest}" >>"${GITHUB_OUTPUT}"
