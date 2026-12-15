#!/usr/bin/env bats
##
# Tests for sign-checksums.sh.

load _helper.bash

setup() {
  _helper_setup
  export EDDY_INSTALLER_GPG_PRIVATE_KEY='-----BEGIN PGP PRIVATE KEY BLOCK-----'
  export EDDY_INSTALLER_GPG_PASSPHRASE=''
  export EDDY_INSTALLER_GPG_KEY_EMAIL='alex+eddy@drevops.com'
  export STDIN_DIR="${BATS_TEST_TMPDIR}/stdin"
  mkdir -p "${STDIN_DIR}"
  printf 'sums\n' >SHA256SUMS

  FINGERPRINT='7B8D3C9793E0FF52EAABFEC8E5322FD0EC15511E'
  KEY_URL='https://keys.openpgp.org/vks/v1/by-email/alex%2Beddy%40drevops.com'

  mock_gpg="$(mock_command gpg)"
  mock_gpgv="$(mock_command gpgv)"
  mock_curl="$(mock_command curl)"
}

# Print the colon listing of a key with a primary and a subkey fingerprint.
key_listing() {
  printf '%s:u:255:22:%s::::::scESC:::+:::ed25519:::0:\n' "${1}" "${2: -16}"
  printf 'fpr:::::::::%s:\n' "${2}"
  printf 'uid:u::::1700000000::HASH::Eddy Release Signing <alex+eddy@drevops.com>::::::::::0:\n'
  printf 'ssb:u:255:18:SUBKEY::::::e:::+:::cv25519::\n'
  printf 'fpr:::::::::0000000000000000000000000000000000000000:\n'
}

# Answer a gpg call that passes an option at a position.
mock_gpg_call() {
  local position="${1}"
  local option="${2}"
  local spec="$(mock_spec_add "${mock_gpg}")"

  mock_spec_arg "${spec}" "${position}" equals "${option}"
  echo "${spec}"
}

# Answer the import, saving the key it reads.
mock_import() {
  local spec="$(mock_gpg_call 2 '--import')"

  mock_spec_set_side_effect "${spec}" 'cat >"${STDIN_DIR}/import"'
}

# Answer the listing of the imported secret keys.
mock_secret_keys() {
  local spec="$(mock_gpg_call 3 '--list-secret-keys')"

  mock_spec_set_output "${spec}" "${1}"
}

# Answer the download of the key from keys.openpgp.org, or fail it when no
# key is passed.
mock_keyserver() {
  local spec="$(mock_spec_add "${mock_curl}")"

  mock_spec_arg "${spec}" 6 equals "${KEY_URL}"

  if [ "$#" -eq 0 ]; then
    mock_spec_set_status "${spec}" 22
  else
    mock_spec_set_side_effect "${spec}" "printf 'published key\\n' >\"\${5}\""
    spec="$(mock_gpg_call 3 '--show-keys')"
    mock_spec_set_output "${spec}" "${1}"
  fi
}

# Answer every call up to the signature, for the key in FINGERPRINT.
mock_published_key() {
  mock_import
  mock_secret_keys "$(key_listing sec "${FINGERPRINT}")"
  mock_keyserver "$(key_listing pub "${FINGERPRINT}")"
  mock_gpg_call 3 '--dearmor' >/dev/null
}

@test "Fails without the private key" {
  export EDDY_INSTALLER_GPG_PRIVATE_KEY=''

  run "${CI_DIR}/sign-checksums.sh"

  assert_failure
  assert_output_contains "::error::The EDDY_INSTALLER_GPG_PRIVATE_KEY secret of the 'installer-signing' environment is not set. RELEASING.md shows how to set it."
  mock_assert_no_calls
}

@test "Fails without the key email" {
  unset EDDY_INSTALLER_GPG_KEY_EMAIL

  run "${CI_DIR}/sign-checksums.sh"

  assert_failure
  assert_output_contains "::error::The EDDY_INSTALLER_GPG_KEY_EMAIL secret of the 'installer-signing' environment is not set. RELEASING.md shows how to set it."
  mock_assert_no_calls
}

@test "Fails when the private key holds no key" {
  mock_import
  mock_secret_keys ''

  run "${CI_DIR}/sign-checksums.sh"

  assert_failure
  assert_output_contains '::error::EDDY_INSTALLER_GPG_PRIVATE_KEY must hold exactly 1 key.'
  mock_assert_not_called curl
}

