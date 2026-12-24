#!/usr/bin/env bash
##
# Wait for Packagist to list a tooling version, and check that it lists the
# mirror commit for it.
#
# Composer installs the archive or the commit that the Composer v2 metadata
# lists for the version, so both must come from the mirror. Packagist reads a
# new tag through a webhook, so it can lag behind. 'packages/<name>.json' is a
# separate API with a 12-hour CDN cache, so it can miss a release that
# Composer already sees. A version that is still not listed after 10 attempts
# 30 seconds apart gives a warning.
#
# Environment: MIRROR_SHA, RELEASE_VERSION.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

# The metadata is minified: each version lists only the fields that differ
# from the version before it, and '__unset' removes a field. Each version is
# expanded over the one before it, so a version that shares its commit with
# the previous one still has a 'source'.
# shellcheck disable=SC2016
expand='.packages["drevops/eddy-tooling"] // []
  | reduce .[] as $entry ({previous: {}, versions: []};
      (.previous + $entry | with_entries(select(.value != "__unset"))) as $expanded
      | {previous: $expanded, versions: (.versions + [$expanded])})
  | .versions[] | select(.version == $version) | select(.source.reference)
  | [.source.reference, .source.url // "none", .dist.reference // "none", .dist.url // "none"] | join(" ")'

for attempt in $(seq 1 10); do
  # A failed request counts as a version not listed yet, so it is retried.
  listed="$(curl -fsS --retry 3 https://repo.packagist.org/p2/drevops/eddy-tooling.json | jq -r --arg version "${RELEASE_VERSION}" "${expand}")" || listed=''

  if [ -n "${listed}" ]; then
    read -r reference source_url dist_reference dist_url <<< "${listed}"
    if [ "${reference}" != "${MIRROR_SHA}" ]; then
      fail "Packagist lists ${reference} for '${RELEASE_VERSION}', not ${MIRROR_SHA}."
    fi
    if [ "${source_url}" != 'https://github.com/drevops/eddy-tooling.git' ]; then
      fail "Packagist lists the repository ${source_url} for '${RELEASE_VERSION}'."
    fi
    if [ "${dist_reference}" != "${MIRROR_SHA}" ] || [ "${dist_url}" != "https://api.github.com/repos/drevops/eddy-tooling/zipball/${MIRROR_SHA}" ]; then
      fail "Packagist lists the archive ${dist_url} of ${dist_reference} for '${RELEASE_VERSION}', not the archive of ${MIRROR_SHA}."
    fi
    echo "Packagist lists ${MIRROR_SHA} for '${RELEASE_VERSION}'."
    exit 0
  fi

  echo "Packagist does not list '${RELEASE_VERSION}' yet (attempt ${attempt} of 10)."
  sleep 30
done

echo "::warning::Packagist did not list '${RELEASE_VERSION}' within 5 minutes. Check https://packagist.org/packages/drevops/eddy-tooling."
