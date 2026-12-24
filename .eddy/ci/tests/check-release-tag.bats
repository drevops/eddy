#!/usr/bin/env bats
##
# Tests for check-release-tag.sh.

load _helper.bash

setup() {
  _helper_setup
  export DEFAULT_BRANCH='main'

  # The remote holds 'main' and a side branch; the clone sees them as
  # 'origin/*', as the workflow's checkout does.
  local origin="${BATS_TEST_TMPDIR}/origin"
  fixture_git_repo "${origin}" 'README.md=First' >/dev/null
  git -C "${origin}" tag '5.4.0'
  git -C "${origin}" tag '5.5.0-rc.1'
  git -C "${origin}" tag 'v5.4.0'
  git -C "${origin}" tag --annotate '5.4.1' --message 'Annotated'
  git -C "${origin}" switch --quiet --create side
  fixture_git_commit "${origin}" 'side.md=Side' >/dev/null
  git -C "${origin}" tag '5.6.0'
  git -C "${origin}" tag --annotate '5.6.1' --message 'Annotated'
  git -C "${origin}" switch --quiet main

  cd "${BATS_TEST_TMPDIR}" || exit 1
  rm -rf "${WORK_DIR}"
  git clone --quiet "${origin}" "${WORK_DIR}"
  cd "${WORK_DIR}" || exit 1
}

@test "Passes for a pushed tag on the default branch" {
  export GITHUB_REF_NAME='5.4.0'

  run "${CI_DIR}/check-release-tag.sh"

  assert_success
  assert_output_contains 'Version: 5.4.0'
  assert_file_contains "${GITHUB_ENV}" 'RELEASE_VERSION=5.4.0'
}

@test "Passes for an annotated tag on the default branch" {
  export GITHUB_REF_NAME='5.4.1'

  run "${CI_DIR}/check-release-tag.sh"

  assert_success
  assert_file_contains "${GITHUB_ENV}" 'RELEASE_VERSION=5.4.1'
}

@test "Fails for an annotated tag that is not on the default branch" {
  export GITHUB_REF_NAME='5.6.1'

  run "${CI_DIR}/check-release-tag.sh"

  assert_failure
  assert_output_contains "::error::Tag '5.6.1' is not on 'main'."
}

@test "Passes for a pre-release tag" {
  export GITHUB_REF_NAME='5.5.0-rc.1'

  run "${CI_DIR}/check-release-tag.sh"

  assert_success
  assert_file_contains "${GITHUB_ENV}" 'RELEASE_VERSION=5.5.0-rc.1'
}

@test "Takes the version input over the pushed ref" {
  export GITHUB_REF_NAME='main'
  export INPUT_VERSION='5.4.0'

  run "${CI_DIR}/check-release-tag.sh"

  assert_success
  assert_file_contains "${GITHUB_ENV}" 'RELEASE_VERSION=5.4.0'
}

@test "Fails for a tag that is not a version" {
  export GITHUB_REF_NAME='v5.4.0'

  run "${CI_DIR}/check-release-tag.sh"

  assert_failure
  assert_output_contains "::error::'v5.4.0' is not a version."
  assert_file_not_contains "${GITHUB_ENV}" 'RELEASE_VERSION'
}

@test "Fails for a version that is not a tag" {
  export GITHUB_REF_NAME='main'
  export INPUT_VERSION='5.9.0'

  run "${CI_DIR}/check-release-tag.sh"

  assert_failure
  assert_output_contains '::error::Version 5.9.0 is not a tag of this repository.'
}

@test "Fails for a tag that is not on the default branch" {
  export GITHUB_REF_NAME='5.6.0'

  run "${CI_DIR}/check-release-tag.sh"

  assert_failure
  assert_output_contains "::error::Tag '5.6.0' is not on 'main'."
}

@test "Fails when the checked-out commit is not on the default branch" {
  git switch --quiet side
  export GITHUB_REF_NAME='side'
  export INPUT_VERSION='5.4.0'

  run "${CI_DIR}/check-release-tag.sh"

  assert_failure
  assert_output_contains "::error::The checked-out commit is not on 'main'."
  assert_file_not_contains "${GITHUB_ENV}" 'RELEASE_VERSION'
}
