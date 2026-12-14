#!/usr/bin/env bats
##
# Tests for check-tooling-release.sh.

load _helper.bash

setup() {
  _helper_setup
  export GH_TOKEN='token'
  export TOOLING_REPO='drevops/eddy-tooling'
  export RELEASE_VERSION='5.5.0'

  # The mirror holds '.eddy/tooling/' at its root.
  export TOOLING_ORIGIN="${BATS_TEST_TMPDIR}/tooling"
  fixture_git_repo "${TOOLING_ORIGIN}" 'composer.json={}' 'assets/composer.dev.json=old' 'assets/package.json=old' 'assets/package-lock.json=old' 'assets/phpcs.xml=same' 'src/eddy-assemble=assemble' 'README.md=~1.3.0' >/dev/null
  git -C "${TOOLING_ORIGIN}" tag '1.3.2'

  mkdir -p scripts
  printf '~1.3.0\n' >scripts/.eddy-tooling-version
  GITHUB_SHA="$(fixture_git_repo "${WORK_DIR}" '.eddy/tooling/composer.json={}' '.eddy/tooling/assets/composer.dev.json=new' '.eddy/tooling/assets/package.json=new' '.eddy/tooling/assets/package-lock.json=new' '.eddy/tooling/assets/phpcs.xml=same' '.eddy/tooling/src/eddy-assemble=assemble' '.eddy/tooling/README.md=~1.3.2')"
  export GITHUB_SHA

  # The fetch of the mirror reads the local copy, and every other git call
  # runs for real.
  REAL_GIT="$(command -v git)"
  export REAL_GIT
  mock_git="$(mock_command git)"
  mock_set_forward "${mock_git}"
  mock_gh="$(mock_command gh)"
}

# Answer 'gh release list' with the releases passed, or fail the call when
# none is passed.
mock_releases() {
  local spec="$(mock_spec_add "${mock_gh}")"

  mock_spec_arg "${spec}" 1 equals 'release'
  mock_spec_arg "${spec}" 2 equals 'list'

  if [ "$#" -eq 0 ]; then
    mock_spec_set_status "${spec}" 1
  else
    mock_spec_set_output "${spec}" "$(printf '%s\n' "$@")"
  fi
}

# Answer the fetch of a mirror tag from the local mirror.
mock_fetch() {
  local spec="$(mock_spec_add "${mock_git}")"

  mock_spec_arg "${spec}" 1 equals 'fetch'
  mock_spec_arg "${spec}" 6 equals 'https://github.com/drevops/eddy-tooling.git'
  mock_spec_arg "${spec}" 7 equals "refs/tags/${1}"
  mock_spec_set_side_effect "${spec}" '"${REAL_GIT}" fetch --quiet --no-tags "${TOOLING_ORIGIN}" "${7}"'
}

# Answer 'gh release download' of a tooling release with a status.
mock_download() {
  local spec="$(mock_spec_add "${mock_gh}")"

  mock_spec_arg "${spec}" 1 equals 'release'
  mock_spec_arg "${spec}" 2 equals 'download'
  mock_spec_arg "${spec}" 3 equals "${1}"
  mock_spec_set_status "${spec}" "${2:-0}"
}

# Answer 'gh attestation verify'.
mock_attestation() {
  local spec="$(mock_spec_add "${mock_gh}")"

  mock_spec_arg "${spec}" 1 equals 'attestation'
}

@test "Fails for a constraint that is not '~X.Y.Z'" {
  printf '^1.3\n' >scripts/.eddy-tooling-version

  run "${CI_DIR}/check-tooling-release.sh"

  assert_failure
  assert_output_contains "::error::The tooling constraint '^1.3' in scripts/.eddy-tooling-version is not a '~X.Y.Z' constraint."
  mock_assert_not_called gh
}

@test "Fails for a missing constraint" {
  rm scripts/.eddy-tooling-version

  run "${CI_DIR}/check-tooling-release.sh"

  assert_failure
  assert_output_contains "::error::The tooling constraint '' in scripts/.eddy-tooling-version is not a '~X.Y.Z' constraint."
}

