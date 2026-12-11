#!/usr/bin/env bash
##
# Check the version of a dev container image release again, after approval.
#
# The approval can come long after 'check-devcontainer-version.sh' ran. An
# Eddy release published in between keeps the images that its release
# checked, and an image of a newer version released in between keeps
# 'latest'.
#
# Environment: GH_TOKEN, GITHUB_OUTPUT, GITHUB_REPOSITORY, IMAGE, LATEST,
# RELEASE_VERSION.
# Output: 'latest' in GITHUB_OUTPUT.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

if ! published="$(gh release list --repo "${GITHUB_REPOSITORY}" --exclude-drafts --limit 1000 --json tagName --jq '.[].tagName')"; then
  fail "Could not list the releases of ${GITHUB_REPOSITORY}."
fi
if grep -qxF "${RELEASE_VERSION}" <<<"${published}"; then
  fail "Eddy ${RELEASE_VERSION} was published while this run waited, so its images can't change. Release a new version."
fi

takes_latest="${LATEST}"
if [ "${takes_latest}" = true ]; then
  repository="${IMAGE#ghcr.io/}"
  token="$(curl -fsS --retry 3 "https://ghcr.io/token?scope=repository:${repository}:pull" | jq -r .token)"
  tags="$(curl -fsS --retry 3 -H "Authorization: Bearer ${token}" "https://ghcr.io/v2/${repository}/tags/list?n=10000" | jq -r '.tags[]?')"
  highest="$(printf '%s\n%s\n' "${tags}" "${RELEASE_VERSION}" | highest_version)"
  if [ "${highest}" != "${RELEASE_VERSION}" ]; then
    echo "::notice::${IMAGE}:${highest} is newer than ${RELEASE_VERSION}, so 'latest' stays on it."
    takes_latest=false
  fi
fi
echo "latest=${takes_latest}" >>"${GITHUB_OUTPUT}"
