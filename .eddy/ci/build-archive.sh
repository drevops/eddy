#!/usr/bin/env bash
##
# Build a release archive of a git ref with 'git archive'.
#
# GitHub's own archives carry no promise that their bytes stay the same, so a
# release attaches an archive of its own.
#
# Usage: build-archive.sh <prefix> <ref>
#
# Environment: GITHUB_ENV, RELEASE_ARCHIVE.
# Output: '.release/<RELEASE_ARCHIVE>', and 'RELEASE_ARCHIVE_SHA256' in
# GITHUB_ENV.

set -euo pipefail

prefix="${1}"
ref="${2}"

mkdir -p .release
git archive --format=tar.gz --prefix="${prefix}/" --output=".release/${RELEASE_ARCHIVE}" "${ref}"

sha256="$(sha256sum ".release/${RELEASE_ARCHIVE}" | cut -d ' ' -f 1)"
echo "RELEASE_ARCHIVE_SHA256=${sha256}" >>"${GITHUB_ENV}"
echo "Archive: ${RELEASE_ARCHIVE} (${sha256})"
