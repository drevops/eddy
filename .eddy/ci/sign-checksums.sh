#!/usr/bin/env bash
##
# Sign 'SHA256SUMS' in the current directory into 'SHA256SUMS.asc'.
#
# The key must be the one that keys.openpgp.org confirms for
# EDDY_INSTALLER_GPG_KEY_EMAIL. keys.openpgp.org publishes an address on a
# key only after its owner confirms it, so the email lookup returns the key
# the maintainer confirmed. EDDY_INSTALLER_GPG_PASSPHRASE is needed only for
# a key that has a passphrase.
#
# Environment: EDDY_INSTALLER_GPG_PASSPHRASE, EDDY_INSTALLER_GPG_PRIVATE_KEY,
# EDDY_INSTALLER_GPG_KEY_EMAIL, RUNNER_TEMP.
# Output: 'SHA256SUMS.asc'.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

[ -n "${EDDY_INSTALLER_GPG_PRIVATE_KEY:-}" ] || fail "The EDDY_INSTALLER_GPG_PRIVATE_KEY secret of the 'installer-signing' environment is not set. RELEASING.md shows how to set it."
[ -n "${EDDY_INSTALLER_GPG_KEY_EMAIL:-}" ] || fail "The EDDY_INSTALLER_GPG_KEY_EMAIL secret of the 'installer-signing' environment is not set. RELEASING.md shows how to set it."

echo "${EDDY_INSTALLER_GPG_PRIVATE_KEY}" | gpg --batch --import

secret_keys="$(gpg --batch --with-colons --list-secret-keys)"
if [ "$(grep -c '^sec:' <<<"${secret_keys}")" != 1 ]; then
  fail 'EDDY_INSTALLER_GPG_PRIVATE_KEY must hold exactly 1 key.'
fi
fingerprint="$(awk -F: '$1 == "fpr" { print $10; exit }' <<<"${secret_keys}")"

email_path="$(jq -rn --arg email "${EDDY_INSTALLER_GPG_KEY_EMAIL}" '$email | @uri')"
if ! curl -fsS --retry 3 -o "${RUNNER_TEMP}/release-key.asc" "https://keys.openpgp.org/vks/v1/by-email/${email_path}"; then
  fail "keys.openpgp.org has no key confirmed for the EDDY_INSTALLER_GPG_KEY_EMAIL address. Upload signing key ${fingerprint} there and confirm the address, as RELEASING.md describes."
fi

published_key="$(gpg --batch --with-colons --show-keys "${RUNNER_TEMP}/release-key.asc")"
if [ "$(awk -F: '$1 == "fpr" { print $10; exit }' <<<"${published_key}")" != "${fingerprint}" ]; then
  fail "The key confirmed for the EDDY_INSTALLER_GPG_KEY_EMAIL address on keys.openpgp.org is not signing key ${fingerprint}."
fi

gpg --batch --yes --dearmor --output "${RUNNER_TEMP}/release-key.gpg" "${RUNNER_TEMP}/release-key.asc"

if [ -n "${EDDY_INSTALLER_GPG_PASSPHRASE:-}" ]; then
  echo "${EDDY_INSTALLER_GPG_PASSPHRASE}" | gpg --batch --yes --pinentry-mode loopback --passphrase-fd 0 --detach-sign --armor SHA256SUMS
else
  gpg --batch --yes --detach-sign --armor SHA256SUMS
fi

# 'gpgv' trusts only the keyserver copy, so a signature by any other key in
# the runner's keyring fails.
gpgv --keyring "${RUNNER_TEMP}/release-key.gpg" SHA256SUMS.asc SHA256SUMS
