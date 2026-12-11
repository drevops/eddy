#!/usr/bin/env bats
##
# Tests for verify-prompty.sh.

load _helper.bash

setup() {
  _helper_setup
  export PROMPTY_VERSION='1.4.0'
  export FINGERPRINT='755E824E80F849135F5F4043E71EDB25C4F6D89D'

  # A release with a file that the download leaves out, which the checksum
  # check skips.
  mkdir -p .prompty
  printf '<?php // embed\n' >.prompty/embed.php
  printf '<?php // prompty\n' >"${BATS_TEST_TMPDIR}/Prompty.php"
  (cd .prompty && sha256sum embed.php >SHA256SUMS)
  (cd "${BATS_TEST_TMPDIR}" && sha256sum Prompty.php >>"${WORK_DIR}/.prompty/SHA256SUMS")
  printf 'signature\n' >.prompty/SHA256SUMS.asc

  mock_gh="$(mock_command gh)"
  mock_gpg="$(mock_command gpg)"
}

# Answer the key download of 'gpg'.
mock_recv_keys() {
  local spec="$(mock_spec_add "${mock_gpg}")"

  mock_spec_arg "${spec}" '*' equals '--recv-keys'
}

# Answer 'gpg --verify' with a VALIDSIG status line for a fingerprint, on the
# standard output that the script writes to the status file.
mock_signature() {
  mock_recv_keys
  local spec="$(mock_spec_add "${mock_gpg}")"

  mock_spec_arg "${spec}" '*' equals '--verify'
  mock_spec_set_output "${spec}" "[GNUPG:] NEWSIG
[GNUPG:] GOODSIG E71EDB25C4F6D89D Prompty
[GNUPG:] VALIDSIG ${1} 2026-01-01 1767225600 0 4 0 22 8 00 ${1}
[GNUPG:] TRUST_UNDEFINED 0 pgp"
}

@test "Passes for an attested release signed by the Prompty signing key" {
  mock_signature "${FINGERPRINT}"

  run "${CI_DIR}/verify-prompty.sh"

  assert_success
  assert_output_contains 'embed.php: OK'
  assert_output_not_contains 'Prompty.php'
  mock_assert_calls \
    "gh 'attestation' 'verify' '.prompty/embed.php' '--repo' 'AlexSkrypnyk/prompty'" \
    "gpg '--batch' '--keyserver' 'hkps://keys.openpgp.org' '--recv-keys' '${FINGERPRINT}'" \
    "gpg '--batch' '--status-fd' '1' '--verify' '.prompty/SHA256SUMS.asc' '.prompty/SHA256SUMS'"
  assert_file_contains .prompty/gpg-status.txt "[GNUPG:] VALIDSIG ${FINGERPRINT} "
}

@test "Fails for a signature from another key" {
  mock_signature '0123456789ABCDEF0123456789ABCDEF01234567'

  run "${CI_DIR}/verify-prompty.sh"

  assert_failure
  assert_output_contains '::error::SHA256SUMS of Prompty 1.4.0 is not signed by the Prompty signing key.'
  assert_output_not_contains 'embed.php: OK'
}

@test "Fails when the signature does not verify" {
  mock_recv_keys
  local spec="$(mock_spec_add "${mock_gpg}")"
  mock_spec_arg "${spec}" '*' equals '--verify'
  mock_spec_set_output "${spec}" "[GNUPG:] BADSIG E71EDB25C4F6D89D Prompty"
  mock_spec_set_status "${spec}" 1

  run "${CI_DIR}/verify-prompty.sh"

  assert_failure
  assert_output_not_contains 'embed.php: OK'
}

@test "Fails without checking the signature when the attestation does not verify" {
  mock_set_status "${mock_gh}" 1 1

  run "${CI_DIR}/verify-prompty.sh"

  assert_failure
  mock_assert_not_called gpg
}

@test "Fails for a file that does not match its checksum" {
  mock_signature "${FINGERPRINT}"
  printf '<?php // changed\n' >.prompty/embed.php

  run "${CI_DIR}/verify-prompty.sh"

  assert_failure
  assert_output_contains 'embed.php: FAILED'
}

@test "Fails without verifying when the signing key does not download" {
  local spec="$(mock_spec_add "${mock_gpg}")"
  mock_spec_arg "${spec}" '*' equals '--recv-keys'
  mock_spec_set_status "${spec}" 2

  run "${CI_DIR}/verify-prompty.sh"

  assert_failure
  assert_equal 1 "$(mock_get_call_num "${mock_gpg}")"
}
