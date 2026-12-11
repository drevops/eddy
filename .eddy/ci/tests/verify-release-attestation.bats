#!/usr/bin/env bats
##
# Tests for verify-release-attestation.sh.

load _helper.bash

setup() {
  _helper_setup

  # The loop reads '.published/*', whose order follows the collation.
  export LC_ALL=C

  export MIRROR_REPO='drevops/eddy-tooling'
  export MIRROR_SHA="$(printf 'a1%.0s' {1..20})"
  export RELEASE_VERSION='1.3.0'

  mkdir .published
  touch .published/SHA256SUMS .published/eddy-tooling-1.3.0.intoto.jsonl .published/eddy-tooling-1.3.0.tar.gz

  mock_gh="$(mock_command gh)"
}

# Answer 'gh api' for the commit of the tag with the SHA passed.
mock_tag_sha() {
  local spec="$(mock_spec_add "${mock_gh}")"

  mock_spec_arg "${spec}" 1 equals 'api'
  mock_spec_set_output "${spec}" "${1}"
}

# Answer each 'gh release' subcommand passed.
mock_verify_calls() {
  local command spec

  for command in "$@"; do
    spec="$(mock_spec_add "${mock_gh}")"
    mock_spec_arg "${spec}" 1 equals 'release'
    mock_spec_arg "${spec}" 2 equals "${command}"
  done
}

@test "Verifies the release, each asset and the commit of the tag" {
  mock_verify_calls verify verify-asset
  mock_tag_sha "${MIRROR_SHA}"

  run "${CI_DIR}/verify-release-attestation.sh"

  assert_success
  mock_assert_calls \
    "gh 'release' 'verify' '1.3.0' '--repo' 'drevops/eddy-tooling'" \
    "gh 'release' 'verify-asset' '1.3.0' '.published/SHA256SUMS' '--repo' 'drevops/eddy-tooling'" \
    "gh 'release' 'verify-asset' '1.3.0' '.published/eddy-tooling-1.3.0.intoto.jsonl' '--repo' 'drevops/eddy-tooling'" \
    "gh 'release' 'verify-asset' '1.3.0' '.published/eddy-tooling-1.3.0.tar.gz' '--repo' 'drevops/eddy-tooling'" \
    "gh 'api' 'repos/drevops/eddy-tooling/commits/1.3.0' '--jq' '.sha'"
}

@test "Fails when the tag points to another commit" {
  mock_verify_calls verify verify-asset
  mock_tag_sha 'c3c3c3c'

  run "${CI_DIR}/verify-release-attestation.sh"

  assert_failure
  assert_output_contains "::error::Tag '1.3.0' points to c3c3c3c, not to ${MIRROR_SHA}."
}

@test "Fails when the release attestation does not verify" {
  local spec="$(mock_spec_add "${mock_gh}")"
  mock_spec_arg "${spec}" 2 equals 'verify'
  mock_spec_set_status "${spec}" 1

  run "${CI_DIR}/verify-release-attestation.sh"

  assert_failure
  assert_equal 1 "$(mock_get_call_num "${mock_gh}")"
}

@test "Fails when the attestation of an asset does not verify" {
  mock_verify_calls verify
  local spec="$(mock_spec_add "${mock_gh}")"
  mock_spec_arg "${spec}" 2 equals 'verify-asset'
  mock_spec_set_status "${spec}" 1

  run "${CI_DIR}/verify-release-attestation.sh"

  assert_failure
  assert_equal 2 "$(mock_get_call_num "${mock_gh}")"
}
