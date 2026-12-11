#!/usr/bin/env bats
##
# Tests for check-mirror-commit.sh.

load _helper.bash

setup() {
  _helper_setup
  export MIRROR_URL='https://github.com/drevops/eddy-tooling.git'
  export GITHUB_SHA="$(fixture_git_repo "${WORK_DIR}" '.eddy/tooling/composer.json={}' '.eddy/tooling/src/eddy-info=info' 'README.md=Eddy')"

  MIRROR_DIR="${BATS_TEST_TMPDIR}/mirror"
  REAL_GIT="$(command -v git)"
  export MIRROR_DIR REAL_GIT
}

# Mock git, forwarding every call that no specification accepts. The fixtures
# come first, so the call log holds only the calls of the script.
mock_git_forward() {
  mock_git="$(mock_command git)"
  mock_set_forward "${mock_git}"
}

# Answer 'git fetch' of the mirror commit by fetching it from MIRROR_DIR.
mock_fetch() {
  mock_git_forward
  local spec="$(mock_spec_add "${mock_git}")"

  mock_spec_arg "${spec}" 1 equals 'fetch'
  mock_spec_arg "${spec}" 6 equals "${MIRROR_URL}"
  mock_spec_arg "${spec}" 7 equals "${MIRROR_SHA}"
  mock_spec_set_side_effect "${spec}" '"${REAL_GIT}" fetch --quiet --no-tags "${MIRROR_DIR}" HEAD'
}

@test "Passes when the mirror commit holds the tooling of the source commit" {
  export MIRROR_SHA="$(fixture_git_repo "${MIRROR_DIR}" 'composer.json={}' 'src/eddy-info=info')"
  mock_fetch

  run "${CI_DIR}/check-mirror-commit.sh"

  assert_success
  assert_equal "fetch --quiet --no-tags --depth 1 ${MIRROR_URL} ${MIRROR_SHA}" "$(mock_get_call_args "${mock_git}" 1)"
  assert_file_contains "${GITHUB_OUTPUT}" "sha=${MIRROR_SHA}"
  assert_file_contains "${GITHUB_ENV}" "MIRROR_SHA=${MIRROR_SHA}"
}

@test "Fails when the mirror commit holds other tooling" {
  export MIRROR_SHA="$(fixture_git_repo "${MIRROR_DIR}" 'composer.json={}' 'src/eddy-info=changed')"
  mock_fetch

  run "${CI_DIR}/check-mirror-commit.sh"

  assert_failure
  assert_output_contains "::error::Mirror commit ${MIRROR_SHA} does not hold '.eddy/tooling/' of ${GITHUB_SHA}."
  assert_file_not_contains "${GITHUB_OUTPUT}" 'sha='
  assert_file_not_contains "${GITHUB_ENV}" 'MIRROR_SHA'
}

@test "Fails when the mirror commit holds the whole source tree" {
  export MIRROR_SHA="$(fixture_git_repo "${MIRROR_DIR}" '.eddy/tooling/composer.json={}' '.eddy/tooling/src/eddy-info=info' 'README.md=Eddy')"
  mock_fetch

  run "${CI_DIR}/check-mirror-commit.sh"

  assert_failure
  assert_output_contains "::error::Mirror commit ${MIRROR_SHA} does not hold '.eddy/tooling/' of ${GITHUB_SHA}."
}

@test "Fails when the mirror commit can't be fetched" {
  export MIRROR_SHA="$(printf 'b2%.0s' {1..20})"
  mock_git_forward
  local spec="$(mock_spec_add "${mock_git}")"
  mock_spec_arg "${spec}" 1 equals 'fetch'
  mock_spec_set_status "${spec}" 128

  run "${CI_DIR}/check-mirror-commit.sh"

  assert_failure
  assert_equal 1 "$(mock_get_call_num "${mock_git}")"
  assert_file_not_contains "${GITHUB_OUTPUT}" 'sha='
}
