#!/usr/bin/env bats
##
# Tests for check-devcontainer-images.sh.

load _helper.bash

setup() {
  # bats calls only the last setup(), so the helper's runs first.
  _helper_setup
  BUILD_SHA="$(fixture_git_repo "${WORK_DIR}" '.eddy/devcontainer/Dockerfile=FROM php')"
  export BUILD_SHA
  export GITHUB_SHA="$(fixture_git_commit "${WORK_DIR}" 'README.md=Release')"
  export IMAGE_PREFIX='ghcr.io/drevops/eddy-devcontainer-php'
  export PHP_VERSIONS='8.3 8.4 8.5'
  export RELEASE_VERSION='5.4.2'
  export IMAGE_TAG='5.4.2'
  fixture_devcontainer 'eddy-devcontainer-php8.3:5.4.2'

  mock_docker="$(mock_command docker)"
  mock_gh="$(mock_command gh)"
}

# Answer 'docker buildx imagetools inspect' for the image of each PHP version
# passed, with a digest made of the version's digits.
mock_digests() {
  local php spec

  for php in "$@"; do
    spec="$(mock_spec_add "${mock_docker}")"
    mock_spec_arg "${spec}" 4 equals "${IMAGE_PREFIX}${php}:${IMAGE_TAG}"
    mock_spec_set_output "${spec}" "\"sha256:${php//./}\""
  done
}

# Answer 'gh attestation verify' for the image of each PHP version passed,
# with a certificate that names the commit in BUILD_SHA.
mock_attestations() {
  local php spec

  for php in "$@"; do
    spec="$(mock_spec_add "${mock_gh}")"
    mock_spec_arg "${spec}" 1 equals 'attestation'
    mock_spec_arg "${spec}" 3 equals "oci://${IMAGE_PREFIX}${php}@sha256:${php//./}"
    mock_spec_set_output "${spec}" "[{\"verificationResult\":{\"signature\":{\"certificate\":{\"sourceRepositoryDigest\":\"${BUILD_SHA}\"}}}}]"
  done
}

# Answer 'gh release view' for IMAGE_TAG with the release state: 'published',
# 'draft', 'none' for a missing release, or 'error' for a failed lookup.
mock_release() {
  local spec="$(mock_spec_add "${mock_gh}")"

  mock_spec_arg "${spec}" 1 equals 'release'
  mock_spec_arg "${spec}" 3 equals "${IMAGE_TAG}"

  case "${1}" in
    none)
      mock_spec_set_status "${spec}" 1
      mock_spec_set_side_effect "${spec}" "echo 'release not found' >&2"
      ;;
    error)
      mock_spec_set_status "${spec}" 1
      mock_spec_set_side_effect "${spec}" "echo 'HTTP 502: Bad Gateway' >&2"
      ;;
    *)
      mock_spec_set_output "${spec}" "${1}"
      ;;
  esac
}

@test "Passes when the images of the release are attested and built from its tree" {
  mock_digests 8.3 8.4 8.5
  mock_attestations 8.3 8.4 8.5

  run "${CI_DIR}/check-devcontainer-images.sh"

  assert_success
  assert_output_contains "${IMAGE_PREFIX}8.3:5.4.2 is sha256:83 and passes its provenance check."
  assert_output_contains "${IMAGE_PREFIX}8.4:5.4.2 is sha256:84 and passes its provenance check."
  assert_output_contains "${IMAGE_PREFIX}8.5:5.4.2 is sha256:85 and passes its provenance check."
}

@test "Verifies each attestation against the main runs of the publish workflow" {
  mock_digests 8.3
  mock_attestations 8.3
  export PHP_VERSIONS='8.3'

  run "${CI_DIR}/check-devcontainer-images.sh"

  assert_success
  assert_equal "attestation verify oci://${IMAGE_PREFIX}8.3@sha256:83 --repo drevops/eddy --signer-workflow drevops/eddy/.github/workflows/eddy-publish-devcontainer.yml --source-ref refs/heads/main --format json" "$(mock_get_call_args "${mock_gh}" 1)"
}

