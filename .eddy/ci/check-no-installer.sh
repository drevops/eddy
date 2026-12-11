#!/usr/bin/env bash
##
# Check that the prod build of the site in '.eddy/docs/build/' holds no
# installer at '/install'.
#
# A copy there would be the installer of the build, not of the latest
# release, which eddy.drevops.com/install redirects to.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

[ ! -e .eddy/docs/build/install ] || fail 'The prod build holds an installer at /install.'
