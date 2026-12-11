#!/usr/bin/env bats
##
# Tests for check-tooling-version.sh.

load _helper.bash

setup() {
  _helper_setup
  export MIRROR_REPO='drevops/eddy-tooling'
  export MIRROR_URL='https://github.com/drevops/eddy-tooling.git'
  mock_git="$(mock_command git)"
}

# Answer 'git ls-remote' of the mirror with a tag for each version passed.
mock_tags() {
  local spec="$(mock_spec_add "${mock_git}")"
  local output='' tag

  mock_spec_arg "${spec}" 1 equals 'ls-remote'
  mock_spec_arg "${spec}" 2 equals '--tags'
  mock_spec_arg "${spec}" 3 equals '--refs'
  mock_spec_arg "${spec}" 4 equals "${MIRROR_URL}"

  for tag in "$@"; do
    output+="$(printf 'a1%.0s' {1..20})	refs/tags/${tag}"$'\n'
  done
  mock_spec_set_output "${spec}" "${output}"
}

# Run the script for a version, and print 'ok' with the line written to
# GITHUB_ENV, or 'failed:' with the script's output.
check_version() {
  : >"${GITHUB_ENV}"

  if RELEASE_VERSION="${1}" "${CI_DIR}/check-tooling-version.sh" >"${BATS_TEST_TMPDIR}/out" 2>&1; then
    echo "ok $(cat "${GITHUB_ENV}")"
  else
    echo "failed: $(cat "${BATS_TEST_TMPDIR}/out")"
  fi
}

provide_versions() {
  local invalid='is not a version such as 1.3.0, 1.3.0-beta.1 or 1.3.0-rc.1.'

  dataprovider_case "release" "1.3.0" "ok RELEASE_ARCHIVE=eddy-tooling-1.3.0.tar.gz"
  dataprovider_case "alpha" "1.3.0-alpha" "ok RELEASE_ARCHIVE=eddy-tooling-1.3.0-alpha.tar.gz"
  dataprovider_case "beta with a number" "1.3.0-beta1" "ok RELEASE_ARCHIVE=eddy-tooling-1.3.0-beta1.tar.gz"
  dataprovider_case "beta with a dotted number" "1.3.0-beta.1" "ok RELEASE_ARCHIVE=eddy-tooling-1.3.0-beta.1.tar.gz"
  dataprovider_case "rc with a dotted number" "1.3.0-rc.2" "ok RELEASE_ARCHIVE=eddy-tooling-1.3.0-rc.2.tar.gz"
  dataprovider_case "major and minor only" "1.3" "::error::'1.3' ${invalid}"
  dataprovider_case "leading v" "v1.3.0" "::error::'v1.3.0' ${invalid}"
  dataprovider_case "dev suffix" "1.3.0-dev" "::error::'1.3.0-dev' ${invalid}"
  dataprovider_case "uppercase suffix" "1.3.0-RC1" "::error::'1.3.0-RC1' ${invalid}"
  dataprovider_case "suffix with 2 numbers" "1.3.0-rc.1.2" "::error::'1.3.0-rc.1.2' ${invalid}"
  dataprovider_case "build metadata" "1.3.0+build" "::error::'1.3.0+build' ${invalid}"
  dataprovider_case "empty" "" "::error::'' ${invalid}"
}

@test "Accepts only versions that Composer and GitHub both read" {
  mock_set_output "${mock_git}" ''

  dataprovider_run_cases "check_version" "provide_versions"
}

@test "Passes for a version higher than every release" {
  mock_tags 1.1.0 1.2.0 1.2.1 1.3.0-rc.1
  export RELEASE_VERSION='1.3.0'

  run "${CI_DIR}/check-tooling-version.sh"

  assert_success
  assert_file_contains "${GITHUB_ENV}" 'RELEASE_ARCHIVE=eddy-tooling-1.3.0.tar.gz'
}

@test "Passes for the first release" {
  mock_tags
  export RELEASE_VERSION='0.1.0'

  run "${CI_DIR}/check-tooling-version.sh"

  assert_success
  assert_file_contains "${GITHUB_ENV}" 'RELEASE_ARCHIVE=eddy-tooling-0.1.0.tar.gz'
}

@test "Passes for another pre-release of an unreleased version" {
  mock_tags 1.2.0 1.3.0-rc.1
  export RELEASE_VERSION='1.3.0-rc.2'

  run "${CI_DIR}/check-tooling-version.sh"

  assert_success
  assert_file_contains "${GITHUB_ENV}" 'RELEASE_ARCHIVE=eddy-tooling-1.3.0-rc.2.tar.gz'
}

@test "Compares versions by number rather than as text" {
  mock_tags 1.9.0 1.10.0
  export RELEASE_VERSION='1.11.0'

  run "${CI_DIR}/check-tooling-version.sh"

  assert_success
}

@test "Fails for a tag that exists" {
  mock_tags 1.2.0 1.3.0-rc.1
  export RELEASE_VERSION='1.3.0-rc.1'

  run "${CI_DIR}/check-tooling-version.sh"

  assert_failure
  assert_output_contains "::error::Tag '1.3.0-rc.1' already exists on drevops/eddy-tooling."
  assert_file_not_contains "${GITHUB_ENV}" 'RELEASE_ARCHIVE'
}

@test "Fails for a pre-release of a released version" {
  mock_tags 1.2.0 1.3.0
  export RELEASE_VERSION='1.3.0-rc.1'

  run "${CI_DIR}/check-tooling-version.sh"

  assert_failure
  assert_output_contains "::error::'1.3.0' is already released, so '1.3.0-rc.1' can't be a pre-release of it."
  assert_file_not_contains "${GITHUB_ENV}" 'RELEASE_ARCHIVE'
}

@test "Fails for a version lower than the highest release" {
  mock_tags 1.2.0 1.10.0
  export RELEASE_VERSION='1.9.0'

  run "${CI_DIR}/check-tooling-version.sh"

  assert_failure
  assert_output_contains "::error::'1.9.0' is not higher than the highest release '1.10.0'."
  assert_file_not_contains "${GITHUB_ENV}" 'RELEASE_ARCHIVE'
}

@test "Fails for a pre-release lower than the highest release" {
  mock_tags 1.4.0
  export RELEASE_VERSION='1.3.0-rc.1'

  run "${CI_DIR}/check-tooling-version.sh"

  assert_failure
  assert_output_contains "::error::'1.3.0-rc.1' is not higher than the highest release '1.4.0'."
}

@test "Fails when the tags of the mirror can't be listed" {
  local spec="$(mock_spec_add "${mock_git}")"
  mock_spec_arg "${spec}" 1 equals 'ls-remote'
  mock_spec_set_status "${spec}" 128
  export RELEASE_VERSION='1.3.0'

  run "${CI_DIR}/check-tooling-version.sh"

  assert_failure
  assert_output_contains '::error::Could not list the tags of drevops/eddy-tooling.'
  assert_file_not_contains "${GITHUB_ENV}" 'RELEASE_ARCHIVE'
}
