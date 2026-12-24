#!/usr/bin/env bash
##
# Attach the assets in '.release/' to the draft release of a tag and publish
# it.
#
# The draft is the release of the tag, an untagged Release Drafter draft or a
# new one. A published release passes only when it holds the same installer.
#
# Environment: GH_REPO, GH_TOKEN, GITHUB_SHA, RUNNER_TEMP, TAG.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

# Tags can move while the job waits in its queue or runs, and the assets must
# match the commit the tag points to.
check_tag() {
  local tag_sha
  tag_sha="$(gh api "repos/${GH_REPO}/commits/${TAG}" --jq .sha)"
  if [ "${tag_sha}" != "${GITHUB_SHA}" ]; then
    fail "Tag '${TAG}' now points to ${tag_sha}, not to ${GITHUB_SHA}, which the assets were built from."
  fi
}

# A draft can hold assets that this run didn't upload, and a published release
# is immutable.
check_assets() {
  local expected
  local actual
  expected="$(cd .release && sha256sum -- * | awk '{ print $2 " sha256:" $1 }' | LC_ALL=C sort)"
  actual="$(gh release view "${TAG}" --json assets --jq '.assets[] | .name + " " + .digest' | LC_ALL=C sort)"
  if [ "${actual}" != "${expected}" ]; then
    echo "Expected assets:"
    echo "${expected}"
    echo "Assets of the draft:"
    echo "${actual}"
    fail "The assets of the draft release '${TAG}' are not the ones that this run built. Delete the assets that don't belong to it, then re-run the job."
  fi
}

check_tag

state="$(release_state "${TAG}")"

# A published release comes from an earlier run of this job or from the
# Publish release button.
if [ "${state}" = 'published' ]; then
  published=0
  release_published_with "${TAG}" .release/install.php || published=$?
  if [ "${published}" = 0 ]; then
    echo "Release '${TAG}' is already published with this installer."
    exit 0
  fi
  [ "${published}" != 2 ] || fail "Could not download the installer of the published release '${TAG}'. Re-run the job."
  fail "Release '${TAG}' is published without this installer, and an immutable release takes no new assets. Release a new version with a tag push, as RELEASING.md describes."
fi

# Release Drafter names its draft after the version it guesses, which can
# differ from the pushed tag. A draft whose tag exists already belongs to
# another release.
draft=''
if [ "${state}" = 'none' ]; then
  # A loop header hides the status of its list, and a missed draft leaves
  # Release Drafter's draft next to a new one.
  drafts="$(gh release list --json tagName,isDraft --jq '.[] | select(.isDraft) | .tagName')" || fail 'Could not list the draft releases.'
  for candidate in ${drafts}; do
    if gh api "repos/${GH_REPO}/git/ref/tags/${candidate}" >/dev/null 2>"${RUNNER_TEMP}/tag-ref.log"; then
      continue
    fi
    # Only a missing tag frees its draft. Any other failure would retag the
    # draft of a release that exists.
    if ! grep -q 'HTTP 404' "${RUNNER_TEMP}/tag-ref.log"; then
      cat "${RUNNER_TEMP}/tag-ref.log" >&2
      fail "Could not read tag '${candidate}'."
    fi
    draft="${candidate}"
    break
  done
fi

if [ -n "${draft}" ]; then
  # The notes link the changes up to the version Release Drafter guessed.
  # They change with the tag, so a retry that finds the draft of the tag
  # keeps the fixed link.
  notes="$(gh release view "${draft}" --json body --jq .body)"
  printf '%s\n' "${notes//...${draft}/...${TAG}}" >"${RUNNER_TEMP}/notes.md"
  gh release edit "${draft}" --tag "${TAG}" --title "${TAG}" --notes-file "${RUNNER_TEMP}/notes.md"
elif [ "${state}" = 'none' ]; then
  gh release create "${TAG}" --title "${TAG}" --generate-notes --draft --verify-tag
fi

prerelease='false'
if [[ "${TAG}" == *-* ]]; then
  prerelease='true'
fi

# A release for an older version must not take "latest" from a newer one.
latest='false'
if [ "${prerelease}" = 'false' ]; then
  if ! tags="$(gh release list --exclude-drafts --exclude-pre-releases --limit 1000 --json tagName --jq '.[].tagName')"; then
    fail 'Could not list the published releases.'
  fi
  # Older releases can carry a 'v' prefix, which sorts after digits, or a tag
  # that isn't a version at all.
  highest="$(printf '%s\n%s\n' "${tags}" "${TAG}" | sed 's/^v//' | highest_version)"
  if [ "${highest}" = "${TAG}" ]; then
    latest='true'
  fi
fi

gh release upload "${TAG}" .release/* --clobber

gh release view "${TAG}" --json body --jq .body >"${RUNNER_TEMP}/notes.md"

check_tag
check_assets
gh release edit "${TAG}" --notes-file "${RUNNER_TEMP}/notes.md" --draft=false --prerelease="${prerelease}" --latest="${latest}" --verify-tag
