#!/usr/bin/env bash
##
# Check that a tooling version can be released on the mirror.
#
# The version becomes a tag, an asset name and a URL. Packagist skips a tag
# that Composer can't parse, so a suffix is limited to the stability flags
# that Composer and GitHub both treat as a pre-release.
#
# Environment: GITHUB_ENV, MIRROR_REPO, MIRROR_URL, RELEASE_VERSION.
# Output: 'RELEASE_ARCHIVE' in GITHUB_ENV.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

[[ "${RELEASE_VERSION}" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-(alpha|beta|rc)(\.?[0-9]+)?)?$ ]] || fail "'${RELEASE_VERSION}' is not a version such as 1.3.0, 1.3.0-beta.1 or 1.3.0-rc.1."

tags="$(git ls-remote --tags --refs "${MIRROR_URL}" | sed 's|.*refs/tags/||')" || fail "Could not list the tags of ${MIRROR_REPO}."

if grep -qxF "${RELEASE_VERSION}" <<<"${tags}"; then
  fail "Tag '${RELEASE_VERSION}' already exists on ${MIRROR_REPO}."
fi

if [[ "${RELEASE_VERSION}" == *-* ]] && grep -qxF "${RELEASE_VERSION%%-*}" <<<"${tags}"; then
  fail "'${RELEASE_VERSION%%-*}' is already released, so '${RELEASE_VERSION}' can't be a pre-release of it."
fi

highest="$(printf '%s\n%s\n' "${tags}" "${RELEASE_VERSION%%-*}" | highest_version)"
if [ "${highest}" != "${RELEASE_VERSION%%-*}" ]; then
  fail "'${RELEASE_VERSION}' is not higher than the highest release '${highest}'."
fi

echo "RELEASE_ARCHIVE=eddy-tooling-${RELEASE_VERSION}.tar.gz" >>"${GITHUB_ENV}"
