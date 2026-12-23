#!/usr/bin/env bash
##
# Run commands at the same time and print the output of each in a log group.
#
# Every command runs to its end, so a failure doesn't hide the result of
# another command. Exits with 1 when any command fails.
#
# Arguments: 1 command line per argument, which Bash runs.
# Environment: RUNNER_TEMP.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

[ "$#" -gt 0 ] || fail 'No commands to run.'

commands=("$@")
pids=()

for index in "${!commands[@]}"; do
  bash -c "${commands[index]}" >"${RUNNER_TEMP}/parallel-${index}.log" 2>&1 &
  pids+=("$!")
done

failed=0

for index in "${!commands[@]}"; do
  status=0
  wait "${pids[index]}" || status=$?

  echo "::group::${commands[index]}"
  cat "${RUNNER_TEMP}/parallel-${index}.log"
  echo '::endgroup::'

  if [ "${status}" -ne 0 ]; then
    echo "::error::Exit code ${status}: ${commands[index]}"
    failed=1
  fi
done

exit "${failed}"
