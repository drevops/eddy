#!/usr/bin/env bats
##
# Tests for start-chromedriver.sh.

load _helper.bash

setup() {
  _helper_setup
  export CALLS="${BATS_TEST_TMPDIR}/calls"
  fixture_command scripts/eddy-tooling 0
  fixture_command vendor/bin/eddy-browser-start 0
}

# Write an executable in the work directory that appends its path to
# CALLS and exits with a status.
fixture_command() {
  mkdir -p "$(dirname "${1}")"
  printf '#!/usr/bin/env bash\necho "%s" >>"${CALLS}"\nexit %s\n' "${1}" "${2}" >"${1}"
  chmod +x "${1}"
}

@test "Installs the tooling, then starts the browser" {
  run "${CI_DIR}/start-chromedriver.sh"

  assert_success
  run cat "${CALLS}"
  assert_output 'scripts/eddy-tooling
vendor/bin/eddy-browser-start'
}

@test "Fails without starting the browser when the tooling does not install" {
  fixture_command scripts/eddy-tooling 1

  run "${CI_DIR}/start-chromedriver.sh"

  assert_failure
  run cat "${CALLS}"
  assert_output 'scripts/eddy-tooling'
}

@test "Fails when the browser does not start" {
  fixture_command vendor/bin/eddy-browser-start 1

  run "${CI_DIR}/start-chromedriver.sh"

  assert_failure
  assert_file_contains "${CALLS}" 'vendor/bin/eddy-browser-start'
}
