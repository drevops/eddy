#!/usr/bin/env bash
##
# Check the dev container images that a release names.
#
# Each image must exist under the tag that 'check-devcontainer-tag.sh' picked,
# carry an attestation from a 'main' run of 'eddy-publish-devcontainer.yml',
# and come from the '.eddy/devcontainer/' of the release commit. The template
# must pin the digest of its own image when it pins one.
#
# Environment: GH_TOKEN, GITHUB_REPOSITORY, GITHUB_SHA, IMAGE_PREFIX,
# IMAGE_TAG, PHP_VERSIONS, RELEASE_VERSION.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

signer="${GITHUB_REPOSITORY}/.github/workflows/eddy-publish-devcontainer.yml"
source_tree="$(git rev-parse "${GITHUB_SHA}:.eddy/devcontainer")"
declare -A digests

# 'eddy-publish-devcontainer.yml' refuses only the version of a published
# release, so the images of any other version can be pushed again under the
# projects that name them.
if [ "${IMAGE_TAG}" != "${RELEASE_VERSION}" ] && [ "$(gh release view "${IMAGE_TAG}" --repo "${GITHUB_REPOSITORY}" --json isDraft --jq .isDraft 2>/dev/null)" != false ]; then
  fail "${IMAGE_TAG}, which .devcontainer/devcontainer.json names, is not a published Eddy release. Release the images of ${RELEASE_VERSION} and name them in .devcontainer/devcontainer.json."
fi

for php in ${PHP_VERSIONS}; do
  image="${IMAGE_PREFIX}${php}:${IMAGE_TAG}"

  if ! digest="$(image_digest "${image}")"; then
    fail "${image} does not exist. Release the images with the 'Eddy - Publish devcontainer' workflow first, as RELEASING.md describes."
  fi
  digests[${php}]="${digest}"

  # Every later check reads this digest, which a moved tag can't change.
  if ! verified="$(gh attestation verify "oci://${IMAGE_PREFIX}${php}@${digest}" --repo "${GITHUB_REPOSITORY}" --signer-workflow "${signer}" --source-ref refs/heads/main --format json)"; then
    fail "${image} has no attestation from a run of 'eddy-publish-devcontainer.yml' on main."
  fi

  # A change to '.eddy/devcontainer/' between the image release and the tag
  # leaves the images out of step with the tag.
  built=false
  for sha in $(jq -r '.[].verificationResult.signature.certificate.sourceRepositoryDigest' <<<"${verified}" | sort -u); do
    if [ "$(git rev-parse --verify --quiet "${sha}:.eddy/devcontainer")" = "${source_tree}" ]; then
      built=true
      break
    fi
  done
  if [ "${built}" != true ]; then
    fail "${image} was not built from '.eddy/devcontainer/' of ${RELEASE_VERSION}. Release the images of ${RELEASE_VERSION} from a 'main' that holds it and name them in .devcontainer/devcontainer.json, or release a new version."
  fi

  echo "${image} is ${digest} and passes its provenance check."
done

# The template's own image, which a checkout of the tag starts.
template="$(template_image)"
php="${template#eddy-devcontainer-php}"
php="${php%%:*}"
reference="${template#*:}"
if [[ "${reference}" == *@* ]] && [ "${reference#*@}" != "${digests[${php}]:-}" ]; then
  fail ".devcontainer/devcontainer.json pins ${reference#*@}, not ${digests[${php}]:-no image}, the digest of ${IMAGE_PREFIX}${php}:${IMAGE_TAG}."
fi
