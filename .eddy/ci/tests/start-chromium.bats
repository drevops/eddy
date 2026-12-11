#!/usr/bin/env bats
##
# Tests for start-chromium.sh.

load _helper.bash

setup() {
  _helper_setup
  export IMAGE='selenium/standalone-chromium:latest@sha256:8c5a8629c96104c0d73df94c6437af9ab9059c4e16aa32e35b330b7d77defe0b'

  mock_docker="$(mock_command docker)"
  mock_curl="$(mock_command curl)"
  mock_sleep="$(mock_command sleep)"
}

# Answer the status checks in order: 'n' not-ready responses, then ready
# ones for the remaining checks up to 'total'.
mock_status() {
  local not_ready="${1}" total="${2}" call

  for ((call = 1; call <= total; call++)); do
    if [ "${call}" -le "${not_ready}" ]; then
      mock_set_output "${mock_curl}" '{"value": {"ready": false}}' "${call}"
    else
      mock_set_output "${mock_curl}" '{"value": {"ready": true, "message": "Selenium Grid ready."}}' "${call}"
    fi
  done
}

@test "Starts the container and passes when it is ready at once" {
  mock_status 0 2

  run "${CI_DIR}/start-chromium.sh" "${IMAGE}"

  assert_success
  mock_assert_calls \
    "docker 'run' '-d' '--name' 'chromium' '-p' '4444:4444' '${IMAGE}'" \
    "curl '-s' '--max-time' '1' 'http://localhost:4444/status'" \
    "curl '-s' '--max-time' '1' 'http://localhost:4444/status'"
  mock_assert_not_called sleep
}

@test "Waits a second between checks until the container is ready" {
  mock_status 3 5

  run "${CI_DIR}/start-chromium.sh" "${IMAGE}"

  assert_success
  assert_equal 5 "$(mock_get_call_num "${mock_curl}")"
  assert_equal 3 "$(mock_get_call_num "${mock_sleep}")"
  assert_equal 1 "$(mock_get_call_args "${mock_sleep}" 3)"
}

@test "Passes when the container is ready at the last check" {
  mock_status 30 31

  run "${CI_DIR}/start-chromium.sh" "${IMAGE}"

  assert_success
  assert_equal 30 "$(mock_get_call_num "${mock_sleep}")"
}

@test "Fails when the container is never ready" {
  mock_set_output "${mock_curl}" '{"value": {"ready": false}}'

  run "${CI_DIR}/start-chromium.sh" "${IMAGE}"

  assert_failure
  assert_output_contains '::error::Chromium failed to become ready after 30 seconds.'
  assert_equal 31 "$(mock_get_call_num "${mock_curl}")"
  assert_equal 30 "$(mock_get_call_num "${mock_sleep}")"
}

@test "Fails when the status endpoint does not answer" {
  mock_set_status "${mock_curl}" 7

  run "${CI_DIR}/start-chromium.sh" "${IMAGE}"

  assert_failure
  assert_output_contains '::error::Chromium failed to become ready after 30 seconds.'
  assert_equal 31 "$(mock_get_call_num "${mock_curl}")"
}

@test "Fails when the container does not start" {
  mock_set_status "${mock_docker}" 125 1

  run "${CI_DIR}/start-chromium.sh" "${IMAGE}"

  assert_failure
  mock_assert_not_called curl
}
