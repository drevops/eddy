#!/usr/bin/env bash
##
# Write 'SHA256SUMS' of the files passed, in the current directory.
#
# Usage: generate-checksums.sh <file>...

set -euo pipefail

sha256sum "$@" >SHA256SUMS
