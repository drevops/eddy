#!/usr/bin/env bats
##
# Tests for create-tooling-release.sh.

load _helper.bash

setup() {
  _helper_setup

  # The upload passes '.release/*', whose order follows the collation.
  export LC_ALL=C

  export GH_REPO='drevops/eddy-tooling'
  export MIRROR_REPO='drevops/eddy-tooling'
  export RELEASE_VERSION='1.3.0'
  export MIRROR_SHA="$(printf 'a1%.0s' {1..20})"
  export GITHUB_SHA="$(printf 'b2%.0s' {1..20})"
  export GITHUB_RUN_ID='987654'

  fixture_release_assets

  mock_gh="$(mock_command gh)"
}

# Write the assets of RELEASE_VERSION to '.release/'.
fixture_release_assets() {
  rm -rf .release
  mkdir .release
  printf 'archive\n' >".release/eddy-tooling-${RELEASE_VERSION}.tar.gz"
  printf '{}\n' >".release/eddy-tooling-${RELEASE_VERSION}.intoto.jsonl"
  (cd .release && sha256sum "eddy-tooling-${RELEASE_VERSION}.tar.gz" >SHA256SUMS)
}

# Answer 'gh release view' of the state: 'none', 'draft', 'published', or
# 'error' for a failure other than a missing release.
mock_state() {
  local spec="$(mock_spec_add "${mock_gh}")"

  mock_spec_arg "${spec}" 1 equals 'release'
  mock_spec_arg "${spec}" 2 equals 'view'
  mock_spec_arg "${spec}" 3 equals "${RELEASE_VERSION}"
  mock_spec_arg "${spec}" 5 equals 'isDraft'

  case "${1}" in
    none)
      mock_spec_set_side_effect "${spec}" "echo 'release not found' >&2"
      mock_spec_set_status "${spec}" 1
      ;;
    error)
      mock_spec_set_side_effect "${spec}" "echo 'HTTP 502: Bad Gateway' >&2"
      mock_spec_set_status "${spec}" 1
      ;;
    *)
      mock_spec_set_output "${spec}" "${1}"
      ;;
  esac
}

# Answer 'gh release view' of the target of the draft.
mock_target() {
  local spec="$(mock_spec_add "${mock_gh}")"

  mock_spec_arg "${spec}" 1 equals 'release'
  mock_spec_arg "${spec}" 2 equals 'view'
  mock_spec_arg "${spec}" 5 equals 'targetCommitish'
  mock_spec_set_output "${spec}" "${1}"
}

# Answer 'gh release list' with the tags passed, 1 per line, or fail it when
# the first argument is '--fail'.
mock_published() {
  local spec="$(mock_spec_add "${mock_gh}")"

  mock_spec_arg "${spec}" 1 equals 'release'
  mock_spec_arg "${spec}" 2 equals 'list'

  if [ "${1:-}" = '--fail' ]; then
    mock_spec_set_status "${spec}" 1
    return
  fi

  if [ "$#" -gt 0 ]; then
    mock_spec_set_output "${spec}" "$(printf '%s\n' "$@")"
  fi
}

# Answer 'gh release download' of 'SHA256SUMS' with the content passed, or
# fail it when the content is empty.
mock_download() {
  local spec="$(mock_spec_add "${mock_gh}")"

  mock_spec_arg "${spec}" 1 equals 'release'
  mock_spec_arg "${spec}" 2 equals 'download'
  mock_spec_arg "${spec}" 3 equals "${RELEASE_VERSION}"
  mock_spec_arg "${spec}" 7 equals 'SHA256SUMS'

  case "${1}" in
    '')
      mock_spec_set_status "${spec}" 1
      mock_spec_set_side_effect "${spec}" "echo 'no assets match the file pattern' >&2"
      return
      ;;
    no-assets)
      mock_spec_set_status "${spec}" 1
      mock_spec_set_side_effect "${spec}" "echo 'no assets to download' >&2"
      return
      ;;
    error)
      mock_spec_set_status "${spec}" 1
      mock_spec_set_side_effect "${spec}" "echo 'HTTP 502: Bad Gateway' >&2"
      return
      ;;
  esac

  printf '%s' "${1}" >"${BATS_TEST_TMPDIR}/published-SHA256SUMS"
  mock_spec_set_side_effect "${spec}" 'cp "${BATS_TEST_TMPDIR}/published-SHA256SUMS" "${5}/SHA256SUMS"'
}

# Answer each 'gh release' subcommand passed.
mock_writes() {
  local command spec

  for command in "$@"; do
    spec="$(mock_spec_add "${mock_gh}")"
    mock_spec_arg "${spec}" 1 equals 'release'
    mock_spec_arg "${spec}" 2 equals "${command}"
  done
}

