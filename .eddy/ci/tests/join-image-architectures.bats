#!/usr/bin/env bats
##
# Tests for join-image-architectures.sh.

load _helper.bash

setup() {
  _helper_setup
  export IMAGE='ghcr.io/drevops/eddy-devcontainer-php8.3'

  # 1 digest per architecture, as 'save-digest.sh' writes them.
  mkdir -p "${RUNNER_TEMP}/digests"
  touch "${RUNNER_TEMP}/digests/aaaa1111" "${RUNNER_TEMP}/digests/bbbb2222"

  mock_docker="$(mock_command docker)"
}

# Print the metadata JSON of 'docker/metadata-action' with the tags passed
# and 2 annotations.
metadata_json() {
  local tags

  tags="$(printf '"%s",' "$@")"
  printf '{"tags":[%s],"labels":{},"annotations":["index:org.opencontainers.image.title=Eddy dev container","index:org.opencontainers.image.vendor=DrevOps"]}' "${tags%,}"
}

@test "Joins the architectures under 1 tag" {
  export DOCKER_METADATA_OUTPUT_JSON="$(metadata_json "${IMAGE}:canary")"

  run "${CI_DIR}/join-image-architectures.sh" "${RUNNER_TEMP}/digests"

  assert_success
  mock_assert_calls "docker 'buildx' 'imagetools' 'create' '--tag' 'ghcr.io/drevops/eddy-devcontainer-php8.3:canary' '--annotation' 'index:org.opencontainers.image.title=Eddy dev container' '--annotation' 'index:org.opencontainers.image.vendor=DrevOps' 'ghcr.io/drevops/eddy-devcontainer-php8.3@sha256:aaaa1111' 'ghcr.io/drevops/eddy-devcontainer-php8.3@sha256:bbbb2222'"
}

@test "Joins the architectures under the version and 'latest'" {
  export DOCKER_METADATA_OUTPUT_JSON="$(metadata_json "${IMAGE}:5.5.0" "${IMAGE}:latest")"

  run "${CI_DIR}/join-image-architectures.sh" "${RUNNER_TEMP}/digests"

  assert_success
  mock_assert_calls "docker 'buildx' 'imagetools' 'create' '--tag' 'ghcr.io/drevops/eddy-devcontainer-php8.3:5.5.0' '--tag' 'ghcr.io/drevops/eddy-devcontainer-php8.3:latest' '--annotation' 'index:org.opencontainers.image.title=Eddy dev container' '--annotation' 'index:org.opencontainers.image.vendor=DrevOps' 'ghcr.io/drevops/eddy-devcontainer-php8.3@sha256:aaaa1111' 'ghcr.io/drevops/eddy-devcontainer-php8.3@sha256:bbbb2222'"
}

@test "Fails when the images can't be joined" {
  export DOCKER_METADATA_OUTPUT_JSON="$(metadata_json "${IMAGE}:canary")"
  mock_set_status "${mock_docker}" 1 1

  run "${CI_DIR}/join-image-architectures.sh" "${RUNNER_TEMP}/digests"

  assert_failure
}

@test "Fails without the metadata of the tags" {
  run "${CI_DIR}/join-image-architectures.sh" "${RUNNER_TEMP}/digests"

  assert_failure
  assert_output_contains 'DOCKER_METADATA_OUTPUT_JSON: unbound variable'
  mock_assert_not_called docker
}

@test "Fails when the metadata holds no annotations" {
  export DOCKER_METADATA_OUTPUT_JSON="{\"tags\":[\"${IMAGE}:canary\"]}"

  run "${CI_DIR}/join-image-architectures.sh" "${RUNNER_TEMP}/digests"

  assert_failure
  assert_output_contains 'Cannot iterate over null'
  mock_assert_not_called docker
}
