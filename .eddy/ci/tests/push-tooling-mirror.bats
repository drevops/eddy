#!/usr/bin/env bats
##
# Tests for push-tooling-mirror.sh.

load _helper.bash

setup() {
  _helper_setup

  # Keep the user's git configuration, such as commit signing, out of the
  # repositories that the script creates.
  export GIT_CONFIG_GLOBAL="${BATS_TEST_TMPDIR}/gitconfig"
  export GIT_CONFIG_NOSYSTEM=1
  touch "${GIT_CONFIG_GLOBAL}"

  fixture_git_repo "${WORK_DIR}" '.eddy/tooling/composer.json={"name": "drevops/eddy-tooling"}' '.eddy/tooling/src/eddy-info=info' '.eddy/tooling/.gitattributes=* text=auto' 'README.md=Eddy' >/dev/null
  git commit --quiet --allow-empty --message 'Added a command.' --message 'Body of the source commit.'

  export SHA="$(git rev-parse HEAD)"
  export SOURCE_DIR="${WORK_DIR}/.eddy/tooling"
  export REPO_SRC='drevops/eddy'
  export APP_SLUG='drevops-eddy-publisher'
  export GH_TOKEN='ghs_secret'
  export MIRROR_REPO='drevops/eddy-tooling'
  export MIRROR_URL='https://github.com/drevops/eddy-tooling.git'
  export BRANCH='feature/eddy-tooling-cache'

  ORIGIN_DIR="${BATS_TEST_TMPDIR}/origin.git"
  REAL_GIT="$(command -v git)"
  export ORIGIN_DIR REAL_GIT

  HEADER='http.https://github.com/.extraheader=AUTHORIZATION: basic eC1hY2Nlc3MtdG9rZW46Z2hzX3NlY3JldA=='
  MIRROR_DIR="${RUNNER_TEMP}/eddy-tooling"
}

# Create the mirror as a bare repository with 'main', and with BRANCH when
# the first argument is 'with-branch'.
fixture_mirror() {
  local src="${BATS_TEST_TMPDIR}/origin-src"

  fixture_git_repo "${src}" 'composer.json={"name": "old"}' 'src/eddy-removed=removed' >/dev/null
  if [ "${1:-}" = 'with-branch' ]; then
    git -C "${src}" checkout --quiet -b "${BRANCH}"
    fixture_git_commit "${src}" 'src/eddy-branch=branch' >/dev/null
    git -C "${src}" checkout --quiet main
  fi

  git clone --quiet --bare "${src}" "${ORIGIN_DIR}"
}

# Mock git, forwarding the local calls, and gh. The fixtures come first, so
# the call log holds only the calls of the script.
mock_remotes() {
  mock_git="$(mock_command git)"
  mock_set_forward "${mock_git}"

  mock_gh="$(mock_command gh)"
  local spec="$(mock_spec_add "${mock_gh}")"
  mock_spec_arg "${spec}" 1 equals 'api'
  mock_spec_arg "${spec}" 2 equals 'users/drevops-eddy-publisher[bot]'
  mock_spec_arg "${spec}" 3 equals '--jq'
  mock_spec_arg "${spec}" 4 equals '.id'
  mock_spec_set_output "${spec}" '12345'
}

# Answer the lookup of BRANCH in the mirror with a status: 0 when the branch
# exists, 2 when it doesn't, and any other value for a failed lookup.
mock_ls_remote() {
  local spec="$(mock_spec_add "${mock_git}")"

  mock_spec_count "${spec}" 8
  mock_spec_arg "${spec}" 1 equals '-c'
  mock_spec_arg "${spec}" 2 equals "${HEADER}"
  mock_spec_arg "${spec}" 3 equals 'ls-remote'
  mock_spec_arg "${spec}" 4 equals '--quiet'
  mock_spec_arg "${spec}" 5 equals '--exit-code'
  mock_spec_arg "${spec}" 6 equals '--heads'
  mock_spec_arg "${spec}" 7 equals "${MIRROR_URL}"
  mock_spec_arg "${spec}" 8 equals "${BRANCH}"
  mock_spec_set_status "${spec}" "${1}"
}

