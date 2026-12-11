#!/usr/bin/env bats
##
# Tests for read-template-tag.sh.

load _helper.bash

@test "Reads the tag of the template's image" {
  fixture_devcontainer 'eddy-devcontainer-php8.3:5.4.0'

  run "${CI_DIR}/read-template-tag.sh"

  assert_success
  assert_equal 'TEMPLATE_TAG=5.4.0' "$(cat "${GITHUB_ENV}")"
}

@test "Reads the tag without the digest that the template pins" {
  fixture_devcontainer "eddy-devcontainer-php8.3:5.4.0-rc.1@sha256:$(printf 'a1%.0s' {1..32})"

  run "${CI_DIR}/read-template-tag.sh"

  assert_success
  assert_equal 'TEMPLATE_TAG=5.4.0-rc.1' "$(cat "${GITHUB_ENV}")"
}

@test "Fails when the template names no dev container image" {
  mkdir -p .devcontainer
  printf '{\n  "image": "mcr.microsoft.com/devcontainers/php:8.3"\n}\n' >.devcontainer/devcontainer.json

  run "${CI_DIR}/read-template-tag.sh"

  assert_failure
  assert_output_contains '::error::.devcontainer/devcontainer.json names no image tag.'
  assert_equal '' "$(cat "${GITHUB_ENV}")"
}

@test "Fails when the template's image has a digest but no tag" {
  fixture_devcontainer 'eddy-devcontainer-php8.3:@sha256:a1'

  run "${CI_DIR}/read-template-tag.sh"

  assert_failure
  assert_output_contains '::error::.devcontainer/devcontainer.json names no image tag.'
  assert_equal '' "$(cat "${GITHUB_ENV}")"
}

@test "Fails without a dev container file" {
  run "${CI_DIR}/read-template-tag.sh"

  assert_failure
  assert_output_contains '::error::.devcontainer/devcontainer.json names no image tag.'
}
