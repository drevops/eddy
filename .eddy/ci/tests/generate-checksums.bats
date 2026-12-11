#!/usr/bin/env bats
##
# Tests for generate-checksums.sh.

load _helper.bash

@test "Writes the checksums of the files passed" {
  printf 'installer\n' >install.php
  printf 'archive\n' >eddy-5.4.0.tar.gz
  printf 'other\n' >other.txt

  run "${CI_DIR}/generate-checksums.sh" install.php eddy-5.4.0.tar.gz

  assert_success
  assert_equal 2 "$(wc -l <SHA256SUMS | tr -d ' ')"
  assert_file_contains SHA256SUMS "$(sha256sum install.php)"
  assert_file_contains SHA256SUMS "$(sha256sum eddy-5.4.0.tar.gz)"
  assert_file_not_contains SHA256SUMS 'other.txt'

  run sha256sum --check SHA256SUMS
  assert_success
}

@test "Fails for a missing file" {
  run "${CI_DIR}/generate-checksums.sh" missing.tar.gz

  assert_failure
}
