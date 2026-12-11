#!/usr/bin/env bash
##
# Set the name of the dev container image of a PHP version.
#
# Environment: GITHUB_ENV, IMAGE_PREFIX, PHP.
# Output: 'IMAGE' in GITHUB_ENV.

set -euo pipefail

echo "IMAGE=${IMAGE_PREFIX}${PHP}" >>"${GITHUB_ENV}"
