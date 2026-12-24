#!/usr/bin/env bash
##
# Check that a version is a tag on the default branch.
#
# The version becomes part of asset names and URLs. A tag filter can't check
# the branch, and its '-*' takes any suffix. The version is INPUT_VERSION, or
# the pushed tag when INPUT_VERSION is empty.
#
# Environment: DEFAULT_BRANCH, GITHUB_ENV, GITHUB_REF_NAME, INPUT_VERSION.
# Output: 'RELEASE_VERSION' in GITHUB_ENV.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

version="${INPUT_VERSION:-${GITHUB_REF_NAME}}"

[[ "${version}" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$ ]] || fail "'${version}' is not a version."
sha="$(git rev-parse --verify --quiet "refs/tags/${version}^{commit}")" || fail "Version ${version} is not a tag of this repository."
git merge-base --is-ancestor "${sha}" "origin/${DEFAULT_BRANCH}" || fail "Tag '${version}' is not on '${DEFAULT_BRANCH}'."
# A manual run names a version and builds the ref it runs on.
git merge-base --is-ancestor HEAD "origin/${DEFAULT_BRANCH}" || fail "The checked-out commit is not on '${DEFAULT_BRANCH}'."

echo "RELEASE_VERSION=${version}" >>"${GITHUB_ENV}"
echo "Version: ${version}"
