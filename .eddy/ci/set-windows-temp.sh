#!/usr/bin/env bash
##
# Point the temporary files and the Composer cache of later steps at
# RUNNER_TEMP.
#
# The tests build every project under the system temp directory, which is on
# the slower C: drive of a Windows runner. RUNNER_TEMP is on D:.
#
# Environment: GITHUB_ENV, RUNNER_TEMP.
# Output: 'TEMP', 'TMP' and 'COMPOSER_CACHE_DIR' in GITHUB_ENV.

set -euo pipefail

{
  echo "TEMP=${RUNNER_TEMP}"
  echo "TMP=${RUNNER_TEMP}"
  echo "COMPOSER_CACHE_DIR=${RUNNER_TEMP}\\composer-cache"
} >>"${GITHUB_ENV}"
