#!/usr/bin/env bash
##
# Check that Prompty's 'embed.php --check' fails on a copy of 'install.php'
# whose embedded code is changed, so the check can't pass without checking
# anything.
#
# Output: '.prompty/changed.php' and '.prompty/changed.txt'.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

# Indent the line after the marker. 'sed' writes a new file rather than
# editing in place, since GNU and BSD 'sed -i' take different arguments.
sed '/@embed-start/{n;s/^/ /;}' install.php >.prompty/changed.php

if php .prompty/embed.php --check .prompty/changed.php --sums .prompty/SHA256SUMS >.prompty/changed.txt; then
  fail 'The check passed on a changed copy of install.php.'
fi

cat .prompty/changed.txt
grep -q 'FAIL  The embedded code does not match the marker hash' .prompty/changed.txt