@test "Fails when the releases can't be listed" {
  mock_releases

  run "${CI_DIR}/check-tooling-release.sh"

  assert_failure
  assert_output_contains '::error::Could not list the releases of drevops/eddy-tooling.'
}

@test "Lists the published releases of the tooling repository" {
  mock_releases '1.2.0'

  run "${CI_DIR}/check-tooling-release.sh"

  assert_failure
  assert_equal "release list --repo drevops/eddy-tooling --exclude-drafts --exclude-pre-releases --limit 1000 --json tagName --jq .[].tagName" "$(mock_get_call_args "${mock_gh}" 1)"
}

@test "Fails when the floor of the constraint is not published" {
  mock_releases '1.2.0' '1.3.1' '1.3.0-rc.1'

  run "${CI_DIR}/check-tooling-release.sh"

  assert_failure
  assert_output_contains "::error::Tooling 1.3.0, which the constraint '~1.3.0' starts from, is not a published release of drevops/eddy-tooling. Release the tooling first."
}

@test "Passes a patch release once the floor is published" {
  export RELEASE_VERSION='5.4.2'
  mock_releases '1.3.0'

  run "${CI_DIR}/check-tooling-release.sh"

  assert_success
  assert_output_contains 'Tooling 1.3.0 is published. 5.4.2 is a patch release, so unreleased tooling changes are allowed.'
  assert_equal 1 "$(mock_get_call_num "${mock_gh}")"
  mock_assert_not_called git
}

@test "Passes a patch pre-release once the floor is published" {
  export RELEASE_VERSION='5.4.2-rc.1'
  mock_releases '1.3.0'

  run "${CI_DIR}/check-tooling-release.sh"

  assert_success
  assert_output_contains '5.4.2-rc.1 is a patch release'
}

@test "Passes when the newest release of the minor holds the tooling of the release" {
  mock_releases '1.4.0' '1.3.10' '1.3.0' '1.3.2' '1.2.9'
  mock_fetch '1.3.10'
  git -C "${TOOLING_ORIGIN}" tag '1.3.10'
  mock_download '1.3.10'
  mock_attestation

  run "${CI_DIR}/check-tooling-release.sh"

  assert_success
  assert_output_contains "Tooling 1.3.10 holds '.eddy/tooling/' of 5.5.0 and passes its provenance check."
  assert_equal "release download 1.3.10 --repo drevops/eddy-tooling --dir ${RUNNER_TEMP}/tooling --pattern eddy-tooling-1.3.10.tar.gz --pattern eddy-tooling-1.3.10.intoto.jsonl" "$(mock_get_call_args "${mock_gh}" 2)"
  assert_equal "attestation verify ${RUNNER_TEMP}/tooling/eddy-tooling-1.3.10.tar.gz --bundle ${RUNNER_TEMP}/tooling/eddy-tooling-1.3.10.intoto.jsonl --repo drevops/eddy --signer-workflow drevops/eddy/.github/workflows/eddy-mirror-tooling.yml --source-ref refs/heads/main" "$(mock_get_call_args "${mock_gh}" 3)"
  assert_dir_exists "${RUNNER_TEMP}/tooling"
}

@test "Checks a minor pre-release" {
  export RELEASE_VERSION='5.5.0-rc.1'
  mock_releases '1.3.0' '1.3.2'
  mock_fetch '1.3.2'
  mock_download '1.3.2'
  mock_attestation

  run "${CI_DIR}/check-tooling-release.sh"

  assert_success
  assert_output_contains "Tooling 1.3.2 holds '.eddy/tooling/' of 5.5.0-rc.1 and passes its provenance check."
}