# Answer the clone of BRANCH. The clone comes from ORIGIN_DIR and keeps
# MIRROR_URL as its remote, as a clone of the mirror does.
mock_clone_branch() {
  local spec="$(mock_spec_add "${mock_git}")"

  mock_spec_arg "${spec}" 1 equals '-c'
  mock_spec_arg "${spec}" 2 equals "${HEADER}"
  mock_spec_arg "${spec}" 3 equals 'clone'
  mock_spec_arg "${spec}" 4 equals '--quiet'
  mock_spec_arg "${spec}" 5 equals '--branch'
  mock_spec_arg "${spec}" 6 equals "${BRANCH}"
  mock_spec_arg "${spec}" 7 equals '--single-branch'
  mock_spec_arg "${spec}" 8 equals "${MIRROR_URL}"
  mock_spec_arg "${spec}" 9 equals "${MIRROR_DIR}"
  mock_spec_set_side_effect "${spec}" '"${REAL_GIT}" clone --quiet --branch "${6}" --single-branch "${ORIGIN_DIR}" "${9}" && "${REAL_GIT}" -C "${9}" remote set-url origin "${8}"'
}

# Answer the clone of the default branch of the mirror.
mock_clone_default() {
  local spec="$(mock_spec_add "${mock_git}")"

  mock_spec_count "${spec}" 6
  mock_spec_arg "${spec}" 1 equals '-c'
  mock_spec_arg "${spec}" 2 equals "${HEADER}"
  mock_spec_arg "${spec}" 3 equals 'clone'
  mock_spec_arg "${spec}" 4 equals '--quiet'
  mock_spec_arg "${spec}" 5 equals "${MIRROR_URL}"
  mock_spec_arg "${spec}" 6 equals "${MIRROR_DIR}"
  mock_spec_set_side_effect "${spec}" '"${REAL_GIT}" clone --quiet "${ORIGIN_DIR}" "${6}" && "${REAL_GIT}" -C "${6}" remote set-url origin "${5}"'
}

# Answer the push of BRANCH by pushing it to ORIGIN_DIR, or fail it with the
# status passed.
mock_push() {
  local spec="$(mock_spec_add "${mock_git}")"

  mock_spec_count "${spec}" 8
  mock_spec_arg "${spec}" 1 equals '-c'
  mock_spec_arg "${spec}" 2 equals "${HEADER}"
  mock_spec_arg "${spec}" 3 equals '-C'
  mock_spec_arg "${spec}" 4 equals "${MIRROR_DIR}"
  mock_spec_arg "${spec}" 5 equals 'push'
  mock_spec_arg "${spec}" 6 equals '--quiet'
  mock_spec_arg "${spec}" 7 equals 'origin'
  mock_spec_arg "${spec}" 8 equals "${BRANCH}"

  if [ "${1:-0}" != 0 ]; then
    mock_spec_set_status "${spec}" "${1}"
    return
  fi

  mock_spec_set_side_effect "${spec}" '"${REAL_GIT}" -C "${4}" push --quiet "${ORIGIN_DIR}" "${8}"'
}

@test "Adds a commit of the directory to an existing branch of the mirror" {
  fixture_mirror with-branch
  local parent="$(git -C "${ORIGIN_DIR}" rev-parse "${BRANCH}")"
  mock_remotes
  mock_ls_remote 0
  mock_clone_branch
  mock_push

  run "${CI_DIR}/push-tooling-mirror.sh"

  assert_success
  local mirror_sha="$(git -C "${ORIGIN_DIR}" rev-parse "${BRANCH}")"
  assert_output_contains "Mirrored drevops/eddy@${SHA} to drevops/eddy-tooling feature/eddy-tooling-cache as ${mirror_sha}."
  assert_file_contains "${GITHUB_OUTPUT}" "sha=${mirror_sha}"
  assert_equal "${parent}" "$(git -C "${ORIGIN_DIR}" rev-parse "${BRANCH}^")"

  run git -C "${ORIGIN_DIR}" ls-tree -r --name-only "${BRANCH}"
  assert_output '.gitattributes
composer.json
src/eddy-info'

  assert_equal "$(git rev-parse "${SHA}:.eddy/tooling")" "$(git -C "${ORIGIN_DIR}" rev-parse "${BRANCH}^{tree}")"
}

