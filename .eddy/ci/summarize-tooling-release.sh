#!/usr/bin/env bash
##
# Add the commits and the archive checksum of a tooling release to the job
# summary, where the reviewer of the release job reads them.
#
# Environment: GITHUB_REPOSITORY, GITHUB_SHA, GITHUB_STEP_SUMMARY, MIRROR_REPO,
# MIRROR_SHA, RELEASE_ARCHIVE, RELEASE_VERSION.

set -euo pipefail

{
  echo "## Tooling ${RELEASE_VERSION}"
  echo
  echo "| | |"
  echo "|---|---|"
  echo "| Mirror commit | [\`${MIRROR_SHA}\`](https://github.com/${MIRROR_REPO}/commit/${MIRROR_SHA}) |"
  echo "| Source commit | [\`${GITHUB_SHA}\`](https://github.com/${GITHUB_REPOSITORY}/commit/${GITHUB_SHA}) |"
  echo "| \`${RELEASE_ARCHIVE}\` | \`$(cut -d ' ' -f 1 .release/SHA256SUMS)\` |"
} >>"${GITHUB_STEP_SUMMARY}"
