#!/usr/bin/env bats
##
# Tests for set-image-name.sh.

load _helper.bash

@test "Names the image of the PHP version" {
  export IMAGE_PREFIX='ghcr.io/drevops/eddy-devcontainer-php'
  export PHP='8.4'

  run "${CI_DIR}/set-image-name.sh"

  assert_success
  assert_equal 'IMAGE=ghcr.io/drevops/eddy-devcontainer-php8.4' "$(cat "${GITHUB_ENV}")"
}

@test "Fails without a PHP version" {
  export IMAGE_PREFIX='ghcr.io/drevops/eddy-devcontainer-php'

  run "${CI_DIR}/set-image-name.sh"

  assert_failure
  assert_equal '' "$(cat "${GITHUB_ENV}")"
}
