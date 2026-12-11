#!/usr/bin/env bats
##
# Tests for check-installer.sh.

load _helper.bash

setup() {
  _helper_setup
  mkdir -p .release
  printf '<?php // installer\n' >.release/install.php
  printf 'archive\n' >.release/eddy-5.4.0.tar.gz

  mock_php="$(mock_command php)"
}

# Make the installer print a line and, unless told otherwise, write the info
# file of the extension.
mock_install() {
  mock_set_output "${mock_php}" "${1:-Installed the extension.}"

  if [ "${2:-install}" = install ]; then
    mock_set_side_effect "${mock_php}" 'touch installer_check.info.yml'
  fi
}

@test "Installs with the local archive and its checksum" {
  mock_install

  run "${CI_DIR}/check-installer.sh" .release/install.php "${WORK_DIR}/.release/eddy-5.4.0.tar.gz" 'a1b2c3'

  assert_success
  assert_output_contains 'Installed the extension.'
  mock_assert_calls "php 'install.php'"
  assert_equal "${WORK_DIR}/.release/eddy-5.4.0.tar.gz" "$(mock_get_call_env "${mock_php}" INSTALL_TEMPLATE_ARCHIVE)"
  assert_equal 'a1b2c3' "$(mock_get_call_env "${mock_php}" INSTALL_TEMPLATE_ARCHIVE_SHA256)"
  assert_files_equal .release/install.php installer-check/install.php
  assert_file_exists installer-check/installer_check.info.yml
  assert_file_contains installer-check.log 'Installed the extension.'
}

@test "Installs a published installer without a local archive" {
  mkdir -p .published
  printf '<?php // published\n' >.published/install.php
  mock_install

  run "${CI_DIR}/check-installer.sh" .published/install.php

  assert_success
  assert_equal '' "$(mock_get_call_env "${mock_php}" INSTALL_TEMPLATE_ARCHIVE)"
  assert_equal '' "$(mock_get_call_env "${mock_php}" INSTALL_TEMPLATE_ARCHIVE_SHA256)"
  assert_files_equal .published/install.php installer-check/install.php
}

@test "Fails when the installer fails" {
  mock_install 'Could not download the template.'
  mock_set_status "${mock_php}" 2

  run "${CI_DIR}/check-installer.sh" .release/install.php "${WORK_DIR}/.release/eddy-5.4.0.tar.gz" 'a1b2c3'

  assert_failure
  assert_equal 1 "${status}"
  assert_output_not_contains '::error::'
  assert_file_contains installer-check.log 'Could not download the template.'
}

@test "Fails when the installer installs no extension" {
  mock_install 'Done.' none

  run "${CI_DIR}/check-installer.sh" .release/install.php "${WORK_DIR}/.release/eddy-5.4.0.tar.gz" 'a1b2c3'

  assert_failure
  assert_output_contains '::error::The installer did not install the extension.'
}

@test "Fails when the published installer installs no extension" {
  mock_install 'Done.' none

  run "${CI_DIR}/check-installer.sh" .release/install.php

  assert_failure
  assert_output_contains '::error::The published installer did not install the extension.'
}

@test "Fails when the installer does not verify the archive" {
  mock_install 'No checksum was given, so the template is not verified.'

  run "${CI_DIR}/check-installer.sh" .release/install.php "${WORK_DIR}/.release/eddy-5.4.0.tar.gz" ''

  assert_failure
  assert_output_contains '::error::The installer did not verify the template archive.'
}

@test "Fails when the published installer does not verify the archive" {
  mock_install 'The release has no checksum, so the template is not verified.'

  run "${CI_DIR}/check-installer.sh" .release/install.php

  assert_failure
  assert_output_contains '::error::The published installer did not verify the template archive.'
}
