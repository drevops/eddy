#!/usr/bin/env bash
##
# Save the digest of a pushed image as an empty file named after it.
#
# Environment: DIGEST (such as 'sha256:...'), RUNNER_TEMP.
# Output: '${RUNNER_TEMP}/digests/<digest without sha256:>'.

set -euo pipefail

mkdir -p "${RUNNER_TEMP}/digests"
touch "${RUNNER_TEMP}/digests/${DIGEST#sha256:}"
