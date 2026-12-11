#!/usr/bin/env bash
##
# Install an Ahoy release, checked against the checksums file of the release.
#
# Environment: AHOY_VERSION, GITHUB_PATH, RUNNER_ARCH, RUNNER_OS,
# RUNNER_TOOL_CACHE.
# Output: '<RUNNER_TOOL_CACHE>/ahoy/ahoy' ('ahoy.exe' on Windows), and its
# directory in GITHUB_PATH.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

case "${RUNNER_ARCH}" in
  X64) architecture=amd64 ;;
  ARM64) architecture=arm64 ;;
  *) fail "No Ahoy release asset for the ${RUNNER_ARCH} architecture." ;;
esac

# macOS ships 'shasum' rather than the coreutils 'sha256sum'.
case "${RUNNER_OS}" in
  Linux)
    file="ahoy-bin-linux-${architecture}-static"
    binary=ahoy
    checksum=(sha256sum)
    ;;
  macOS)
    file="ahoy-bin-darwin-${architecture}"
    binary=ahoy
    checksum=(shasum -a 256)
    ;;
  Windows)
    file="ahoy-bin-windows-${architecture}.exe"
    binary=ahoy.exe
    checksum=(sha256sum)
    ;;
  *) fail "No Ahoy release asset for ${RUNNER_OS}." ;;
esac

dir="${RUNNER_TOOL_CACHE}/ahoy"
mkdir -p "${dir}"
cd "${dir}"

base="https://github.com/ahoy-cli/ahoy/releases/download/v${AHOY_VERSION}"
download "${base}/${file}"
download "${base}/ahoy_${AHOY_VERSION}_checksums.txt"
grep "  ${file}\$" "ahoy_${AHOY_VERSION}_checksums.txt" | "${checksum[@]}" -c -

mv "${file}" "${binary}"
chmod +x "${binary}"
echo "${dir}" >>"${GITHUB_PATH}"
