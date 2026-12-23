#!/usr/bin/env bats
##
# Tests for run-parallel.sh.

load _helper.bash

@test "Prints the output of each command in the order of the arguments" {
  run "${CI_DIR}/run-parallel.sh" 'sleep 1; echo first' 'echo second; echo problem >&2'

  assert_success
  assert_output "::group::sleep 1; echo first
first
::endgroup::
::group::echo second; echo problem >&2
second
problem
::endgroup::"
}

@test "Runs the commands at the same time" {
  # Each command waits for a file that the other one writes.
  local wait_for='for _ in $(seq 1 50); do [ -f "${file}" ] && exit 0; sleep 0.1; done; exit 1'

  run "${CI_DIR}/run-parallel.sh" "touch one; file=two; ${wait_for}" "touch two; file=one; ${wait_for}"

  assert_success
}

@test "Fails when the first command fails and still runs the others to their end" {
  run "${CI_DIR}/run-parallel.sh" 'echo broken; exit 3' 'sleep 1; touch finished'

  assert_failure
  assert_output_contains 'broken'
  assert_output_contains '::error::Exit code 3: echo broken; exit 3'
  assert_file_exists "${WORK_DIR}/finished"
}

@test "Fails when the last command fails" {
  run "${CI_DIR}/run-parallel.sh" 'echo fine' 'exit 2'

  assert_failure
  assert_output_contains 'fine'
  assert_output_contains '::error::Exit code 2: exit 2'
}

@test "Passes the environment to the commands" {
  export AHOY_VERSION='3.0.2'

  run "${CI_DIR}/run-parallel.sh" 'echo "version ${AHOY_VERSION}"'

  assert_success
  assert_output_contains 'version 3.0.2'
}

@test "Fails without commands" {
  run "${CI_DIR}/run-parallel.sh"

  assert_failure
  assert_output '::error::No commands to run.'
}
