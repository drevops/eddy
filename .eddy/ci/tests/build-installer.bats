#!/usr/bin/env bats
##
# Tests for build-installer.sh.

load _helper.bash

setup() {
  _helper_setup
  export RELEASE_VERSION='5.4.0'
  export RELEASE_ARCHIVE='eddy-5.4.0.tar.gz'
  export RELEASE_ARCHIVE_SHA256='a1b2c3'
  mkdir -p .release

  ARCHIVE_URL='https://github.com/drevops/eddy/releases/download/5.4.0/eddy-5.4.0.tar.gz'

  mock_node="$(mock_command node)"
  mock_php="$(mock_command php)"
}

# Make the stamp script write an installer with the URL and the checksum it
# takes, or with the values passed.
mock_stamp() {
  export STAMP_URL="${1:-}"
  export STAMP_SHA256="${2:-}"

  mock_set_side_effect "${mock_node}" - <<'EOF'
printf "const TEMPLATE_ARCHIVE_URL = '%s';\nconst TEMPLATE_ARCHIVE_SHA256 = '%s';\n" "${STAMP_URL:-${6}}" "${STAMP_SHA256:-${7}}" >"${4}"
EOF
}

@test "Stamps the installer and checks what it holds" {
  mock_stamp
  mock_set_output "${mock_php}" '5.4.0'

  run "${CI_DIR}/build-installer.sh"

  assert_success
  assert_file_contains .release/install.php "const TEMPLATE_ARCHIVE_URL = '${ARCHIVE_URL}';"
  mock_assert_calls \
    "node '--disable-warning=MODULE_TYPELESS_PACKAGE_JSON' '.eddy/docs/scripts/stamp-installer.mjs' 'install.php' '.release/install.php' '5.4.0' '${ARCHIVE_URL}' 'a1b2c3'" \
    "php '.release/install.php' '--version'"
}

@test "Fails when the installer reports another version" {
  mock_stamp
  mock_set_output "${mock_php}" '5.3.0'

  run "${CI_DIR}/build-installer.sh"

  assert_failure
  assert_output_contains "::error::The installer reports version '5.3.0', not '5.4.0'."
}

@test "Fails when the installer does not run" {
  mock_stamp
  mock_set_status "${mock_php}" 255

  run "${CI_DIR}/build-installer.sh"

  assert_failure
  assert_output_not_contains '::error::'
}

@test "Fails when the installer does not hold the archive URL" {
  mock_stamp 'https://github.com/drevops/eddy/archive/5.4.0.tar.gz'
  mock_set_output "${mock_php}" '5.4.0'

  run "${CI_DIR}/build-installer.sh"

  assert_failure
  assert_output_contains "::error::The installer does not hold the archive URL ${ARCHIVE_URL}."
}

@test "Fails when the installer does not hold the archive checksum" {
  mock_stamp "${ARCHIVE_URL}" 'ffffff'
  mock_set_output "${mock_php}" '5.4.0'

  run "${CI_DIR}/build-installer.sh"

  assert_failure
  assert_output_contains '::error::The installer does not hold the archive checksum a1b2c3.'
}

@test "Fails when the stamp script fails" {
  mock_set_status "${mock_node}" 1

  run "${CI_DIR}/build-installer.sh"

  assert_failure
  mock_assert_not_called php
}
