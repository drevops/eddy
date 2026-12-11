#!/usr/bin/env bash
##
# Join the images of each architecture under the tags of the run.
#
# Each file in the digests directory is named after the digest of 1 image,
# without 'sha256:', as 'save-digest.sh' writes it.
#
# Usage: join-image-architectures.sh <digests-dir>
#
# Environment: DOCKER_METADATA_OUTPUT_JSON, IMAGE.

set -euo pipefail

cd "${1}"

# A process substitution hides the status of 'jq', so 'wait' returns it.
tags=()
while IFS= read -r tag; do tags+=(--tag "${tag}"); done < <(jq -r '.tags[]' <<<"${DOCKER_METADATA_OUTPUT_JSON}")
wait "$!"
annotations=()
while IFS= read -r annotation; do annotations+=(--annotation "${annotation}"); done < <(jq -r '.annotations[]' <<<"${DOCKER_METADATA_OUTPUT_JSON}")
wait "$!"
sources=()
for digest in *; do sources+=("${IMAGE}@sha256:${digest}"); done

docker buildx imagetools create "${tags[@]}" "${annotations[@]}" "${sources[@]}"