@test "Passes with the images of an earlier published release" {
  export IMAGE_TAG='5.4.0'
  fixture_devcontainer 'eddy-devcontainer-php8.3:5.4.0'
  mock_release 'published'
  mock_digests 8.3 8.4 8.5
  mock_attestations 8.3 8.4 8.5

  run "${CI_DIR}/check-devcontainer-images.sh"

  assert_success
  assert_output_contains "${IMAGE_PREFIX}8.5:5.4.0 is sha256:85 and passes its provenance check."
}

@test "Fails with the images of an earlier draft release" {
  export IMAGE_TAG='5.4.1'
  mock_release 'draft'

  run "${CI_DIR}/check-devcontainer-images.sh"

  assert_failure
  assert_output_contains '::error::5.4.1, which .devcontainer/devcontainer.json names, is not a published Eddy release.'
}

@test "Fails with the images of a version that has no release" {
  export IMAGE_TAG='5.4.1'
  mock_release 'none'

  run "${CI_DIR}/check-devcontainer-images.sh"

  assert_failure
  assert_output_contains '::error::5.4.1, which .devcontainer/devcontainer.json names, is not a published Eddy release.'
}

@test "Reports a failed lookup of the earlier release as its own error" {
  export IMAGE_TAG='5.4.1'
  mock_release 'error'

  run "${CI_DIR}/check-devcontainer-images.sh"

  assert_failure
  assert_output_contains "::error::Could not read release '5.4.1'."
  assert_output_not_contains 'is not a published Eddy release'
}

@test "Fails when an image does not exist" {
  mock_digests 8.3
  mock_attestations 8.3
  local spec="$(mock_spec_add "${mock_docker}")"
  mock_spec_arg "${spec}" 4 equals "${IMAGE_PREFIX}8.4:5.4.2"
  mock_spec_set_status "${spec}" 1

  run "${CI_DIR}/check-devcontainer-images.sh"

  assert_failure
  assert_output_contains "::error::${IMAGE_PREFIX}8.4:5.4.2 does not exist."
}

@test "Fails when an image has no attestation" {
  mock_digests 8.3
  local spec="$(mock_spec_add "${mock_gh}")"
  mock_spec_arg "${spec}" 1 equals 'attestation'
  mock_spec_set_status "${spec}" 1

  run "${CI_DIR}/check-devcontainer-images.sh"

  assert_failure
  assert_output_contains "::error::${IMAGE_PREFIX}8.3:5.4.2 has no attestation from a run of 'eddy-publish-devcontainer.yml' on main."
}

@test "Fails when the release changed the image definition after the build" {
  export GITHUB_SHA="$(fixture_git_commit "${WORK_DIR}" '.eddy/devcontainer/Dockerfile=FROM php:changed')"
  mock_digests 8.3
  mock_attestations 8.3

  run "${CI_DIR}/check-devcontainer-images.sh"

  assert_failure
  assert_output_contains "::error::${IMAGE_PREFIX}8.3:5.4.2 was not built from '.eddy/devcontainer/' of 5.4.2."
}

@test "Passes when a change to the image definition was reverted before the release" {
  fixture_git_commit "${WORK_DIR}" '.eddy/devcontainer/Dockerfile=FROM php:changed' >/dev/null
  export GITHUB_SHA="$(fixture_git_commit "${WORK_DIR}" '.eddy/devcontainer/Dockerfile=FROM php')"
  mock_digests 8.3
  mock_attestations 8.3
  export PHP_VERSIONS='8.3'

  run "${CI_DIR}/check-devcontainer-images.sh"

  assert_success
}

@test "Passes when the template pins the digest of its image" {
  fixture_devcontainer 'eddy-devcontainer-php8.3:5.4.2@sha256:83'
  mock_digests 8.3 8.4 8.5
  mock_attestations 8.3 8.4 8.5

  run "${CI_DIR}/check-devcontainer-images.sh"

  assert_success
}

@test "Fails when the template pins another digest" {
  fixture_devcontainer 'eddy-devcontainer-php8.3:5.4.2@sha256:99'
  mock_digests 8.3 8.4 8.5
  mock_attestations 8.3 8.4 8.5

  run "${CI_DIR}/check-devcontainer-images.sh"

  assert_failure
  assert_output_contains "::error::.devcontainer/devcontainer.json pins sha256:99, not sha256:83, the digest of ${IMAGE_PREFIX}8.3:5.4.2."
}
