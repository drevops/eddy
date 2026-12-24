#!/usr/bin/env bats
##
# Tests for verify-packagist.sh.

load _helper.bash

setup() {
  _helper_setup
  export MIRROR_SHA="$(printf 'a1%.0s' {1..20})"
  export RELEASE_VERSION='1.3.0'

  mock_curl="$(mock_command curl)"
  mock_sleep="$(mock_command sleep)"
}

# Print the 'source' and the 'dist' that Packagist lists for a commit, with
# another archive URL when one is passed.
origin() {
  echo "\"source\":{\"url\":\"https://github.com/drevops/eddy-tooling.git\",\"type\":\"git\",\"reference\":\"$1\"},\"dist\":{\"url\":\"${2:-https://api.github.com/repos/drevops/eddy-tooling/zipball/$1}\",\"type\":\"zip\",\"reference\":\"$1\"}"
}

# Print the Composer v2 metadata of the tooling with a version and its
# reference for each 'version=reference' pair passed.
metadata() {
  local pair
  local versions=()

  for pair in "$@"; do
    versions+=("{\"version\":\"${pair%%=*}\",$(origin "${pair#*=}")}")
  done

  local IFS=','
  echo "{\"packages\":{\"drevops/eddy-tooling\":[${versions[*]}]},\"minified\":\"composer/2.0\"}"
}

@test "Passes when Packagist lists the mirror commit" {
  mock_set_output "${mock_curl}" "$(metadata "1.3.0=${MIRROR_SHA}" '1.2.0=b2b2b2b')" 1

  run "${CI_DIR}/verify-packagist.sh"

  assert_success
  assert_output_contains "Packagist lists ${MIRROR_SHA} for '1.3.0'."
  assert_equal '-fsS --retry 3 https://repo.packagist.org/p2/drevops/eddy-tooling.json' "$(mock_get_call_args "${mock_curl}" 1)"
  mock_assert_not_called sleep
}

@test "Reads the commit that a version shares with the version before it" {
  # Minified metadata leaves out the fields that equal the previous version's.
  mock_set_output "${mock_curl}" "{\"packages\":{\"drevops/eddy-tooling\":[{\"version\":\"1.3.1\",$(origin "${MIRROR_SHA}")},{\"version\":\"1.3.0\"}]},\"minified\":\"composer/2.0\"}" 1

  run "${CI_DIR}/verify-packagist.sh"

  assert_success
  assert_output_contains "Packagist lists ${MIRROR_SHA} for '1.3.0'."
}

@test "Reads no commit for a version whose metadata unsets its source" {
  mock_set_output "${mock_curl}" "{\"packages\":{\"drevops/eddy-tooling\":[{\"version\":\"1.3.1\",$(origin "${MIRROR_SHA}")},{\"version\":\"1.3.0\",\"source\":\"__unset\"}]}}"

  run "${CI_DIR}/verify-packagist.sh"

  assert_success
  assert_output_contains "Packagist does not list '1.3.0' yet (attempt 10 of 10)."
}

@test "Retries until Packagist lists the version" {
  mock_set_output "${mock_curl}" "$(metadata '1.2.0=b2b2b2b')" 1
  mock_set_output "${mock_curl}" "$(metadata '1.2.0=b2b2b2b')" 2
  mock_set_output "${mock_curl}" "$(metadata "1.3.0=${MIRROR_SHA}" '1.2.0=b2b2b2b')" 3

  run "${CI_DIR}/verify-packagist.sh"

  assert_success
  assert_output_contains "Packagist does not list '1.3.0' yet (attempt 1 of 10)."
  assert_output_contains "Packagist does not list '1.3.0' yet (attempt 2 of 10)."
  assert_output_contains "Packagist lists ${MIRROR_SHA} for '1.3.0'."
  assert_equal 2 "$(mock_get_call_num "${mock_sleep}")"
  assert_equal '30' "$(mock_get_call_args "${mock_sleep}" 1)"
}

@test "Retries when Packagist can't be reached" {
  mock_set_status "${mock_curl}" 22 1
  mock_set_output "${mock_curl}" "$(metadata "1.3.0=${MIRROR_SHA}")" 2

  run "${CI_DIR}/verify-packagist.sh"

  assert_success
  assert_output_contains "Packagist does not list '1.3.0' yet (attempt 1 of 10)."
  assert_output_contains "Packagist lists ${MIRROR_SHA} for '1.3.0'."
}

@test "Retries when Packagist does not know the package yet" {
  mock_set_output "${mock_curl}" '{"packages":{}}' 1
  mock_set_output "${mock_curl}" "$(metadata "1.3.0=${MIRROR_SHA}")" 2

  run "${CI_DIR}/verify-packagist.sh"

  assert_success
  assert_output_contains "Packagist does not list '1.3.0' yet (attempt 1 of 10)."
}

@test "Fails when Packagist lists another commit" {
  mock_set_output "${mock_curl}" "$(metadata '1.3.0=c3c3c3c')" 1

  run "${CI_DIR}/verify-packagist.sh"

  assert_failure
  assert_output_contains "::error::Packagist lists c3c3c3c for '1.3.0', not ${MIRROR_SHA}."
  mock_assert_not_called sleep
}

@test "Fails when Packagist lists another archive" {
  mock_set_output "${mock_curl}" "{\"packages\":{\"drevops/eddy-tooling\":[{\"version\":\"1.3.0\",$(origin "${MIRROR_SHA}" 'https://example.com/eddy-tooling.zip')}]}}" 1

  run "${CI_DIR}/verify-packagist.sh"

  assert_failure
  assert_output_contains "::error::Packagist lists the archive https://example.com/eddy-tooling.zip of ${MIRROR_SHA} for '1.3.0', not the archive of ${MIRROR_SHA}."
}

@test "Fails when Packagist lists another repository" {
  mock_set_output "${mock_curl}" "{\"packages\":{\"drevops/eddy-tooling\":[{\"version\":\"1.3.0\",\"source\":{\"url\":\"https://example.com/eddy-tooling.git\",\"reference\":\"${MIRROR_SHA}\"}}]}}" 1

  run "${CI_DIR}/verify-packagist.sh"

  assert_failure
  assert_output_contains "::error::Packagist lists the repository https://example.com/eddy-tooling.git for '1.3.0'."
}

@test "Warns when Packagist does not list the version after 10 attempts" {
  mock_set_output "${mock_curl}" "$(metadata '1.2.0=b2b2b2b' '1.3.0-rc.1=c3c3c3c')"

  run "${CI_DIR}/verify-packagist.sh"

  assert_success
  assert_output_contains "Packagist does not list '1.3.0' yet (attempt 10 of 10)."
  assert_output_contains "::warning::Packagist did not list '1.3.0' within 5 minutes. Check https://packagist.org/packages/drevops/eddy-tooling."
  assert_equal 10 "$(mock_get_call_num "${mock_curl}")"
  assert_equal 10 "$(mock_get_call_num "${mock_sleep}")"
}
