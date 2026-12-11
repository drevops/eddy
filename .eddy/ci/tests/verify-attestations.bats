#!/usr/bin/env bats
##
# Tests for verify-attestations.sh.

load _helper.bash

setup() {
  _helper_setup
  printf 'installer\n' >install.php
  printf 'archive\n' >eddy-5.4.0.tar.gz
  sha256sum install.php eddy-5.4.0.tar.gz >SHA256SUMS
  mock_gh="$(mock_command gh)"
}

@test "Verifies each asset against the bundle" {
  run "${CI_DIR}/verify-attestations.sh" eddy-5.4.0.intoto.jsonl install.php eddy-5.4.0.tar.gz SHA256SUMS

  assert_success
  mock_assert_calls \
    "gh 'attestation' 'verify' 'install.php' '--bundle' 'eddy-5.4.0.intoto.jsonl' '--repo' 'drevops/eddy'" \
    "gh 'attestation' 'verify' 'eddy-5.4.0.tar.gz' '--bundle' 'eddy-5.4.0.intoto.jsonl' '--repo' 'drevops/eddy'" \
    "gh 'attestation' 'verify' 'SHA256SUMS' '--bundle' 'eddy-5.4.0.intoto.jsonl' '--repo' 'drevops/eddy'"
}

@test "Accepts only the main runs of a signer workflow" {
  run "${CI_DIR}/verify-attestations.sh" --signer .github/workflows/eddy-mirror-tooling.yml bundle.jsonl install.php

  assert_success
  mock_assert_calls "gh 'attestation' 'verify' 'install.php' '--bundle' 'bundle.jsonl' '--repo' 'drevops/eddy' '--signer-workflow' 'drevops/eddy/.github/workflows/eddy-mirror-tooling.yml' '--source-ref' 'refs/heads/main'"
}

@test "Checks the checksums before the attestations" {
  run "${CI_DIR}/verify-attestations.sh" --check-sums bundle.jsonl install.php

  assert_success
  assert_output_contains 'install.php: OK'
  assert_output_contains 'eddy-5.4.0.tar.gz: OK'
  mock_assert_calls "gh 'attestation' 'verify' 'install.php' '--bundle' 'bundle.jsonl' '--repo' 'drevops/eddy'"
}

@test "Fails on a changed asset before verifying any attestation" {
  printf 'changed\n' >install.php

  run "${CI_DIR}/verify-attestations.sh" --check-sums --signer .github/workflows/eddy-release.yml bundle.jsonl install.php

  assert_failure
  assert_output_contains 'install.php: FAILED'
  mock_assert_not_called gh
}

@test "Fails when an attestation does not verify" {
  mock_set_status "${mock_gh}" 0 1
  mock_set_status "${mock_gh}" 1 2

  run "${CI_DIR}/verify-attestations.sh" bundle.jsonl install.php eddy-5.4.0.tar.gz SHA256SUMS

  assert_failure
  assert_equal 2 "$(mock_get_call_num "${mock_gh}")"
}
