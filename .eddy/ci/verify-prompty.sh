#!/usr/bin/env bash
##
# Verify the Prompty release in '.prompty' by its attestation and by the GPG
# signature of its 'SHA256SUMS', then check its files against the checksums.
#
# 'gpg' accepts any key in its keyring, so the signature must come from the
# pinned fingerprint of the Prompty signing key.
#
# Environment: GH_TOKEN, PROMPTY_VERSION.
# Output: '.prompty/gpg-status.txt'.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

fingerprint=755E824E80F849135F5F4043E71EDB25C4F6D89D

gh attestation verify .prompty/embed.php --repo AlexSkrypnyk/prompty
gpg --batch --keyserver hkps://keys.openpgp.org --recv-keys "${fingerprint}"
gpg --batch --status-fd 1 --verify .prompty/SHA256SUMS.asc .prompty/SHA256SUMS >.prompty/gpg-status.txt
grep -q "^\[GNUPG:\] VALIDSIG ${fingerprint} " .prompty/gpg-status.txt || fail "SHA256SUMS of Prompty ${PROMPTY_VERSION} is not signed by the Prompty signing key."

cd .prompty
sha256sum --ignore-missing -c SHA256SUMS
