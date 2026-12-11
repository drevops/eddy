#!/usr/bin/env bats
##
# Tests for verify-latest-installer.sh.

load _helper.bash

setup() {
  _helper_setup
  export GH_TOKEN='token'
  export RELEASE_VERSION='5.4.0'
  mkdir -p .published
  printf '<?php // installer\n' >.published/install.php

  GITHUB_URL='https://github.com/drevops/eddy/releases/latest/download/install.php'
  SITE_URL='https://eddy.drevops.com/install'

  mock_gh="$(mock_command gh)"
  mock_curl="$(mock_command curl)"
}

# Answer the download of a URL with the content passed, or fail it when no
# content is passed.
mock_download() {
  local spec="$(mock_spec_add "${mock_curl}")"

  mock_spec_arg "${spec}" 4 equals "${1}"

  if [ "$#" -lt 2 ]; then
    mock_spec_set_status "${spec}" 22
  else
    mock_spec_set_side_effect "${spec}" "printf '%s\\n' '${2}' >\"\${6}\""
  fi
}

@test "Passes when both URLs serve the published installer" {
  mock_set_output "${mock_gh}" '5.4.0'
  mock_download "${GITHUB_URL}" '<?php // installer'
  mock_download "${SITE_URL}" '<?php // installer'

  run "${CI_DIR}/verify-latest-installer.sh"

  assert_success
  assert_output_contains "${GITHUB_URL} serves the published installer."
  assert_output_contains "${SITE_URL} serves the published installer."
  mock_assert_calls \
    "gh 'release' 'view' '--json' 'tagName' '--jq' '.tagName'" \
    "curl '-fsSL' '--retry' '3' '${GITHUB_URL}' '-o' 'latest-install.php'" \
    "curl '-fsSL' '--retry' '3' '${SITE_URL}' '-o' 'latest-install.php'"
}

@test "Skips the check for a release that is not the latest" {
  mock_set_output "${mock_gh}" '5.5.0'

  run "${CI_DIR}/verify-latest-installer.sh"

  assert_success
  assert_output_contains 'Release 5.4.0 is not the latest release (5.5.0), so the latest download is not checked.'
  mock_assert_not_called curl
}

@test "Fails when the GitHub URL serves another installer" {
  mock_set_output "${mock_gh}" '5.4.0'
  mock_download "${GITHUB_URL}" '<?php // other'

  run "${CI_DIR}/verify-latest-installer.sh"

  assert_failure
  assert_output_contains "::error::${GITHUB_URL} does not serve the published installer."
}

@test "Fails when the site serves another installer" {
  mock_set_output "${mock_gh}" '5.4.0'
  mock_download "${GITHUB_URL}" '<?php // installer'
  mock_download "${SITE_URL}" '<?php // other'

  run "${CI_DIR}/verify-latest-installer.sh"

  assert_failure
  assert_output_contains "${GITHUB_URL} serves the published installer."
  assert_output_contains "::error::${SITE_URL} does not serve the published installer."
}

@test "Fails when a download fails" {
  mock_set_output "${mock_gh}" '5.4.0'
  mock_download "${GITHUB_URL}"

  run "${CI_DIR}/verify-latest-installer.sh"

  assert_failure
  assert_output_not_contains 'serves the published installer'
}

@test "Fails when the latest release can't be read" {
  mock_set_status "${mock_gh}" 1

  run "${CI_DIR}/verify-latest-installer.sh"

  assert_failure
  mock_assert_not_called curl
}