# Print the calls of a new release, with the publish flags passed.
expected_calls() {
  local view="gh 'release' 'view' '${RELEASE_VERSION}' '--json' 'isDraft' '--jq' 'if .isDraft then \"draft\" else \"published\" end'"
  local list="gh 'release' 'list' '--exclude-drafts' '--exclude-pre-releases' '--limit' '1000' '--json' 'tagName' '--jq' '.[].tagName'"
  local create="gh 'release' 'create' '${RELEASE_VERSION}' '--draft' '--title' '${RELEASE_VERSION}' '--target' '${MIRROR_SHA}' '--notes-file' '${RUNNER_TEMP}/notes.md'"
  local upload="gh 'release' 'upload' '${RELEASE_VERSION}' '.release/SHA256SUMS' '.release/eddy-tooling-${RELEASE_VERSION}.intoto.jsonl' '.release/eddy-tooling-${RELEASE_VERSION}.tar.gz' '--clobber'"
  local edit="gh 'release' 'edit' '${RELEASE_VERSION}' '--draft=false' '--prerelease=${1}' '--latest=${2}'"

  printf '%s\n' "${view}" "${list}" "${create}" "${upload}" "${edit}"
}

@test "Creates, uploads and publishes the first release" {
  mock_state none
  mock_published
  mock_writes create upload edit

  run "${CI_DIR}/create-tooling-release.sh"

  assert_success
  local calls=()
  mapfile -t calls < <(expected_calls false true)
  mock_assert_calls "${calls[@]}"
}

