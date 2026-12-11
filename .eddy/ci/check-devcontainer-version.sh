#!/usr/bin/env bash
##
# Check the version of a dev container image release.
#
# A published version keeps the images that its release checked. Its tag
# alone doesn't count, so after 'eddy-release.yml' stops on missing images,
# they can be released under the pushed tag. A release older than the newest
# one, such as a patch of an earlier minor, leaves 'latest' on the newest
# release, and a pre-release never takes it.
#
# Environment: DEFAULT_BRANCH, GH_TOKEN, GITHUB_OUTPUT, GITHUB_REF,
# GITHUB_REPOSITORY, GITHUB_SHA, GITHUB_STEP_SUMMARY, RELEASE_VERSION.
# Output: 'latest' in GITHUB_OUTPUT, and the release in GITHUB_STEP_SUMMARY.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

[ "${GITHUB_REF}" = "refs/heads/${DEFAULT_BRANCH}" ] || fail "Release the images from '${DEFAULT_BRANCH}', not from '${GITHUB_REF}'."
[[ "${RELEASE_VERSION}" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$ ]] || fail "'${RELEASE_VERSION}' is not a version such as 5.4.0 or 5.4.0-rc.1."

if ! published="$(gh release list --repo "${GITHUB_REPOSITORY}" --exclude-drafts --limit 1000 --json tagName --jq '.[].tagName')"; then
  fail "Could not list the releases of ${GITHUB_REPOSITORY}."
fi
if grep -qxF "${RELEASE_VERSION}" <<<"${published}"; then
  fail "Eddy ${RELEASE_VERSION} is published, so its images can't change. Release a new version."
fi
if [[ "${RELEASE_VERSION}" == *-* ]] && grep -qxF "${RELEASE_VERSION%%-*}" <<<"${published}"; then
  fail "Eddy ${RELEASE_VERSION%%-*} is published, so '${RELEASE_VERSION}' can't be a pre-release of it."
fi

latest=false
if [[ "${RELEASE_VERSION}" != *-* ]]; then
  merged="$(git tag --list --merged "${GITHUB_SHA}")"
  highest="$(printf '%s\n%s\n' "${merged}" "${RELEASE_VERSION}" | highest_version)"
  if [ "${highest}" = "${RELEASE_VERSION}" ]; then latest=true; fi
fi
echo "latest=${latest}" >>"${GITHUB_OUTPUT}"

# The reviewer of the push job reads what it releases from here.
tags="\`${RELEASE_VERSION}\`"
if [ "${latest}" = true ]; then tags="${tags}, \`latest\`"; fi
{
  echo "## Dev container images ${RELEASE_VERSION}"
  echo
  echo "| | |"
  echo "|---|---|"
  echo "| Source commit | [\`${GITHUB_SHA}\`](https://github.com/${GITHUB_REPOSITORY}/commit/${GITHUB_SHA}) |"
  echo "| Tags | ${tags} |"
} >>"${GITHUB_STEP_SUMMARY}"
