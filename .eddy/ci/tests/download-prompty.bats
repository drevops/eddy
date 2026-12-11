#!/usr/bin/env bats
##
# Tests for download-prompty.sh.

load _helper.bash

setup() {
  _helper_setup
  mock_gh="$(mock_command gh)"
}

# Write an 'install.php' whose marker line is the argument, between code.
fixture_installer() {
  printf '<?php\n\n%s\nfinal class Prompty {}\n// @embed-end\n' "${1}" >install.php
}

@test "Downloads the release that the marker names" {
  fixture_installer '// @embed-start class=Prompty version=1.4.0 mode=compact sha256=5538 embedder=a9c7'

  run "${CI_DIR}/download-prompty.sh"

  assert_success
  mock_assert_calls "gh 'release' 'download' '1.4.0' '--repo' 'AlexSkrypnyk/prompty' '--dir' '.prompty' '--pattern' 'embed.php' '--pattern' 'SHA256SUMS' '--pattern' 'SHA256SUMS.asc'"
  run cat "${GITHUB_ENV}"
  assert_output 'PROMPTY_VERSION=1.4.0'
}

@test "Takes a pre-release version from the end of the marker" {
  fixture_installer '// @embed-start class=Prompty version=1.5.0-rc.1+build.2'

  run "${CI_DIR}/download-prompty.sh"

  assert_success
  assert_file_contains "${GITHUB_ENV}" 'PROMPTY_VERSION=1.5.0-rc.1+build.2'
  assert_equal 'release download 1.5.0-rc.1+build.2 --repo AlexSkrypnyk/prompty --dir .prompty --pattern embed.php --pattern SHA256SUMS --pattern SHA256SUMS.asc' "$(mock_get_call_args "${mock_gh}" 1)"
}

@test "Fails when install.php has no marker" {
  printf '<?php\n\nfinal class Prompty {}\n' >install.php

  run "${CI_DIR}/download-prompty.sh"

  assert_failure
  assert_output_contains '::error::The @embed-start marker of install.php names no Prompty version.'
  assert_equal '' "$(cat "${GITHUB_ENV}")"
  mock_assert_not_called gh
}

@test "Fails when the marker names no version" {
  fixture_installer '// @embed-start class=Prompty mode=compact'

  run "${CI_DIR}/download-prompty.sh"

  assert_failure
  assert_output_contains '::error::The @embed-start marker of install.php names no Prompty version.'
  mock_assert_not_called gh
}

@test "Fails when the marker names a malformed version" {
  fixture_installer '// @embed-start class=Prompty version=1.4.0;rm mode=compact'

  run "${CI_DIR}/download-prompty.sh"

  assert_failure
  assert_output_contains '::error::The @embed-start marker of install.php names no Prompty version.'
  assert_equal '' "$(cat "${GITHUB_ENV}")"
  mock_assert_not_called gh
}

@test "Fails when install.php has 2 markers" {
  printf '<?php\n// @embed-start version=1.4.0\n// @embed-start version=1.5.0\n' >install.php

  run "${CI_DIR}/download-prompty.sh"

  assert_failure
  assert_output_contains '::error::The @embed-start marker of install.php names no Prompty version.'
  mock_assert_not_called gh
}

@test "Fails without install.php" {
  run "${CI_DIR}/download-prompty.sh"

  assert_failure
  mock_assert_not_called gh
}

@test "Fails when the download fails" {
  fixture_installer '// @embed-start class=Prompty version=1.4.0 mode=compact'
  mock_set_status "${mock_gh}" 1 1

  run "${CI_DIR}/download-prompty.sh"

  assert_failure
}
