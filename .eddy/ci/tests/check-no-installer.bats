#!/usr/bin/env bats
##
# Tests for check-no-installer.sh.

load _helper.bash

setup() {
  _helper_setup
  mkdir -p .eddy/docs/build
  printf '<html></html>\n' >.eddy/docs/build/index.html
}

@test "Passes for a build without an installer" {
  run "${CI_DIR}/check-no-installer.sh"

  assert_success
}

@test "Fails for a build with an installer file" {
  printf '<?php\n' >.eddy/docs/build/install

  run "${CI_DIR}/check-no-installer.sh"

  assert_failure
  assert_output_contains '::error::The prod build holds an installer at /install.'
}

@test "Fails for a build with an installer directory" {
  mkdir -p .eddy/docs/build/install

  run "${CI_DIR}/check-no-installer.sh"

  assert_failure
  assert_output_contains '::error::The prod build holds an installer at /install.'
}
