#!/usr/bin/env bash
##
# Push a directory to the branch of the same name in the tooling mirror, as 1
# commit with the subject of the source commit.
#
# Environment: APP_SLUG, BRANCH, GH_TOKEN, GITHUB_OUTPUT, MIRROR_REPO,
# MIRROR_URL, REPO_SRC, RUNNER_TEMP, SHA, SOURCE_DIR.
# Output: 'sha' in GITHUB_OUTPUT, the SHA of the mirror commit.

set -euo pipefail

work_dir="${RUNNER_TEMP}/eddy-tooling"
subject="$(git log -1 --pretty=%s "${SHA}")"

# The header keeps the token out of the remote URL that git stores.
auth="AUTHORIZATION: basic $(printf 'x-access-token:%s' "${GH_TOKEN}" | base64 -w 0)"
git_auth() {
  git -c "http.https://github.com/.extraheader=${auth}" "$@"
}

# A branch the mirror does not have yet starts without history. 'ls-remote'
# exits with 2 only for a missing branch, so any other failure stops here. A
# short pattern also matches a longer branch that ends with it, so the lookup
# names the full ref.
branch_exists=0
git_auth ls-remote --quiet --exit-code "${MIRROR_URL}" "refs/heads/${BRANCH}" >/dev/null || branch_exists=$?

case "${branch_exists}" in
  0)
    git_auth clone --quiet --branch "${BRANCH}" --single-branch "${MIRROR_URL}" "${work_dir}"
    ;;
  2)
    git_auth clone --quiet "${MIRROR_URL}" "${work_dir}"
    git -C "${work_dir}" checkout --quiet --orphan "${BRANCH}"
    ;;
  *)
    echo "::error::Could not read the branches of ${MIRROR_REPO}."
    exit 1
    ;;
esac

find "${work_dir}" -mindepth 1 -maxdepth 1 -not -name '.git' -exec rm -rf {} +
cp -R "${SOURCE_DIR}/." "${work_dir}/"

bot_id="$(gh api "users/${APP_SLUG}[bot]" --jq .id)"
git -C "${work_dir}" config user.name "${APP_SLUG}[bot]"
git -C "${work_dir}" config user.email "${bot_id}+${APP_SLUG}[bot]@users.noreply.github.com"
git -C "${work_dir}" add --all
git -C "${work_dir}" commit --quiet --allow-empty --message "${subject}" --message "Source: ${REPO_SRC}@${SHA}"
git_auth -C "${work_dir}" push --quiet origin "${BRANCH}"

mirror_sha="$(git -C "${work_dir}" rev-parse HEAD)"
echo "sha=${mirror_sha}" >>"${GITHUB_OUTPUT}"
echo "Mirrored ${REPO_SRC}@${SHA} to ${MIRROR_REPO} ${BRANCH} as ${mirror_sha}."
