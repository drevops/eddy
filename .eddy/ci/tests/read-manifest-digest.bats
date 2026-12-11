#!/usr/bin/env bats
##
# Tests for read-manifest-digest.sh.

load _helper.bash

setup() {
  _helper_setup
  export TAG='ghcr.io/drevops/eddy-devcontainer-php8.3:5.4.0'
  mock_docker="$(mock_command docker)"
}

@test "Writes the manifest digest of the image" {
  mock_set_output "${mock_docker}" '"sha256:0123abcd"' 1

  run "${CI_DIR}/read-manifest-digest.sh"

  assert_success
  assert_equal 'digest=sha256:0123abcd' "$(cat "${GITHUB_OUTPUT}")"
  mock_assert_calls "docker 'buildx' 'imagetools' 'inspect' 'ghcr.io/drevops/eddy-devcontainer-php8.3:5.4.0' '--format' '{{json .Manifest.Digest}}'"
}

@test "Fails and writes no digest when the image can't be inspected" {
  mock_set_status "${mock_docker}" 1 1

  run "${CI_DIR}/read-manifest-digest.sh"

  assert_failure
  assert_equal '' "$(cat "${GITHUB_OUTPUT}")"
}
