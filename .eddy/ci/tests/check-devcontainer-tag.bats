#!/usr/bin/env bats
##
# Tests for check-devcontainer-tag.sh.

load _helper.bash

# Run the script for a release version and a template image, and print 'ok'
# with the picked tag, or 'failed:' with the script's output.
pick_tag() {
  fixture_devcontainer "eddy-devcontainer-php8.3:${2}"
  : >"${GITHUB_OUTPUT}"

  if RELEASE_VERSION="${1}" "${CI_DIR}/check-devcontainer-tag.sh" >"${BATS_TEST_TMPDIR}/out" 2>&1; then
    echo "ok $(cat "${GITHUB_OUTPUT}")"
  else
    echo "failed: $(cat "${BATS_TEST_TMPDIR}/out") output=[$(cat "${GITHUB_OUTPUT}")]"
  fi
}

provide_cases() {
  local digest="@sha256:$(printf 'a1%.0s' {1..32})"
  local own='A minor or major version releases images of its own'

  dataprovider_case "minor, own images" "5.5.0" "5.5.0" "ok tag=5.5.0"
  dataprovider_case "minor, own images with a digest" "5.5.0" "5.5.0${digest}" "ok tag=5.5.0"
  dataprovider_case "minor, images of the previous minor" "5.5.0" "5.4.3" "${own}"
  dataprovider_case "major, images of the previous major" "6.0.0" "5.4.0" "${own}"
  dataprovider_case "minor pre-release, own images" "5.5.0-rc.1" "5.5.0-rc.1" "ok tag=5.5.0-rc.1"
  dataprovider_case "minor pre-release, images of the previous minor" "5.5.0-rc.1" "5.4.0" "${own}"
  dataprovider_case "patch, own images" "5.4.2" "5.4.2" "ok tag=5.4.2"
  dataprovider_case "patch, images of the minor" "5.4.2" "5.4.0" "ok tag=5.4.0"
  dataprovider_case "patch, images of an earlier patch with a digest" "5.4.2" "5.4.1${digest}" "ok tag=5.4.1"
  dataprovider_case "patch pre-release, images of the minor" "5.4.2-rc.1" "5.4.0" "ok tag=5.4.0"
  dataprovider_case "patch, images of a later patch" "5.4.2" "5.4.3" "isn't '5.4.2' or an earlier 5.4.x release"
  dataprovider_case "patch, images of the previous minor" "5.4.2" "5.3.0" "isn't '5.4.2' or an earlier 5.4.x release"
  dataprovider_case "patch, images of a later minor" "5.4.2" "5.5.0" "isn't '5.4.2' or an earlier 5.4.x release"
  dataprovider_case "patch, images of a pre-release" "5.4.2" "5.4.0-rc.1" "isn't '5.4.2' or an earlier 5.4.x release"
  dataprovider_case "patch, minor that only looks alike" "5.4.2" "514.0" "isn't '5.4.2' or an earlier 5.4.x release"
  dataprovider_case "patch, images of a patch past the integer range" "5.4.2" "5.4.9223372036854775808" "isn't '5.4.2' or an earlier 5.4.x release"
  dataprovider_case "patch, images of a patch with a leading zero" "5.4.2" "5.4.01" "isn't '5.4.2' or an earlier 5.4.x release"
  dataprovider_case "patch, canary" "5.4.2" "canary" "isn't '5.4.2' or an earlier 5.4.x release"
  dataprovider_case "not a version" "latest" "5.4.0" "'latest' is not a version."
}

@test "Picks the tag a release may name" {
  dataprovider_run_cases "pick_tag" "provide_cases"
}

@test "Writes no tag when the release can't use the images" {
  run pick_tag "5.5.0" "5.4.0"

  assert_output_contains "output=[]"
}

@test "Reports the picked tag" {
  fixture_devcontainer "eddy-devcontainer-php8.3:5.4.0"
  export RELEASE_VERSION="5.4.2"

  run "${CI_DIR}/check-devcontainer-tag.sh"

  assert_success
  assert_output_contains "5.4.2 uses the dev container images of 5.4.0."
}
