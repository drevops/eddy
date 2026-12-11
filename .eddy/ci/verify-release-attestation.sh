#!/usr/bin/env bash
##
# Verify GitHub's attestation of a published tooling release and of each
# asset in '.published/', and that the tag points to the mirror commit.
#
# GitHub signs an attestation of the tag and the assets of every immutable
# release.
#
# Environment: GH_TOKEN, MIRROR_REPO, MIRROR_SHA, RELEASE_VERSION.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

gh release verify "${RELEASE_VERSION}" --repo "${MIRROR_REPO}"
for asset in .published/*; do
  gh release verify-asset "${RELEASE_VERSION}" "${asset}" --repo "${MIRROR_REPO}"
done

tag_sha="$(gh api "repos/${MIRROR_REPO}/commits/${RELEASE_VERSION}" --jq .sha)"
if [ "${tag_sha}" != "${MIRROR_SHA}" ]; then
  fail "Tag '${RELEASE_VERSION}' points to ${tag_sha}, not to ${MIRROR_SHA}."
fi