@test "Fails when the newest release does not hold the tooling of the release" {
  fixture_git_commit "${WORK_DIR}" '.eddy/tooling/src/eddy-assemble=changed' >/dev/null
  export GITHUB_SHA="$(git rev-parse HEAD)"
  mock_releases '1.3.0' '1.3.2'
  mock_fetch '1.3.2'

  run "${CI_DIR}/check-tooling-release.sh"

  assert_failure
  assert_output_contains "::error::Tooling 1.3.2, the newest release that '~1.3.0' allows, does not hold '.eddy/tooling/' of 5.5.0, apart from 'README.md' and the dependency manifests in 'assets/'. Release the tooling and raise the constraint first."
}

@test "Fails when the release changes an asset other than the dependency manifests" {
  fixture_git_commit "${WORK_DIR}" '.eddy/tooling/assets/phpcs.xml=changed' >/dev/null
  export GITHUB_SHA="$(git rev-parse HEAD)"
  mock_releases '1.3.0' '1.3.2'
  mock_fetch '1.3.2'

  run "${CI_DIR}/check-tooling-release.sh"

  assert_failure
  assert_output_contains "::error::Tooling 1.3.2, the newest release that '~1.3.0' allows, does not hold '.eddy/tooling/' of 5.5.0"
}

@test "Fails when the release changes a file whose name matches an excluded one apart from its dots" {
  fixture_git_commit "${TOOLING_ORIGIN}" 'READMEXmd=old' 'assets/packageXjson=old' >/dev/null
  git -C "${TOOLING_ORIGIN}" tag --force '1.3.2' >/dev/null
  export GITHUB_SHA="$(fixture_git_commit "${WORK_DIR}" '.eddy/tooling/READMEXmd=new' '.eddy/tooling/assets/packageXjson=new')"
  mock_releases '1.3.0' '1.3.2'
  mock_fetch '1.3.2'

  run "${CI_DIR}/check-tooling-release.sh"

  assert_failure
  assert_output_contains "::error::Tooling 1.3.2, the newest release that '~1.3.0' allows, does not hold '.eddy/tooling/' of 5.5.0"
}

@test "Fails when the release adds a file to the tooling" {
  fixture_git_commit "${WORK_DIR}" '.eddy/tooling/src/eddy-new=new' >/dev/null
  export GITHUB_SHA="$(git rev-parse HEAD)"
  mock_releases '1.3.0' '1.3.2'
  mock_fetch '1.3.2'

  run "${CI_DIR}/check-tooling-release.sh"

  assert_failure
  assert_output_contains "::error::Tooling 1.3.2, the newest release that '~1.3.0' allows, does not hold '.eddy/tooling/' of 5.5.0"
}

@test "Fails when the release commit has no tooling" {
  git rm --quiet -r .eddy/tooling
  git commit --quiet --message 'Remove'
  export GITHUB_SHA="$(git rev-parse HEAD)"
  mock_releases '1.3.0' '1.3.2'
  mock_fetch '1.3.2'

  run "${CI_DIR}/check-tooling-release.sh"

  assert_failure
  assert_output_contains "::error::Tooling 1.3.2, the newest release that '~1.3.0' allows, does not hold '.eddy/tooling/' of"
  assert_equal 1 "$(mock_get_call_num "${mock_gh}")"
}

@test "Fails when the newest release has no attested archive" {
  mock_releases '1.3.0' '1.3.2'
  mock_fetch '1.3.2'
  mock_download '1.3.2' 1

  run "${CI_DIR}/check-tooling-release.sh"

  assert_failure
  assert_output_contains "::error::Tooling 1.3.2 has no attested archive. Release the tooling with the 'Eddy - Mirror tooling' workflow and raise the constraint first."
}

@test "Fails when the attestation does not verify" {
  mock_releases '1.3.0' '1.3.2'
  mock_fetch '1.3.2'
  mock_download '1.3.2'
  local spec="$(mock_spec_add "${mock_gh}")"
  mock_spec_arg "${spec}" 1 equals 'attestation'
  mock_spec_set_status "${spec}" 1

  run "${CI_DIR}/check-tooling-release.sh"

  assert_failure
  assert_output_not_contains 'passes its provenance check'
}
