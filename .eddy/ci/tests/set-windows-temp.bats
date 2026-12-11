#!/usr/bin/env bats
##
# Tests for set-windows-temp.sh.

load _helper.bash

@test "Points the temporary files and the Composer cache at RUNNER_TEMP" {
  export RUNNER_TEMP='D:\a\_temp'

  run "${CI_DIR}/set-windows-temp.sh"

  assert_success
  run cat "${GITHUB_ENV}"
  assert_output 'TEMP=D:\a\_temp
TMP=D:\a\_temp
COMPOSER_CACHE_DIR=D:\a\_temp\composer-cache'
}

@test "Keeps the variables that earlier steps wrote" {
  echo 'EARLIER=1' >"${GITHUB_ENV}"
  export RUNNER_TEMP='D:\a\_temp'

  run "${CI_DIR}/set-windows-temp.sh"

  assert_success
  assert_file_contains "${GITHUB_ENV}" 'EARLIER=1'
  assert_file_contains "${GITHUB_ENV}" 'TMP=D:\a\_temp'
}

@test "Fails without RUNNER_TEMP" {
  unset RUNNER_TEMP

  run "${CI_DIR}/set-windows-temp.sh"

  assert_failure
  assert_output_contains 'RUNNER_TEMP: unbound variable'
}