@test "Starts a branch that the mirror does not have without history" {
  fixture_mirror
  local main_sha="$(git -C "${ORIGIN_DIR}" rev-parse main)"
  mock_remotes
  mock_ls_remote 2
  mock_clone_default
  mock_push

  run "${CI_DIR}/push-tooling-mirror.sh"

  assert_success
  local mirror_sha="$(git -C "${ORIGIN_DIR}" rev-parse "${BRANCH}")"
  assert_file_contains "${GITHUB_OUTPUT}" "sha=${mirror_sha}"
  assert_equal 1 "$(git -C "${ORIGIN_DIR}" rev-list --count "${BRANCH}")"
  assert_equal "${main_sha}" "$(git -C "${ORIGIN_DIR}" rev-parse main)"
  assert_equal "$(git rev-parse "${SHA}:.eddy/tooling")" "$(git -C "${ORIGIN_DIR}" rev-parse "${BRANCH}^{tree}")"
}

@test "Fails without starting a branch when the branches of the mirror can't be read" {
  fixture_mirror with-branch
  local parent="$(git -C "${ORIGIN_DIR}" rev-parse "${BRANCH}")"
  mock_git="$(mock_command git)"
  mock_set_forward "${mock_git}"
  mock_ls_remote 128

  run "${CI_DIR}/push-tooling-mirror.sh"

  assert_failure
  assert_output_contains '::error::Could not read the branches of drevops/eddy-tooling.'
  assert_dir_not_exists "${MIRROR_DIR}"
  assert_equal "${parent}" "$(git -C "${ORIGIN_DIR}" rev-parse "${BRANCH}")"
}

@test "Takes the subject of the source commit and names the source" {
  fixture_mirror with-branch
  mock_remotes
  mock_ls_remote 0
  mock_clone_branch
  mock_push

  run "${CI_DIR}/push-tooling-mirror.sh"

  assert_success
  assert_equal "Added a command.

Source: drevops/eddy@${SHA}" "$(git -C "${ORIGIN_DIR}" log -1 --format=%B "${BRANCH}")"
}

@test "Commits as the bot user of the App" {
  fixture_mirror with-branch
  mock_remotes
  mock_ls_remote 0
  mock_clone_branch
  mock_push

  run "${CI_DIR}/push-tooling-mirror.sh"

  assert_success
  assert_equal 'drevops-eddy-publisher[bot] <12345+drevops-eddy-publisher[bot]@users.noreply.github.com>' "$(git -C "${ORIGIN_DIR}" log -1 --format='%an <%ae>' "${BRANCH}")"
  assert_equal 'drevops-eddy-publisher[bot] <12345+drevops-eddy-publisher[bot]@users.noreply.github.com>' "$(git -C "${ORIGIN_DIR}" log -1 --format='%cn <%ce>' "${BRANCH}")"
}

@test "Adds a commit when the directory is unchanged" {
  fixture_mirror with-branch
  mock_remotes
  mock_ls_remote 0
  mock_clone_branch
  mock_push

  run "${CI_DIR}/push-tooling-mirror.sh"
  assert_success
  local first="$(git -C "${ORIGIN_DIR}" rev-parse "${BRANCH}")"
  rm -rf "${MIRROR_DIR}"

  run "${CI_DIR}/push-tooling-mirror.sh"

  assert_success
  assert_equal "${first}" "$(git -C "${ORIGIN_DIR}" rev-parse "${BRANCH}^")"
}

@test "Passes the token in a header and never in the remote URL" {
  fixture_mirror with-branch
  mock_remotes
  mock_ls_remote 0
  mock_clone_branch
  mock_push

  run "${CI_DIR}/push-tooling-mirror.sh"

  assert_success
  assert_equal "${MIRROR_URL}" "$(git -C "${MIRROR_DIR}" remote get-url origin)"

  run git -C "${MIRROR_DIR}" config --list --local
  assert_output_not_contains 'extraheader'
  assert_output_not_contains 'ghs_secret'

  run mock_log_print
  assert_output_not_contains 'ghs_secret'
  assert_equal 3 "$(grep -c 'extraheader' <<<"${output}")"
}

@test "Fails without a commit SHA when the push fails" {
  fixture_mirror with-branch
  local parent="$(git -C "${ORIGIN_DIR}" rev-parse "${BRANCH}")"
  mock_remotes
  mock_ls_remote 0
  mock_clone_branch
  mock_push 1

  run "${CI_DIR}/push-tooling-mirror.sh"

  assert_failure
  assert_output_not_contains 'Mirrored'
  assert_file_not_contains "${GITHUB_OUTPUT}" 'sha='
  assert_equal "${parent}" "$(git -C "${ORIGIN_DIR}" rev-parse "${BRANCH}")"
}
