#!/usr/bin/env bats
##
# Tests for recheck-devcontainer-version.sh.

load _helper.bash

setup() {
  _helper_setup
  export IMAGE='ghcr.io/drevops/eddy-devcontainer-php8.3'
  export LATEST='true'
  export RELEASE_VERSION='5.5.0'

  mock_gh="$(mock_command gh)"
  mock_curl="$(mock_command curl)"
}

# Answer 'gh release list' with the published releases passed, 1 per line.
mock_published() {
  local spec="$(mock_spec_add "${mock_gh}")"

  mock_spec_arg "${spec}" 1 equals 'release'
  mock_spec_arg "${spec}" 2 equals 'list'
  mock_spec_set_output "${spec}" "$(printf '%s\n' "$@")"
}

# Answer the token request of GitHub Container Registry, then its tag list
# with the tags passed, which only the token authorizes.
mock_registry() {
  local spec
  local tags

  spec="$(mock_spec_add "${mock_curl}")"
  mock_spec_arg "${spec}" '*' equals 'https://ghcr.io/token?scope=repository:drevops/eddy-devcontainer-php8.3:pull'
  mock_spec_set_output "${spec}" '{"token":"registry-token"}'

  tags="$(printf '"%s",' "$@")"
  spec="$(mock_spec_add "${mock_curl}")"
  mock_spec_arg "${spec}" '*' equals 'Authorization: Bearer registry-token'
  mock_spec_arg "${spec}" '*' equals 'https://ghcr.io/v2/drevops/eddy-devcontainer-php8.3/tags/list?n=10000'
  mock_spec_set_output "${spec}" "{\"name\":\"drevops/eddy-devcontainer-php8.3\",\"tags\":[${tags%,}]}"
}

@test "Keeps 'latest' when the version is the highest in the registry" {
  mock_published 5.3.0 5.4.0
  mock_registry canary latest 5.3.0 5.4.0 5.6.0-rc.1 sha256-abc

  run "${CI_DIR}/recheck-devcontainer-version.sh"

  assert_success
  assert_output_not_contains '::notice::'
  assert_equal 'latest=true' "$(cat "${GITHUB_OUTPUT}")"
  mock_assert_calls \
    "gh 'release' 'list' '--repo' 'drevops/eddy' '--exclude-drafts' '--limit' '1000' '--json' 'tagName' '--jq' '.[].tagName'" \
    "curl '-fsS' '--retry' '3' 'https://ghcr.io/token?scope=repository:drevops/eddy-devcontainer-php8.3:pull'" \
    "curl '-fsS' '--retry' '3' '-H' 'Authorization: Bearer registry-token' 'https://ghcr.io/v2/drevops/eddy-devcontainer-php8.3/tags/list?n=10000'"
}

@test "Keeps 'latest' when the registry holds no tags" {
  mock_published 5.4.0
  local spec="$(mock_spec_add "${mock_curl}")"
  mock_spec_arg "${spec}" '*' contains '/token?'
  mock_spec_set_output "${spec}" '{"token":"registry-token"}'
  spec="$(mock_spec_add "${mock_curl}")"
  mock_spec_arg "${spec}" '*' contains '/tags/list'
  mock_spec_set_output "${spec}" '{"name":"drevops/eddy-devcontainer-php8.3","tags":null}'

  run "${CI_DIR}/recheck-devcontainer-version.sh"

  assert_success
  assert_equal 'latest=true' "$(cat "${GITHUB_OUTPUT}")"
}

@test "Leaves 'latest' on a newer image released while the run waited" {
  mock_published 5.4.0
  mock_registry canary latest 5.4.0 5.6.0

  run "${CI_DIR}/recheck-devcontainer-version.sh"

  assert_success
  assert_output_contains "::notice::ghcr.io/drevops/eddy-devcontainer-php8.3:5.6.0 is newer than 5.5.0, so 'latest' stays on it."
  assert_equal 'latest=false' "$(cat "${GITHUB_OUTPUT}")"
}

@test "Reads no registry when the version doesn't take 'latest'" {
  export LATEST='false'
  mock_published 5.4.0

  run "${CI_DIR}/recheck-devcontainer-version.sh"

  assert_success
  assert_equal 'latest=false' "$(cat "${GITHUB_OUTPUT}")"
  mock_assert_not_called curl
}

@test "Fails when the releases can't be listed" {
  local spec="$(mock_spec_add "${mock_gh}")"
  mock_spec_arg "${spec}" 1 equals 'release'
  mock_spec_set_status "${spec}" 1

  run "${CI_DIR}/recheck-devcontainer-version.sh"

  assert_failure
  assert_output_contains '::error::Could not list the releases of drevops/eddy.'
  assert_equal '' "$(cat "${GITHUB_OUTPUT}")"
  mock_assert_not_called curl
}

@test "Fails for a version published while the run waited" {
  mock_published 5.4.0 5.5.0

  run "${CI_DIR}/recheck-devcontainer-version.sh"

  assert_failure
  assert_output_contains "::error::Eddy 5.5.0 was published while this run waited, so its images can't change. Release a new version."
  assert_equal '' "$(cat "${GITHUB_OUTPUT}")"
  mock_assert_not_called curl
}

@test "Fails when the registry token can't be read" {
  mock_published 5.4.0
  local spec="$(mock_spec_add "${mock_curl}")"
  mock_spec_arg "${spec}" '*' contains '/token?'
  mock_spec_set_status "${spec}" 22

  run "${CI_DIR}/recheck-devcontainer-version.sh"

  assert_failure
  assert_equal '' "$(cat "${GITHUB_OUTPUT}")"
}

@test "Fails when the registry tags can't be read" {
  mock_published 5.4.0
  local spec="$(mock_spec_add "${mock_curl}")"
  mock_spec_arg "${spec}" '*' contains '/token?'
  mock_spec_set_output "${spec}" '{"token":"registry-token"}'
  spec="$(mock_spec_add "${mock_curl}")"
  mock_spec_arg "${spec}" '*' contains '/tags/list'
  mock_spec_set_status "${spec}" 22

  run "${CI_DIR}/recheck-devcontainer-version.sh"

  assert_failure
  assert_equal '' "$(cat "${GITHUB_OUTPUT}")"
}
