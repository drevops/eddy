#!/usr/bin/env bash
##
# Read the image tag that the template's dev container names.
#
# A project generated from a checkout names the release that the template
# names. The tag leaves out any digest.
#
# Environment: GITHUB_ENV.
# Output: 'TEMPLATE_TAG' in GITHUB_ENV.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

tag=''
if template="$(template_image)"; then
  reference="${template#*:}"
  tag="${reference%%@*}"
fi
[ -n "${tag}" ] || fail ".devcontainer/devcontainer.json names no image tag."

echo "TEMPLATE_TAG=${tag}" >>"${GITHUB_ENV}"