@test "Writes default notes without a changelog link for the first release" {
  mock_state none
  mock_published
  mock_writes create upload edit

  run "${CI_DIR}/create-tooling-release.sh"

  assert_success
  assert_equal "Released from [drevops/eddy@b2b2b2b](https://github.com/drevops/eddy/commit/${GITHUB_SHA}) by the [Eddy - Mirror tooling](https://github.com/drevops/eddy/actions/runs/987654) workflow.

[Tooling changes](https://github.com/drevops/eddy/commits/${GITHUB_SHA}/.eddy/tooling) in \`drevops/eddy\`.

Check the provenance of the archive:

\`\`\`bash
gh attestation verify eddy-tooling-1.3.0.tar.gz --bundle eddy-tooling-1.3.0.intoto.jsonl --repo drevops/eddy --signer-workflow drevops/eddy/.github/workflows/eddy-mirror-tooling.yml --source-ref refs/heads/main
\`\`\`

<!-- release-tooling:default-notes -->" "$(cat "${RUNNER_TEMP}/notes.md")"
}

@test "Links the changes since the highest published release in the default notes" {
  export RELEASE_VERSION='1.11.0'
  fixture_release_assets
  mock_state none
  mock_published 1.2.0 1.10.0 1.9.1
  mock_writes create upload edit

  run "${CI_DIR}/create-tooling-release.sh"

  assert_success
  assert_equal "Released from [drevops/eddy@b2b2b2b](https://github.com/drevops/eddy/commit/${GITHUB_SHA}) by the [Eddy - Mirror tooling](https://github.com/drevops/eddy/actions/runs/987654) workflow.

[Tooling changes](https://github.com/drevops/eddy/commits/${GITHUB_SHA}/.eddy/tooling) in \`drevops/eddy\`.

Check the provenance of the archive:

\`\`\`bash
gh attestation verify eddy-tooling-1.11.0.tar.gz --bundle eddy-tooling-1.11.0.intoto.jsonl --repo drevops/eddy --signer-workflow drevops/eddy/.github/workflows/eddy-mirror-tooling.yml --source-ref refs/heads/main
\`\`\`

**Full Changelog**: https://github.com/drevops/eddy-tooling/compare/1.10.0...1.11.0

<!-- release-tooling:default-notes -->" "$(cat "${RUNNER_TEMP}/notes.md")"
}

@test "Publishes a pre-release without making it the latest release" {
  export RELEASE_VERSION='1.3.0-rc.1'
  fixture_release_assets
  mock_state none
  mock_published 1.2.0
  mock_writes create upload edit

  run "${CI_DIR}/create-tooling-release.sh"

  assert_success
  local calls=()
  mapfile -t calls < <(expected_calls true false)
  mock_assert_calls "${calls[@]}"
  assert_file_contains "${RUNNER_TEMP}/notes.md" '**Full Changelog**: https://github.com/drevops/eddy-tooling/compare/1.2.0...1.3.0-rc.1'
}

@test "Uploads to and publishes a draft that targets the mirror commit" {
  mock_state draft
  mock_target "${MIRROR_SHA}"
  mock_published 1.2.0
  mock_writes upload edit

  run "${CI_DIR}/create-tooling-release.sh"

  assert_success
  assert_equal 5 "$(mock_get_call_num "${mock_gh}")"
  assert_file_not_exists "${RUNNER_TEMP}/notes.md"
  assert_equal "release upload 1.3.0 .release/SHA256SUMS .release/eddy-tooling-1.3.0.intoto.jsonl .release/eddy-tooling-1.3.0.tar.gz --clobber" "$(mock_get_call_args "${mock_gh}" 4)"
  assert_equal "release edit 1.3.0 --draft=false --prerelease=false --latest=true" "$(mock_get_call_args "${mock_gh}" 5)"
}

@test "Fails for a draft that targets another commit" {
  mock_state draft
  mock_target 'c3c3c3c'

  run "${CI_DIR}/create-tooling-release.sh"

  assert_failure
  assert_output_contains "::error::The draft of '1.3.0' targets 'c3c3c3c', not ${MIRROR_SHA}. Delete the draft, then run this workflow again."
  assert_equal 2 "$(mock_get_call_num "${mock_gh}")"
}

@test "Passes for a release published with the same assets" {
  mock_state published
  mock_download "$(cat .release/SHA256SUMS)"$'\n'

  run "${CI_DIR}/create-tooling-release.sh"

  assert_success
  assert_output_contains "Release '1.3.0' is already published with these assets."
  assert_equal 2 "$(mock_get_call_num "${mock_gh}")"
  assert_equal "release download 1.3.0 --dir ${RUNNER_TEMP}/published --pattern SHA256SUMS" "$(mock_get_call_args "${mock_gh}" 2)"
}

@test "Fails for a release published with other assets" {
  mock_state published
  mock_download "$(printf 'c3%.0s' {1..32})  eddy-tooling-1.3.0.tar.gz"

  run "${CI_DIR}/create-tooling-release.sh"

  assert_failure
  assert_output_contains "::error::Release '1.3.0' is published without these assets, and an immutable release takes no new assets. Release a new version."
  assert_equal 2 "$(mock_get_call_num "${mock_gh}")"
}

@test "Fails for a release published without checksums" {
  mock_state published
  mock_download ''

  run "${CI_DIR}/create-tooling-release.sh"

  assert_failure
  assert_output_contains "::error::Release '1.3.0' is published without these assets, and an immutable release takes no new assets. Release a new version."
}

@test "Fails for a release published without any asset" {
  mock_state published
  mock_download no-assets

  run "${CI_DIR}/create-tooling-release.sh"

  assert_failure
  assert_output_contains "::error::Release '1.3.0' is published without these assets, and an immutable release takes no new assets. Release a new version."
}

@test "Fails with a download error when the published checksums can't be downloaded" {
  mock_state published
  mock_download error

  run "${CI_DIR}/create-tooling-release.sh"

  assert_failure
  assert_output_contains "::error::Could not download the checksums of the published release '1.3.0'. Re-run the job."
  assert_output_not_contains 'is published without these assets'
}

@test "Fails when the release can't be read" {
  mock_state error

  run "${CI_DIR}/create-tooling-release.sh"

  assert_failure
  assert_output_contains 'HTTP 502: Bad Gateway'
  assert_output_contains "::error::Could not read release '1.3.0'."
  assert_equal 1 "$(mock_get_call_num "${mock_gh}")"
}

@test "Fails when the releases can't be listed" {
  mock_state none
  mock_published --fail

  run "${CI_DIR}/create-tooling-release.sh"

  assert_failure
  assert_output_contains '::error::Could not list the releases of drevops/eddy-tooling.'
  assert_equal 2 "$(mock_get_call_num "${mock_gh}")"
}

@test "Fails for a version that is released" {
  mock_state none
  mock_published 1.2.0 1.3.0

  run "${CI_DIR}/create-tooling-release.sh"

  assert_failure
  assert_output_contains "::error::'1.3.0' is already released. Release a higher version."
}

@test "Fails for a pre-release of a version that is released" {
  export RELEASE_VERSION='1.3.0-rc.2'
  fixture_release_assets
  mock_state none
  mock_published 1.3.0

  run "${CI_DIR}/create-tooling-release.sh"

  assert_failure
  assert_output_contains "::error::'1.3.0' is already released. Release a higher version."
}

@test "Fails for a version lower than a published release" {
  mock_state draft
  mock_target "${MIRROR_SHA}"
  mock_published 1.2.0 1.10.0

  run "${CI_DIR}/create-tooling-release.sh"

  assert_failure
  assert_output_contains "::error::'1.3.0' is lower than the published release '1.10.0'. Release a higher version."
  assert_equal 3 "$(mock_get_call_num "${mock_gh}")"
}
