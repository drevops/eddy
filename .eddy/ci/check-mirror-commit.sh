#!/usr/bin/env bash
##
# Check that a mirror commit holds '.eddy/tooling/' of the source commit.
#
# Environment: GITHUB_ENV, GITHUB_OUTPUT, GITHUB_SHA, MIRROR_SHA, MIRROR_URL.
# Output: 'sha' in GITHUB_OUTPUT and 'MIRROR_SHA' in GITHUB_ENV.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

git fetch --quiet --no-tags --depth 1 "${MIRROR_URL}" "${MIRROR_SHA}"
mirror_tree="$(git rev-parse "${MIRROR_SHA}^{tree}")"
source_tree="$(git rev-parse "${GITHUB_SHA}:.eddy/tooling")"

if [ "${mirror_tree}" != "${source_tree}" ]; then
  fail "Mirror commit ${MIRROR_SHA} does not hold '.eddy/tooling/' of ${GITHUB_SHA}."
fi

echo "sha=${MIRROR_SHA}" >>"${GITHUB_OUTPUT}"
echo "MIRROR_SHA=${MIRROR_SHA}" >>"${GITHUB_ENV}"
