#!/usr/bin/env bats
##
# Tests for install-goss.sh.

load _helper.bash

setup() {
  _helper_setup
  export GOSS_VERSION='v0.4.10'
  export ARCH='amd64'

  # The assets of the release, which the curl mock copies into the current
  # directory as 'curl -O' downloads them.
  RELEASE_DIR="${BATS_TEST_TMPDIR}/release"
  mkdir -p "${RELEASE_DIR}/amd64" "${RELEASE_DIR}/arm64"
  printf 'goss amd64\n' >"${RELEASE_DIR}/amd64/goss"
  printf 'goss arm64\n' >"${RELEASE_DIR}/arm64/goss"
  tar -czf "${RELEASE_DIR}/goss_0.4.10_linux_x86_64.tar.gz" -C "${RELEASE_DIR}/amd64" goss
  tar -czf "${RELEASE_DIR}/goss_0.4.10_linux_arm64.tar.gz" -C "${RELEASE_DIR}/arm64" goss
  printf 'dgoss\n' >"${RELEASE_DIR}/dgoss"
  (
    cd "${RELEASE_DIR}" || exit 1
    sha256sum goss_0.4.10_linux_x86_64.tar.gz goss_0.4.10_linux_arm64.tar.gz >goss_0.4.10_SHA256SUMS
    sha256sum dgoss >dgoss.sha256
  )

  local release_dir_quoted
  printf -v release_dir_quoted '%q' "${RELEASE_DIR}"
  mock_curl="$(mock_command curl)"
  mock_set_side_effect "${mock_curl}" "url=\"\${*: -1}\"; cp ${release_dir_quoted}/\"\${url##*/}\" ."
}

# Print the call log line of a download of a release asset.
download_call() {
  echo "curl '-fsSLO' '--retry' '5' '--retry-all-errors' '--retry-delay' '5' 'https://github.com/goss-org/goss/releases/download/v0.4.10/${1}'"
}

@test "Installs the x86_64 build on amd64" {
  run "${CI_DIR}/install-goss.sh"

  assert_success
  assert_output_contains 'goss_0.4.10_linux_x86_64.tar.gz: OK'
  assert_output_contains 'dgoss: OK'
  assert_equal 'goss amd64' "$(cat "${RUNNER_TEMP}/goss/goss")"
  [ -x "${RUNNER_TEMP}/goss/goss" ]
  [ -x "${RUNNER_TEMP}/goss/dgoss" ]
  assert_equal "${RUNNER_TEMP}/goss" "$(cat "${GITHUB_PATH}")"
  assert_equal "GOSS_PATH=${RUNNER_TEMP}/goss/goss" "$(cat "${GITHUB_ENV}")"
  mock_assert_calls \
    "$(download_call goss_0.4.10_linux_x86_64.tar.gz)" \
    "$(download_call goss_0.4.10_SHA256SUMS)" \
    "$(download_call dgoss)" \
    "$(download_call dgoss.sha256)"
}

@test "Installs the arm64 build on arm64" {
  export ARCH='arm64'

  run "${CI_DIR}/install-goss.sh"

  assert_success
  assert_output_contains 'goss_0.4.10_linux_arm64.tar.gz: OK'
  assert_equal 'goss arm64' "$(cat "${RUNNER_TEMP}/goss/goss")"
  assert_equal "GOSS_PATH=${RUNNER_TEMP}/goss/goss" "$(cat "${GITHUB_ENV}")"
  mock_assert_calls \
    "$(download_call goss_0.4.10_linux_arm64.tar.gz)" \
    "$(download_call goss_0.4.10_SHA256SUMS)" \
    "$(download_call dgoss)" \
    "$(download_call dgoss.sha256)"
}

@test "Fails when the archive doesn't match its checksum" {
  printf 'tampered\n' >"${RELEASE_DIR}/goss_0.4.10_linux_x86_64.tar.gz"

  run "${CI_DIR}/install-goss.sh"

  assert_failure
  assert_output_contains 'goss_0.4.10_linux_x86_64.tar.gz: FAILED'
  assert_file_not_exists "${RUNNER_TEMP}/goss/goss"
  assert_equal '' "$(cat "${GITHUB_PATH}")"
  assert_equal '' "$(cat "${GITHUB_ENV}")"
  mock_assert_calls \
    "$(download_call goss_0.4.10_linux_x86_64.tar.gz)" \
    "$(download_call goss_0.4.10_SHA256SUMS)"
}

@test "Fails when the checksums don't list the archive" {
  printf '%s  goss_0.4.10_linux_s390x.tar.gz\n' "$(printf '0%.0s' {1..64})" >"${RELEASE_DIR}/goss_0.4.10_SHA256SUMS"

  run "${CI_DIR}/install-goss.sh"

  assert_failure
  assert_file_not_exists "${RUNNER_TEMP}/goss/goss"
  assert_equal '' "$(cat "${GITHUB_PATH}")"
}

@test "Fails when dgoss doesn't match its checksum" {
  printf 'tampered\n' >"${RELEASE_DIR}/dgoss"

  run "${CI_DIR}/install-goss.sh"

  assert_failure
  assert_output_contains 'dgoss: FAILED'
  assert_equal '' "$(cat "${GITHUB_PATH}")"
  assert_equal '' "$(cat "${GITHUB_ENV}")"
}

@test "Fails when a download fails" {
  mock_set_status "${mock_curl}" 22 2

  run "${CI_DIR}/install-goss.sh"

  assert_failure
  assert_equal '' "$(cat "${GITHUB_PATH}")"
  assert_equal 2 "$(mock_get_call_num "${mock_curl}")"
}
