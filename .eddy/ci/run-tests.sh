#!/usr/bin/env bash
##
# Run 1 group of the PHPUnit suite in '.eddy/tests', from the repository root.
#
# Usage: run-tests.sh [--coverage]
#
# --coverage  Run the 'test-coverage' script instead of 'test'.
#
# Environment: EXCLUDE_GROUP (a group to leave out, if any), GROUP.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

script='test'

case "${1:-}" in
  '') ;;
  --coverage) script=test-coverage ;;
  *) fail "Usage: run-tests.sh [--coverage]" ;;
esac

composer --working-dir=.eddy/tests "${script}" -- --group="${GROUP}" ${EXCLUDE_GROUP:+"--exclude-group=${EXCLUDE_GROUP}"}
