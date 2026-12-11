#!/usr/bin/env bash
##
# Verify the attestations of release assets in the current directory.
#
# Usage: verify-attestations.sh [--check-sums] [--signer <workflow>] <bundle> <asset>...
#
# --check-sums  Check the assets against 'SHA256SUMS' first.
# --signer      Accept only attestations that a run of this workflow on 'main'
#               signed, such as '.github/workflows/eddy-mirror-tooling.yml'.
#
# Environment: GH_TOKEN, GITHUB_REPOSITORY.

set -euo pipefail

check_sums=false
signer_args=()

while [ "$#" -gt 0 ]; do
  case "${1}" in
    --check-sums)
      check_sums=true
      shift
      ;;
    --signer)
      signer_args=(--signer-workflow "${GITHUB_REPOSITORY}/${2}" --source-ref refs/heads/main)
      shift 2
      ;;
    *)
      break
      ;;
  esac
done

bundle="${1}"
shift

if [ "${check_sums}" = true ]; then
  sha256sum --check SHA256SUMS
fi

for asset in "$@"; do
  gh attestation verify "${asset}" --bundle "${bundle}" --repo "${GITHUB_REPOSITORY}" ${signer_args[@]+"${signer_args[@]}"}
done
