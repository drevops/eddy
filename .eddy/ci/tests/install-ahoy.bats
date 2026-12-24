#!/usr/bin/env bats
##
# Tests for install-ahoy.sh.

load _helper.bash

setup() {
  _helper_setup
  export AHOY_VERSION='v3.0.2'
  export RUNNER_TOOL_CACHE="${BATS_TEST_TMPDIR}/tool-cache"

  # The release assets that 'curl' serves, by file name.
  export ASSET_DIR="${BATS_TEST_TMPDIR}/assets"
  mkdir -p "${ASSET_DIR}"

  mock_curl="$(mock_command curl)"
  mock_set_side_effect "${mock_curl}" 'url="${*: -1}"; cp "${ASSET_DIR}/${url##*/}" .'
}

# Mock both checksum commands, which run for real, so the call log shows which
# one ran. The fixtures compute their checksums before this.
mock_checksums() {
  mock_set_forward "$(mock_command sha256sum)"
  mock_set_forward "$(mock_command shasum)"
}

# Publish a release asset and a checksums file that lists it.
fixture_release() {
  local file="${1}"

  printf 'ahoy binary\n' >"${ASSET_DIR}/${file}"
  {
    printf '%s  %s\n' "$(printf 'other\n' | sha256sum | cut -d ' ' -f 1)" 'ahoy-bin-other'
    printf '%s  %s\n' "$(sha256sum <"${ASSET_DIR}/${file}" | cut -d ' ' -f 1)" "${file}"
  } >"${ASSET_DIR}/ahoy_3.0.2_checksums.txt"
  pin_checksums
}

# Pin the checksums file that the release holds.
pin_checksums() {
  AHOY_CHECKSUMS_SHA256="$(sha256sum <"${ASSET_DIR}/ahoy_3.0.2_checksums.txt" | cut -d ' ' -f 1)"
  export AHOY_CHECKSUMS_SHA256
}

# Run the script for an operating system and an architecture, and assert the
# asset it downloads, the binary it installs and the checksum command it runs.
assert_installs() {
  local os="${1}" arch="${2}" file="${3}" binary="${4}" checksum="${5}"
  local base='https://github.com/ahoy-cli/ahoy/releases/download/v3.0.2'

  export RUNNER_OS="${os}" RUNNER_ARCH="${arch}"
  fixture_release "${file}"
  mock_checksums

  run "${CI_DIR}/install-ahoy.sh"

  assert_success
  assert_output_contains "${file}: OK"
  mock_assert_calls \
    "curl '-fsSLO' '--retry' '5' '--retry-all-errors' '--retry-delay' '5' '${base}/${file}'" \
    "curl '-fsSLO' '--retry' '5' '--retry-all-errors' '--retry-delay' '5' '${base}/ahoy_3.0.2_checksums.txt'" \
    "${checksum}" \
    "${checksum}"
  assert_file_exists "${RUNNER_TOOL_CACHE}/ahoy/${binary}"
  assert_file_not_exists "${RUNNER_TOOL_CACHE}/ahoy/${file}"
  [ -x "${RUNNER_TOOL_CACHE}/ahoy/${binary}" ]
  run cat "${GITHUB_PATH}"
  assert_output "${RUNNER_TOOL_CACHE}/ahoy"
}

@test "Installs the static Linux build on x64" {
  assert_installs Linux X64 ahoy-bin-linux-amd64-static ahoy "sha256sum '-c' '-'"
}

@test "Installs the static Linux build on arm64" {
  assert_installs Linux ARM64 ahoy-bin-linux-arm64-static ahoy "sha256sum '-c' '-'"
}

@test "Installs the macOS build on x64 and checks it with shasum" {
  assert_installs macOS X64 ahoy-bin-darwin-amd64 ahoy "shasum '-a' '256' '-c' '-'"
}

