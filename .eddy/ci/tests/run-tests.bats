#!/usr/bin/env bats
##
# Tests for run-tests.sh.

load _helper.bash

setup() {
  _helper_setup
  export GROUP='p3'
  mock_composer="$(mock_command composer)"
}

@test "Runs a group" {
  run "${CI_DIR}/run-tests.sh"

  assert_success
  mock_assert_calls "composer '--working-dir=.eddy/tests' 'test' '--' '--group=p3'"
}

@test "Runs a group with coverage" {
  export GROUP='p0'

  run "${CI_DIR}/run-tests.sh" --coverage

  assert_success
  mock_assert_calls "composer '--working-dir=.eddy/tests' 'test-coverage' '--' '--group=p0'"
}

@test "Leaves out an excluded group" {
  export EXCLUDE_GROUP='posix'

  run "${CI_DIR}/run-tests.sh"

  assert_success
  mock_assert_calls "composer '--working-dir=.eddy/tests' 'test' '--' '--group=p3' '--exclude-group=posix'"
}

@test "Leaves out an excluded group with coverage" {
  export GROUP='p0'
  export EXCLUDE_GROUP='posix'

  run "${CI_DIR}/run-tests.sh" --coverage

  assert_success
  mock_assert_calls "composer '--working-dir=.eddy/tests' 'test-coverage' '--' '--group=p0' '--exclude-group=posix'"
}

@test "Passes no exclusion for an empty excluded group" {
  export EXCLUDE_GROUP=''

  run "${CI_DIR}/run-tests.sh"

  assert_success
  mock_assert_calls "composer '--working-dir=.eddy/tests' 'test' '--' '--group=p3'"
}

@test "Fails when the tests fail" {
  mock_set_status "${mock_composer}" 1 1

  run "${CI_DIR}/run-tests.sh"

  assert_failure
}

@test "Fails on an unknown argument" {
  run "${CI_DIR}/run-tests.sh" --verbose

  assert_failure
  assert_output_contains '::error::Usage: run-tests.sh [--coverage]'
  mock_assert_no_calls
}
