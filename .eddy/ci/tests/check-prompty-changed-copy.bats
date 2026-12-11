#!/usr/bin/env bats
##
# Tests for check-prompty-changed-copy.sh.

load _helper.bash

setup() {
  _helper_setup
  mkdir -p .prompty
  printf '<?php\n\n// @embed-start class=Prompty version=1.4.0\nfinal class Prompty {}\n// @embed-end\n' >install.php
  mock_php="$(mock_command php)"
}

@test "Passes when the check fails on the changed copy" {
  mock_set_output "${mock_php}" 'FAIL  The embedded code does not match the marker hash' 1
  mock_set_status "${mock_php}" 1 1

  run "${CI_DIR}/check-prompty-changed-copy.sh"

  assert_success
  assert_output 'FAIL  The embedded code does not match the marker hash'
  mock_assert_calls "php '.prompty/embed.php' '--check' '.prompty/changed.php' '--sums' '.prompty/SHA256SUMS'"
}

@test "Indents the line after the marker in the copy only" {
  mock_set_output "${mock_php}" 'FAIL  The embedded code does not match the marker hash' 1
  mock_set_status "${mock_php}" 1 1

  run "${CI_DIR}/check-prompty-changed-copy.sh"

  assert_success
  run cat .prompty/changed.php
  assert_output '<?php

// @embed-start class=Prompty version=1.4.0
 final class Prompty {}
// @embed-end'
  assert_file_contains install.php "$(printf '1.4.0\nfinal class')"
}

@test "Fails when the check passes on the changed copy" {
  mock_set_output "${mock_php}" 'PASS  The embedded code matches the marker hash' 1

  run "${CI_DIR}/check-prompty-changed-copy.sh"

  assert_failure
  assert_output_contains '::error::The check passed on a changed copy of install.php.'
}

@test "Fails when the check fails for another reason" {
  mock_set_output "${mock_php}" 'FAIL  SHA256SUMS does not list embed.php' 1
  mock_set_status "${mock_php}" 1 1

  run "${CI_DIR}/check-prompty-changed-copy.sh"

  assert_failure
  assert_output 'FAIL  SHA256SUMS does not list embed.php'
}
