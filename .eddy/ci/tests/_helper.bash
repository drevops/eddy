# shellcheck shell=bash
##
# Loads bats-helpers and gives each test a clean GitHub Actions environment.
#
# shellcheck disable=SC2155

setup() {
  _helper_setup
}

# A test file that defines its own setup() calls this first.
_helper_setup() {
  export ROOT_DIR="$(cd "${BATS_TEST_DIRNAME}/../../.." && pwd)"
  export CI_DIR="${ROOT_DIR}/.eddy/ci"

  export BATS_LIB_PATH="${BATS_TEST_DIRNAME}/node_modules"
  bats_load_library bats-helpers

  mock_setup

  # A run inside GitHub Actions holds the variables of its own job, so every
  # one that a script reads starts unset.
  local name
  for name in $(compgen -e); do
    case "${name}" in
      GITHUB_* | RUNNER_* | INPUT_* | RELEASE_* | TOOLING_* | IMAGE* | MIRROR_* | GH_* | DEFAULT_BRANCH | PHP_VERSIONS | TAG | LATEST | DIGEST | ARCH | PHP | GPG_* | INSTALL_* | GROUP | EXCLUDE_GROUP | PROMPTY_* | AHOY_* | GOSS_* | DOCKER_METADATA_* | BUNDLE_PATH | APP_SLUG | SOURCE_DIR | BRANCH | SHA | REPO_SRC | PUSH_IMAGES)
        unset "${name}"
        ;;
    esac
  done

  export GITHUB_OUTPUT="${BATS_TEST_TMPDIR}/github/output"
  export GITHUB_ENV="${BATS_TEST_TMPDIR}/github/env"
  export GITHUB_PATH="${BATS_TEST_TMPDIR}/github/path"
  export GITHUB_STEP_SUMMARY="${BATS_TEST_TMPDIR}/github/summary"
  export RUNNER_TEMP="${BATS_TEST_TMPDIR}/runner-temp"
  mkdir -p "${BATS_TEST_TMPDIR}/github" "${RUNNER_TEMP}"
  touch "${GITHUB_OUTPUT}" "${GITHUB_ENV}" "${GITHUB_PATH}" "${GITHUB_STEP_SUMMARY}"

  export GITHUB_REPOSITORY='drevops/eddy'
  export GITHUB_SERVER_URL='https://github.com'

  export WORK_DIR="${BATS_TEST_TMPDIR}/work"
  mkdir -p "${WORK_DIR}"
  cd "${WORK_DIR}" || exit 1
}

teardown() {
  mock_verify
}

# Create a git repository with 1 commit and print its SHA.
#
# The files of the commit come from the arguments, as 'path=content' pairs.
fixture_git_repo() {
  local dir="${1}"
  shift

  mkdir -p "${dir}"
  git -C "${dir}" init --quiet --initial-branch=main
  git -C "${dir}" config user.name 'Test'
  git -C "${dir}" config user.email 'test@example.com'
  git -C "${dir}" config commit.gpgsign false
  git -C "${dir}" config tag.gpgsign false

  fixture_git_commit "${dir}" "$@"
}

# Add a commit to a repository and print its SHA.
fixture_git_commit() {
  local dir="${1}"
  shift
  local pair

  for pair in "$@"; do
    mkdir -p "$(dirname "${dir}/${pair%%=*}")"
    printf '%s\n' "${pair#*=}" >"${dir}/${pair%%=*}"
  done

  git -C "${dir}" add --all
  git -C "${dir}" commit --quiet --allow-empty --message 'Commit'
  git -C "${dir}" rev-parse HEAD
}

# Write a '.devcontainer/devcontainer.json' that names an image reference,
# such as 'eddy-devcontainer-php8.3:5.4.0'.
fixture_devcontainer() {
  mkdir -p .devcontainer
  printf '{\n  "image": "ghcr.io/drevops/%s"\n}\n' "${1}" >.devcontainer/devcontainer.json
}
