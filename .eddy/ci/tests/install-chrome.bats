#!/usr/bin/env bats
##
# Tests for install-chrome.sh.

load _helper.bash

setup() {
  _helper_setup
  export CHROME_APP="${BATS_TEST_TMPDIR}/Applications/Google Chrome.app"
  mock_brew="$(mock_command brew)"
}

@test "Installs Google Chrome when the app is missing" {
  run "${CI_DIR}/install-chrome.sh"

  assert_success
  mock_assert_calls "brew 'install' '--cask' 'google-chrome'"
}

@test "Skips the install when the app is there" {
  mkdir -p "${CHROME_APP}"

  run "${CI_DIR}/install-chrome.sh"

  assert_success
  mock_assert_not_called brew
}

@test "Fails when the install fails" {
  mock_set_status "${mock_brew}" 1 1

  run "${CI_DIR}/install-chrome.sh"

  assert_failure
}
