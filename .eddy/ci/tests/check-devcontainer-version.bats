#!/usr/bin/env bats
##
# Tests for check-devcontainer-version.sh.

load _helper.bash

setup() {
  _helper_setup
  export DEFAULT_BRANCH='main'
  export GITHUB_REF='refs/heads/main'
  export RELEASE_VERSION='5.5.0'

  export GITHUB_SHA="$(fixture_git_repo "${WORK_DIR}" 'README.md=First')"
  git -C "${WORK_DIR}" tag '5.3.0'
  git -C "${WORK_DIR}" tag '5.4.0'
  git -C "${WORK_DIR}" tag '5.9.0-rc.1'
  git -C "${WORK_DIR}" tag 'v9.0.0'

  # A tag on another branch is not part of the history of the release.
  git -C "${WORK_DIR}" switch --quiet --create side
  fixture_git_commit "${WORK_DIR}" 'side.md=Side' >/dev/null
  git -C "${WORK_DIR}" tag '6.0.0'
  git -C "${WORK_DIR}" switch --quiet main

  mock_gh="$(mock_command gh)"
}

# Answer 'gh release list' with the published releases passed, 1 per line.
mock_published() {
  local spec="$(mock_spec_add "${mock_gh}")"

  mock_spec_arg "${spec}" 1 equals 'release'
  mock_spec_arg "${spec}" 2 equals 'list'
  mock_spec_set_output "${spec}" "$(printf '%s\n' "$@")"
}

# Print the step summary that the script writes for a version and its tags.
expected_summary() {
  printf '%s\n' \
    "## Dev container images ${1}" \
    '' \
    '| | |' \
    '|---|---|' \
    "| Source commit | [\`${GITHUB_SHA}\`](https://github.com/drevops/eddy/commit/${GITHUB_SHA}) |" \
    "| Tags | ${2} |"
}

# Run the script for a release version and print its output.
check_version() {
  RELEASE_VERSION="${1}" "${CI_DIR}/check-devcontainer-version.sh" 2>&1
}

provide_invalid_versions() {
  dataprovider_case "prefixed" "v5.4.0" "::error::'v5.4.0' is not a version such as 5.4.0 or 5.4.0-rc.1."
  dataprovider_case "no patch" "5.4" "::error::'5.4' is not a version such as 5.4.0 or 5.4.0-rc.1."
  dataprovider_case "empty suffix" "5.4.0-" "::error::'5.4.0-' is not a version such as 5.4.0 or 5.4.0-rc.1."
  dataprovider_case "build metadata" "5.4.0+1" "::error::'5.4.0+1' is not a version such as 5.4.0 or 5.4.0-rc.1."
  dataprovider_case "underscore in the suffix" "5.4.0-rc_1" "::error::'5.4.0-rc_1' is not a version such as 5.4.0 or 5.4.0-rc.1."
  dataprovider_case "empty" "" "::error::'' is not a version such as 5.4.0 or 5.4.0-rc.1."
}

@test "Takes 'latest' for the highest version" {
  mock_published 5.3.0 5.4.0

  run "${CI_DIR}/check-devcontainer-version.sh"

  assert_success
  assert_equal 'latest=true' "$(cat "${GITHUB_OUTPUT}")"
  assert_equal "$(expected_summary 5.5.0 "\`5.5.0\`, \`latest\`")" "$(cat "${GITHUB_STEP_SUMMARY}")"
  mock_assert_calls "gh 'release' 'list' '--repo' 'drevops/eddy' '--exclude-drafts' '--limit' '1000' '--json' 'tagName' '--jq' '.[].tagName'"
}

@test "Takes 'latest' for the pushed tag of an unpublished release" {
  export RELEASE_VERSION='5.4.0'
  mock_published 5.3.0

  run "${CI_DIR}/check-devcontainer-version.sh"

  assert_success
  assert_equal 'latest=true' "$(cat "${GITHUB_OUTPUT}")"
}

@test "Takes 'latest' when only a pre-release of the version is published" {
  mock_published 5.4.0 5.5.0-rc.1

  run "${CI_DIR}/check-devcontainer-version.sh"

  assert_success
  assert_equal 'latest=true' "$(cat "${GITHUB_OUTPUT}")"
}

@test "Leaves 'latest' on a newer release" {
  export RELEASE_VERSION='5.3.1'
  mock_published 5.3.0 5.4.0

  run "${CI_DIR}/check-devcontainer-version.sh"

  assert_success
  assert_equal 'latest=false' "$(cat "${GITHUB_OUTPUT}")"
  assert_equal "$(expected_summary 5.3.1 "\`5.3.1\`")" "$(cat "${GITHUB_STEP_SUMMARY}")"
}

@test "Never gives 'latest' to a pre-release" {
  export RELEASE_VERSION='5.5.0-rc.1'
  mock_published 5.4.0

  run "${CI_DIR}/check-devcontainer-version.sh"

  assert_success
  assert_equal 'latest=false' "$(cat "${GITHUB_OUTPUT}")"
  assert_equal "$(expected_summary 5.5.0-rc.1 "\`5.5.0-rc.1\`")" "$(cat "${GITHUB_STEP_SUMMARY}")"
}

@test "Fails outside the default branch" {
  export GITHUB_REF='refs/heads/feature/images'

  run "${CI_DIR}/check-devcontainer-version.sh"

  assert_failure
  assert_output_contains "::error::Release the images from 'main', not from 'refs/heads/feature/images'."
  mock_assert_not_called gh
  assert_equal '' "$(cat "${GITHUB_OUTPUT}")"
}

@test "Fails for a version that is not one" {
  dataprovider_run_cases "check_version" "provide_invalid_versions"

  mock_assert_not_called gh
  assert_equal '' "$(cat "${GITHUB_OUTPUT}")"
}

@test "Fails when the releases can't be listed" {
  local spec="$(mock_spec_add "${mock_gh}")"
  mock_spec_arg "${spec}" 1 equals 'release'
  mock_spec_set_status "${spec}" 1

  run "${CI_DIR}/check-devcontainer-version.sh"

  assert_failure
  assert_output_contains '::error::Could not list the releases of drevops/eddy.'
  assert_equal '' "$(cat "${GITHUB_OUTPUT}")"
}

@test "Fails for a published version" {
  export RELEASE_VERSION='5.4.0'
  mock_published 5.3.0 5.4.0

  run "${CI_DIR}/check-devcontainer-version.sh"

  assert_failure
  assert_output_contains "::error::Eddy 5.4.0 is published, so its images can't change. Release a new version."
  assert_equal '' "$(cat "${GITHUB_OUTPUT}")"
}

@test "Fails for a pre-release of a published version" {
  export RELEASE_VERSION='5.4.0-rc.2'
  mock_published 5.3.0 5.4.0

  run "${CI_DIR}/check-devcontainer-version.sh"

  assert_failure
  assert_output_contains "::error::Eddy 5.4.0 is published, so '5.4.0-rc.2' can't be a pre-release of it."
}

@test "Fails when the tags of the source commit can't be listed" {
  export GITHUB_SHA='0000000000000000000000000000000000000000'
  mock_published 5.3.0

  run "${CI_DIR}/check-devcontainer-version.sh"

  assert_failure
  assert_equal '' "$(cat "${GITHUB_OUTPUT}")"
  assert_equal '' "$(cat "${GITHUB_STEP_SUMMARY}")"
}
