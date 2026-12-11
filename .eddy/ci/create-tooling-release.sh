#!/usr/bin/env bash
##
# Create the release of a tooling version on the mirror from the assets in
# '.release/', then publish it.
#
# A release that an earlier run of this script left behind is reused when it
# targets the same commit. 2 runs can pass the version check of the build job
# while both wait for approval, so the published versions are checked again.
#
# Environment: GH_REPO, GH_TOKEN, GITHUB_REPOSITORY, GITHUB_RUN_ID,
# GITHUB_SERVER_URL, GITHUB_SHA, MIRROR_REPO, MIRROR_SHA, RELEASE_VERSION,
# RUNNER_TEMP.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

state="$(release_state "${RELEASE_VERSION}")"

# A published release comes from an earlier run of this job.
if [ "${state}" = 'published' ]; then
  published=0
  release_published_with "${RELEASE_VERSION}" .release/SHA256SUMS || published=$?
  if [ "${published}" = 0 ]; then
    echo "Release '${RELEASE_VERSION}' is already published with these assets."
    exit 0
  fi
  [ "${published}" != 2 ] || fail "Could not download the checksums of the published release '${RELEASE_VERSION}'. Re-run the job."
  fail "Release '${RELEASE_VERSION}' is published without these assets, and an immutable release takes no new assets. Release a new version."
fi

# A draft left by an earlier run must target the same commit.
if [ "${state}" = 'draft' ]; then
  target="$(gh release view "${RELEASE_VERSION}" --json targetCommitish --jq .targetCommitish)"
  if [ "${target}" != "${MIRROR_SHA}" ]; then
    fail "The draft of '${RELEASE_VERSION}' targets '${target}', not ${MIRROR_SHA}. Delete the draft, then run this workflow again."
  fi
fi

# A release approved after this run's build job can be higher.
if ! published="$(gh release list --exclude-drafts --exclude-pre-releases --limit 1000 --json tagName --jq '.[].tagName')"; then
  fail "Could not list the releases of ${MIRROR_REPO}."
fi
previous="$(highest_version <<<"${published}")"
if grep -qxF "${RELEASE_VERSION%%-*}" <<<"${published}"; then
  fail "'${RELEASE_VERSION%%-*}' is already released. Release a higher version."
fi
if [ -n "${previous}" ] && [ "$(printf '%s\n%s\n' "${previous}" "${RELEASE_VERSION%%-*}" | highest_version)" != "${RELEASE_VERSION%%-*}" ]; then
  fail "'${RELEASE_VERSION}' is lower than the published release '${previous}'. Release a higher version."
fi

if [ "${state}" = 'none' ]; then
  source_url="${GITHUB_SERVER_URL}/${GITHUB_REPOSITORY}"
  signer="${GITHUB_REPOSITORY}/.github/workflows/eddy-mirror-tooling.yml"

  # The marker lets 'create-eddy-tooling-release-notes' tell these notes from
  # the full ones that replace them.
  {
    echo "Released from [${GITHUB_REPOSITORY}@${GITHUB_SHA::7}](${source_url}/commit/${GITHUB_SHA}) by the [Eddy - Mirror tooling](${source_url}/actions/runs/${GITHUB_RUN_ID}) workflow."
    echo
    echo "[Tooling changes](${source_url}/commits/${GITHUB_SHA}/.eddy/tooling) in \`${GITHUB_REPOSITORY}\`."
    echo
    echo 'Check the provenance of the archive:'
    echo
    echo '```bash'
    echo "gh attestation verify eddy-tooling-${RELEASE_VERSION}.tar.gz --bundle eddy-tooling-${RELEASE_VERSION}.intoto.jsonl --repo ${GITHUB_REPOSITORY} --signer-workflow ${signer} --source-ref refs/heads/main"
    echo '```'
    if [ -n "${previous}" ]; then
      echo
      echo "**Full Changelog**: ${GITHUB_SERVER_URL}/${MIRROR_REPO}/compare/${previous}...${RELEASE_VERSION}"
    fi
    echo
    echo '<!-- release-tooling:default-notes -->'
  } >"${RUNNER_TEMP}/notes.md"

  gh release create "${RELEASE_VERSION}" --draft --title "${RELEASE_VERSION}" --target "${MIRROR_SHA}" --notes-file "${RUNNER_TEMP}/notes.md"
fi

prerelease='false'
if [[ "${RELEASE_VERSION}" == *-* ]]; then
  prerelease='true'
fi

# The check above leaves no published release higher than this one.
latest='false'
if [ "${prerelease}" = 'false' ]; then
  latest='true'
fi

gh release upload "${RELEASE_VERSION}" .release/* --clobber
gh release edit "${RELEASE_VERSION}" --draft=false --prerelease="${prerelease}" --latest="${latest}"