@test "Installs the macOS build on arm64 and checks it with shasum" {
  assert_installs macOS ARM64 ahoy-bin-darwin-arm64 ahoy "shasum '-a' '256' '-c' '-'"
}

@test "Installs the Windows build on x64 as ahoy.exe" {
  assert_installs Windows X64 ahoy-bin-windows-amd64.exe ahoy.exe "sha256sum '-c' '-'"
}

@test "Installs the Windows build on arm64 as ahoy.exe" {
  assert_installs Windows ARM64 ahoy-bin-windows-arm64.exe ahoy.exe "sha256sum '-c' '-'"
}

@test "Fails on an architecture with no release asset" {
  export RUNNER_OS='Linux' RUNNER_ARCH='ARM'

  run "${CI_DIR}/install-ahoy.sh"

  assert_failure
  assert_output_contains '::error::No Ahoy release asset for the ARM architecture.'
  mock_assert_no_calls
}

@test "Fails on an operating system with no release asset" {
  export RUNNER_OS='FreeBSD' RUNNER_ARCH='X64'

  run "${CI_DIR}/install-ahoy.sh"

  assert_failure
  assert_output_contains '::error::No Ahoy release asset for FreeBSD.'
  mock_assert_no_calls
}

@test "Fails when the asset does not match its checksum" {
  export RUNNER_OS='Linux' RUNNER_ARCH='X64'
  fixture_release ahoy-bin-linux-amd64-static
  printf 'changed\n' >"${ASSET_DIR}/ahoy-bin-linux-amd64-static"
  mock_checksums

  run "${CI_DIR}/install-ahoy.sh"

  assert_failure
  assert_output_contains 'ahoy-bin-linux-amd64-static: FAILED'
  assert_file_not_exists "${RUNNER_TOOL_CACHE}/ahoy/ahoy"
  assert_equal '' "$(cat "${GITHUB_PATH}")"
}

@test "Fails when the checksums file does not list the asset" {
  export RUNNER_OS='Linux' RUNNER_ARCH='X64'
  fixture_release ahoy-bin-linux-amd64-static
  printf '%s  %s\n' "$(printf 'other\n' | sha256sum | cut -d ' ' -f 1)" 'ahoy-bin-other' >"${ASSET_DIR}/ahoy_3.0.2_checksums.txt"
  pin_checksums
  mock_checksums

  run "${CI_DIR}/install-ahoy.sh"

  assert_failure
  assert_file_not_exists "${RUNNER_TOOL_CACHE}/ahoy/ahoy"
  assert_equal '' "$(cat "${GITHUB_PATH}")"
}

@test "Fails when the checksums file is not the pinned one" {
  export RUNNER_OS='Linux' RUNNER_ARCH='X64'
  fixture_release ahoy-bin-linux-amd64-static
  printf 'replaced\n' >"${ASSET_DIR}/ahoy-bin-linux-amd64-static"
  printf '%s  %s\n' "$(sha256sum <"${ASSET_DIR}/ahoy-bin-linux-amd64-static" | cut -d ' ' -f 1)" 'ahoy-bin-linux-amd64-static' >"${ASSET_DIR}/ahoy_3.0.2_checksums.txt"
  mock_checksums

  run "${CI_DIR}/install-ahoy.sh"

  assert_failure
  assert_output_contains 'ahoy_3.0.2_checksums.txt: FAILED'
  assert_file_not_exists "${RUNNER_TOOL_CACHE}/ahoy/ahoy"
  assert_equal '' "$(cat "${GITHUB_PATH}")"
}

@test "Fails when a download fails" {
  export RUNNER_OS='Linux' RUNNER_ARCH='X64'
  mock_set_status "${mock_curl}" 22 1

  run "${CI_DIR}/install-ahoy.sh"

  assert_failure
  assert_equal 1 "$(mock_get_call_num "${mock_curl}")"
  assert_equal '' "$(cat "${GITHUB_PATH}")"
}
