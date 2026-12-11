#!/usr/bin/env bash
##
# Pick the tag of the dev container images that a release uses.
#
# The installer of the release renders a '.devcontainer/devcontainer.json'
# that names the images of the template's tag. A patch version can keep the
# images of an earlier release of its minor, which
# 'check-devcontainer-images.sh' checks against the tag's
# '.eddy/devcontainer/'.
#
# Environment: RELEASE_VERSION, GITHUB_OUTPUT.
# Output: 'tag' in GITHUB_OUTPUT.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

template="$(template_image)"
reference="${template#*:}"
tag="${reference%%@*}"

[[ "${RELEASE_VERSION}" =~ ^([0-9]+\.[0-9]+)\.([0-9]+) ]] || fail "'${RELEASE_VERSION}' is not a version."
minor="${BASH_REMATCH[1]}"
patch="${BASH_REMATCH[2]}"

if [ "${tag}" != "${RELEASE_VERSION}" ]; then
  if [ "${patch}" = 0 ]; then
    fail ".devcontainer/devcontainer.json names the image tag '${tag}', not '${RELEASE_VERSION}'. A minor or major version releases images of its own, so release them and prepare the release with the 'prepare-eddy-release' skill first."
  fi
  # 9 digits at most, so the comparison never overflows a bash integer.
  if [[ ! "${tag}" =~ ^${minor//./\\.}\.(0|[1-9][0-9]{0,8})$ ]] || [ "${BASH_REMATCH[1]}" -gt "${patch}" ]; then
    fail ".devcontainer/devcontainer.json names the image tag '${tag}', which isn't '${RELEASE_VERSION}' or an earlier ${minor}.x release. Prepare the release with the 'prepare-eddy-release' skill first."
  fi
fi

echo "tag=${tag}" >>"${GITHUB_OUTPUT}"
echo "${RELEASE_VERSION} uses the dev container images of ${tag}."