@test "Fails when the private key holds 2 keys" {
  mock_import
  mock_secret_keys "$(key_listing sec "${FINGERPRINT}")"$'\n'"$(key_listing sec 1111111111111111111111111111111111111111)"

  run "${CI_DIR}/sign-checksums.sh"

  assert_failure
  assert_output_contains '::error::EDDY_INSTALLER_GPG_PRIVATE_KEY must hold exactly 1 key.'
}

@test "Fails when keys.openpgp.org has no key for the email" {
  mock_import
  mock_secret_keys "$(key_listing sec "${FINGERPRINT}")"
  mock_keyserver

  run "${CI_DIR}/sign-checksums.sh"

  assert_failure
  assert_output_contains "::error::keys.openpgp.org has no key confirmed for the EDDY_INSTALLER_GPG_KEY_EMAIL address. Upload signing key ${FINGERPRINT} there and confirm the address, as RELEASING.md describes."
}

@test "Fails when keys.openpgp.org confirms another key for the email" {
  mock_import
  mock_secret_keys "$(key_listing sec "${FINGERPRINT}")"
  mock_keyserver "$(key_listing pub 1111111111111111111111111111111111111111)"

  run "${CI_DIR}/sign-checksums.sh"

  assert_failure
  assert_output_contains "::error::The key confirmed for the EDDY_INSTALLER_GPG_KEY_EMAIL address on keys.openpgp.org is not signing key ${FINGERPRINT}."
  mock_assert_not_called gpgv
}

@test "Signs with a key that has no passphrase and verifies with the keyserver copy" {
  mock_published_key
  mock_gpg_call 3 '--detach-sign' >/dev/null

  run "${CI_DIR}/sign-checksums.sh"

  assert_success
  assert_equal "${EDDY_INSTALLER_GPG_PRIVATE_KEY}" "$(cat "${STDIN_DIR}/import")"
  assert_file_contains "${RUNNER_TEMP}/release-key.asc" 'published key'
  mock_assert_calls \
    "gpg '--batch' '--import'" \
    "gpg '--batch' '--with-colons' '--list-secret-keys'" \
    "curl '-fsS' '--retry' '3' '-o' '${RUNNER_TEMP}/release-key.asc' '${KEY_URL}'" \
    "gpg '--batch' '--with-colons' '--show-keys' '${RUNNER_TEMP}/release-key.asc'" \
    "gpg '--batch' '--yes' '--dearmor' '--output' '${RUNNER_TEMP}/release-key.gpg' '${RUNNER_TEMP}/release-key.asc'" \
    "gpg '--batch' '--yes' '--detach-sign' '--armor' 'SHA256SUMS'" \
    "gpgv '--keyring' '${RUNNER_TEMP}/release-key.gpg' 'SHA256SUMS.asc' 'SHA256SUMS'"
}

@test "Signs with a key that has a passphrase" {
  export EDDY_INSTALLER_GPG_PASSPHRASE='secret phrase'
  mock_published_key
  local spec="$(mock_gpg_call 3 '--pinentry-mode')"
  mock_spec_set_side_effect "${spec}" 'cat >"${STDIN_DIR}/passphrase"'

  run "${CI_DIR}/sign-checksums.sh"

  assert_success
  assert_equal 'secret phrase' "$(cat "${STDIN_DIR}/passphrase")"
  assert_equal "--batch --yes --pinentry-mode loopback --passphrase-fd 0 --detach-sign --armor SHA256SUMS" "$(mock_get_call_args "${mock_gpg}" 5)"
  mock_assert_called gpgv
}

@test "Signs when the passphrase is unset" {
  unset EDDY_INSTALLER_GPG_PASSPHRASE
  mock_published_key
  mock_gpg_call 3 '--detach-sign' >/dev/null

  run "${CI_DIR}/sign-checksums.sh"

  assert_success
}

@test "Fails when the signature does not verify with the keyserver copy" {
  mock_published_key
  mock_gpg_call 3 '--detach-sign' >/dev/null
  mock_set_status "${mock_gpgv}" 1

  run "${CI_DIR}/sign-checksums.sh"

  assert_failure
}
