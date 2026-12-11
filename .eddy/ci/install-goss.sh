#!/usr/bin/env bash
##
# Install goss and dgoss of a release, checked against their checksums.
#
# Environment: ARCH ('amd64' or 'arm64'), GITHUB_ENV, GITHUB_PATH,
# GOSS_VERSION (such as 'v0.4.10'), RUNNER_TEMP.
# Output: the install directory in GITHUB_PATH, 'GOSS_PATH' in GITHUB_ENV.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

dir="${RUNNER_TEMP}/goss"
mkdir -p "${dir}"
cd "${dir}"

base="https://github.com/goss-org/goss/releases/download/${GOSS_VERSION}"
archive="goss_${GOSS_VERSION#v}_linux_$([ "${ARCH}" = amd64 ] && echo x86_64 || echo arm64).tar.gz"

download "${base}/${archive}"
download "${base}/goss_${GOSS_VERSION#v}_SHA256SUMS"
grep " ${archive}\$" "goss_${GOSS_VERSION#v}_SHA256SUMS" | sha256sum -c -
tar -xzf "${archive}" goss

download "${base}/dgoss"
download "${base}/dgoss.sha256"
sha256sum -c dgoss.sha256

chmod +x goss dgoss
echo "${dir}" >>"${GITHUB_PATH}"
echo "GOSS_PATH=${dir}/goss" >>"${GITHUB_ENV}"
