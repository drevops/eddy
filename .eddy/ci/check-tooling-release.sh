#!/usr/bin/env bash
##
# Check the tooling release that the constraint in
# 'scripts/.eddy-tooling-version' starts from.
#
# The release that the constraint starts from must be published. On an
# 'X.Y.0' version, pre-releases included, the newest release that the
# constraint allows must also hold '.eddy/tooling/' of the release commit and
# carry an attestation from a 'main' run of 'eddy-mirror-tooling.yml'.
#
# Environment: GH_TOKEN, GITHUB_REPOSITORY, GITHUB_SHA, RELEASE_VERSION,
# RUNNER_TEMP, TOOLING_REPO.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

constraint="$(tr -d '[:space:]' 2>/dev/null <scripts/.eddy-tooling-version || true)"
[[ "${constraint}" =~ ^~(([0-9]+\.[0-9]+)\.[0-9]+)$ ]] || fail "The tooling constraint '${constraint}' in scripts/.eddy-tooling-version is not a '~X.Y.Z' constraint."
floor="${BASH_REMATCH[1]}"
minor="${BASH_REMATCH[2]}"

if ! releases="$(gh release list --repo "${TOOLING_REPO}" --exclude-drafts --exclude-pre-releases --limit 1000 --json tagName --jq '.[].tagName')"; then
  fail "Could not list the releases of ${TOOLING_REPO}."
fi
if ! grep -qxF "${floor}" <<<"${releases}"; then
  fail "Tooling ${floor}, which the constraint '${constraint}' starts from, is not a published release of ${TOOLING_REPO}. Release the tooling first."
fi

if [[ ! "${RELEASE_VERSION}" =~ ^[0-9]+\.[0-9]+\.0(-|$) ]]; then
  echo "Tooling ${floor} is published. ${RELEASE_VERSION} is a patch release, so unreleased tooling changes are allowed."
  exit 0
fi

tooling="$(grep -E "^${minor//./\\.}\.[0-9]+$" <<<"${releases}" | sort -V | tail -n 1)"

# The release preparation and Renovate change the constraint example in
# 'README.md' and the dependency manifests in 'assets/' after the tooling
# release, so those files are left out of the comparison. The listing is
# recursive, so a file inside a directory can be left out. awk reads the
# pattern from the environment, since 'awk -v' turns '\.' into '.'.
export EXCLUDED='^(README\.md|assets/(composer\.dev\.json|package\.json|package-lock\.json))$'
git fetch --quiet --no-tags --depth 1 "https://github.com/${TOOLING_REPO}.git" "refs/tags/${tooling}"
released_tree="$(git ls-tree -r FETCH_HEAD | awk -F '\t' '$2 !~ ENVIRON["EXCLUDED"]')"
# A release commit without '.eddy/tooling/' holds an empty tree, which fails
# the comparison.
source_tree="$({ git ls-tree -r "${GITHUB_SHA}:.eddy/tooling" 2>/dev/null || true; } | awk -F '\t' '$2 !~ ENVIRON["EXCLUDED"]')"
if [ "${released_tree}" != "${source_tree}" ]; then
  fail "Tooling ${tooling}, the newest release that '${constraint}' allows, does not hold '.eddy/tooling/' of ${RELEASE_VERSION}, apart from 'README.md' and the dependency manifests in 'assets/'. Release the tooling and raise the constraint first."
fi

tooling_dir="${RUNNER_TEMP}/tooling"
mkdir -p "${tooling_dir}"
if ! gh release download "${tooling}" --repo "${TOOLING_REPO}" --dir "${tooling_dir}" --pattern "eddy-tooling-${tooling}.tar.gz" --pattern "eddy-tooling-${tooling}.intoto.jsonl"; then
  fail "Tooling ${tooling} has no attested archive. Release the tooling with the 'Eddy - Mirror tooling' workflow and raise the constraint first."
fi
signer="${GITHUB_REPOSITORY}/.github/workflows/eddy-mirror-tooling.yml"
gh attestation verify "${tooling_dir}/eddy-tooling-${tooling}.tar.gz" --bundle "${tooling_dir}/eddy-tooling-${tooling}.intoto.jsonl" --repo "${GITHUB_REPOSITORY}" --signer-workflow "${signer}" --source-ref refs/heads/main
echo "Tooling ${tooling} holds '.eddy/tooling/' of ${RELEASE_VERSION} and passes its provenance check."
