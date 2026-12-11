#!/usr/bin/env bats
##
# Tests for save-digest.sh.

load _helper.bash

@test "Saves the digest as an empty file named after it" {
  export DIGEST='sha256:0123abcd'

  run "${CI_DIR}/save-digest.sh"

  assert_success
  assert_file_exists "${RUNNER_TEMP}/digests/0123abcd"
  assert_equal '0123abcd' "$(ls "${RUNNER_TEMP}/digests")"
  assert_equal '' "$(cat "${RUNNER_TEMP}/digests/0123abcd")"
}

@test "Adds to the digests already saved" {
  mkdir -p "${RUNNER_TEMP}/digests"
  touch "${RUNNER_TEMP}/digests/aaaa"
  export DIGEST='sha256:bbbb'

  run "${CI_DIR}/save-digest.sh"

  assert_success
  assert_equal "$(printf 'aaaa\nbbbb')" "$(ls "${RUNNER_TEMP}/digests")"
}
