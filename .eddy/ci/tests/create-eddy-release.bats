#!/usr/bin/env bats
##
# Tests for create-eddy-release.sh.

load _helper.bash

setup() {
  _helper_setup
  export GH_TOKEN='token'
  export GH_REPO='drevops/eddy'
  export TAG='5.4.0'
  export GITHUB_SHA='1111111111111111111111111111111111111111'

  mkdir -p .release
  printf '<?php // installer\n' >.release/install.php
  printf 'archive\n' >.release/eddy-5.4.0.tar.gz

  mock_gh="$(mock_command gh)"
}

# Answer call <index> of gh with an output and an exit status.
respond() {
  mock_set_output "${mock_gh}" "${2:-}" "${1}"
  mock_set_status "${mock_gh}" "${3:-0}" "${1}"
}

# Answer call <index> of gh with the assets of the draft: the ones in
# '.release/', and any line passed.
respond_assets() {
  respond "${1}" "$(cd .release && sha256sum -- * | awk '{ print $2 " sha256:" $1 }')${2:+$'\n'${2}}"
}

# Answer call <index> of gh with the release state of the tag: 'draft',
# 'published', 'none' or an error.
respond_state() {
  case "${2}" in
    none)
      mock_set_status "${mock_gh}" 1 "${1}"
      mock_set_side_effect "${mock_gh}" "echo 'release not found' >&2" "${1}"
      ;;
    error)
      mock_set_status "${mock_gh}" 1 "${1}"
      mock_set_side_effect "${mock_gh}" "echo 'HTTP 502: Bad Gateway' >&2" "${1}"
      ;;
    *)
      respond "${1}" "${2}"
      ;;
  esac
}

# Answer call <index> of gh with the 404 of a tag that does not exist.
respond_missing_tag() {
  mock_set_status "${mock_gh}" 1 "${1}"
  mock_set_side_effect "${mock_gh}" "echo 'gh: Not Found (HTTP 404)' >&2" "${1}"
}

# Answer call <index> of gh with the download of the published installer,
# holding the content passed.
respond_published_installer() {
  export PUBLISHED_INSTALLER="${2}"
  mock_set_side_effect "${mock_gh}" 'printf "%s\n" "${PUBLISHED_INSTALLER}" >"${5}/install.php"' "${1}"
}

@test "Adopts the untagged draft, publishes it and marks it latest" {
  respond 1 "${GITHUB_SHA}"
  respond_state 2 none
  respond 3 $'5.3.1\n5.5.0'
  respond 4 '' 0
  respond_missing_tag 5
  respond 6 $'## Changes\n\n**Full Changelog**: https://github.com/drevops/eddy/compare/5.3.1...5.5.0'
  # The draft takes the fixed notes together with the tag.
  mock_set_side_effect "${mock_gh}" 'cp "${9}" "${BATS_TEST_TMPDIR}/retag-notes.md"' 7
  respond 8 $'5.3.1\nv5.3.0\nnightly'
  respond 9
  respond 10 $'## Changes\n\n**Full Changelog**: https://github.com/drevops/eddy/compare/5.3.1...5.4.0'
  respond 11 "${GITHUB_SHA}"
  respond_assets 12
  respond 13

  run "${CI_DIR}/create-eddy-release.sh"

  assert_success
  mock_assert_calls \
    "gh 'api' 'repos/drevops/eddy/commits/5.4.0' '--jq' '.sha'" \
    "gh 'release' 'view' '5.4.0' '--json' 'isDraft' '--jq' 'if .isDraft then \"draft\" else \"published\" end'" \
    "gh 'release' 'list' '--json' 'tagName,isDraft' '--jq' '.[] | select(.isDraft) | .tagName'" \
    "gh 'api' 'repos/drevops/eddy/git/ref/tags/5.3.1'" \
    "gh 'api' 'repos/drevops/eddy/git/ref/tags/5.5.0'" \
    "gh 'release' 'view' '5.5.0' '--json' 'body' '--jq' '.body'" \
    "gh 'release' 'edit' '5.5.0' '--tag' '5.4.0' '--title' '5.4.0' '--notes-file' '${RUNNER_TEMP}/notes.md'" \
    "gh 'release' 'list' '--exclude-drafts' '--exclude-pre-releases' '--limit' '1000' '--json' 'tagName' '--jq' '.[].tagName'" \
    "gh 'release' 'upload' '5.4.0' '.release/eddy-5.4.0.tar.gz' '.release/install.php' '--clobber'" \
    "gh 'release' 'view' '5.4.0' '--json' 'body' '--jq' '.body'" \
    "gh 'api' 'repos/drevops/eddy/commits/5.4.0' '--jq' '.sha'" \
    "gh 'release' 'view' '5.4.0' '--json' 'assets' '--jq' '.assets[] | .name + \" \" + .digest'" \
    "gh 'release' 'edit' '5.4.0' '--notes-file' '${RUNNER_TEMP}/notes.md' '--draft=false' '--prerelease=false' '--latest=true' '--verify-tag'"
  assert_file_contains "${BATS_TEST_TMPDIR}/retag-notes.md" 'compare/5.3.1...5.4.0'
  assert_file_not_contains "${BATS_TEST_TMPDIR}/retag-notes.md" '...5.5.0'
  assert_file_contains "${RUNNER_TEMP}/notes.md" 'compare/5.3.1...5.4.0'
}

@test "Fails without retagging a draft when its tag can't be read" {
  respond 1 "${GITHUB_SHA}"
  respond_state 2 none
  respond 3 '5.5.0'
  mock_set_status "${mock_gh}" 1 4
  mock_set_side_effect "${mock_gh}" "echo 'HTTP 502: Bad Gateway' >&2" 4

  run "${CI_DIR}/create-eddy-release.sh"

  assert_failure
  assert_output_contains "::error::Could not read tag '5.5.0'."
  assert_equal 4 "$(mock_get_call_num "${mock_gh}")"
}

@test "Creates a draft when no untagged draft exists" {
  respond 1 "${GITHUB_SHA}"
  respond_state 2 none
  respond 3 '5.3.1'
  respond 4 '' 0
  respond 5
  respond 6 '5.3.1'
  respond 7
  respond 8 '**Full Changelog**: https://github.com/drevops/eddy/compare/5.3.1...5.4.0'
  respond 9 "${GITHUB_SHA}"
  respond_assets 10
  respond 11

  run "${CI_DIR}/create-eddy-release.sh"

  assert_success
  assert_equal 'release create 5.4.0 --title 5.4.0 --generate-notes --draft --verify-tag' "$(mock_get_call_args "${mock_gh}" 5)"
  assert_equal "release edit 5.4.0 --notes-file ${RUNNER_TEMP}/notes.md --draft=false --prerelease=false --latest=true --verify-tag" "$(mock_get_call_args "${mock_gh}" 11)"
  assert_file_contains "${RUNNER_TEMP}/notes.md" 'compare/5.3.1...5.4.0'
}

@test "Fails when the draft releases can't be listed" {
  respond 1 "${GITHUB_SHA}"
  respond_state 2 none
  respond 3 '' 1

  run "${CI_DIR}/create-eddy-release.sh"

  assert_failure
  assert_output_contains '::error::Could not list the draft releases.'
  assert_equal 3 "$(mock_get_call_num "${mock_gh}")"
}

@test "Publishes the draft of the tag" {
  respond 1 "${GITHUB_SHA}"
  respond_state 2 draft
  respond 3 '5.3.1'
  respond 4
  respond 5 'Notes'
  respond 6 "${GITHUB_SHA}"
  respond_assets 7
  respond 8

  run "${CI_DIR}/create-eddy-release.sh"

  assert_success
  assert_equal "release edit 5.4.0 --notes-file ${RUNNER_TEMP}/notes.md --draft=false --prerelease=false --latest=true --verify-tag" "$(mock_get_call_args "${mock_gh}" 8)"
  assert_file_contains "${RUNNER_TEMP}/notes.md" 'Notes'
}

@test "Publishes a pre-release that does not take latest" {
  export TAG='5.5.0-rc.1'
  respond 1 "${GITHUB_SHA}"
  respond_state 2 draft
  respond 3
  respond 4 'Notes'
  respond 5 "${GITHUB_SHA}"
  respond_assets 6
  respond 7

  run "${CI_DIR}/create-eddy-release.sh"

  assert_success
  assert_equal "release edit 5.5.0-rc.1 --notes-file ${RUNNER_TEMP}/notes.md --draft=false --prerelease=true --latest=false --verify-tag" "$(mock_get_call_args "${mock_gh}" 7)"
}

# Publish the draft of the tag with the published releases passed, and print
# the '--latest' option of the final edit.
latest_flag() {
  respond 1 "${GITHUB_SHA}"
  respond_state 2 draft
  respond 3 "${1}"
  respond 4
  respond 5 'Notes'
  respond 6 "${GITHUB_SHA}"
  respond_assets 7
  respond 8

  "${CI_DIR}/create-eddy-release.sh" >/dev/null 2>&1 || return 1
  mock_get_call_args "${mock_gh}" 8 | grep -oE -- '--latest=[a-z]+'
}

@test "Takes latest over lower versions, 'v' tags and tags that aren't versions" {
  run latest_flag $'5.3.9\nv5.3.10\nnightly\n5.4.0-rc.1'

  assert_output '--latest=true'
}

@test "Leaves latest to a higher 'v' tag" {
  run latest_flag $'5.3.9\nv5.10.0'

  assert_output '--latest=false'
}

@test "Leaves latest to a higher version that sorts lower as text" {
  run latest_flag $'5.3.9\n5.10.0'

  assert_output '--latest=false'
}

@test "Takes latest when no release is published" {
  run latest_flag ''

  assert_output '--latest=true'
}

@test "Fails when the published releases can't be listed" {
  respond 1 "${GITHUB_SHA}"
  respond_state 2 draft
  respond 3 '' 1

  run "${CI_DIR}/create-eddy-release.sh"

  assert_failure
  assert_output_contains '::error::Could not list the published releases.'
  assert_equal 3 "$(mock_get_call_num "${mock_gh}")"
}

@test "Fails when the tag moved before the release" {
  respond 1 '2222222222222222222222222222222222222222'

  run "${CI_DIR}/create-eddy-release.sh"

  assert_failure
  assert_output_contains "::error::Tag '5.4.0' now points to 2222222222222222222222222222222222222222, not to ${GITHUB_SHA}, which the assets were built from."
  assert_equal 1 "$(mock_get_call_num "${mock_gh}")"
}

@test "Fails when the tag moved before the release is published" {
  respond 1 "${GITHUB_SHA}"
  respond_state 2 draft
  respond 3 '5.3.1'
  respond 4
  respond 5 'Notes'
  respond 6 '2222222222222222222222222222222222222222'

  run "${CI_DIR}/create-eddy-release.sh"

  assert_failure
  assert_output_contains "::error::Tag '5.4.0' now points to 2222222222222222222222222222222222222222, not to ${GITHUB_SHA}, which the assets were built from."
  assert_equal 6 "$(mock_get_call_num "${mock_gh}")"
}

# Assert that the draft of the tag stays a draft with the assets that call 7
# of gh returns.
assert_rejects_assets() {
  respond 1 "${GITHUB_SHA}"
  respond_state 2 draft
  respond 3 '5.3.1'
  respond 4
  respond 5 'Notes'
  respond 6 "${GITHUB_SHA}"

  run "${CI_DIR}/create-eddy-release.sh"

  assert_failure
  assert_output_contains "::error::The assets of the draft release '5.4.0' are not the ones that this run built."
  assert_equal 7 "$(mock_get_call_num "${mock_gh}")"
}

@test "Fails when the draft holds an asset of another origin" {
  respond_assets 7 'extra.phar sha256:0000'

  assert_rejects_assets
}

@test "Fails when an asset of the draft was replaced" {
  respond 7 $'eddy-5.4.0.tar.gz sha256:0000\ninstall.php sha256:0000'

  assert_rejects_assets
}

@test "Fails when the release can't be read" {
  respond 1 "${GITHUB_SHA}"
  respond_state 2 error

  run "${CI_DIR}/create-eddy-release.sh"

  assert_failure
  assert_output_contains 'HTTP 502: Bad Gateway'
  assert_output_contains "::error::Could not read release '5.4.0'."
  assert_equal 2 "$(mock_get_call_num "${mock_gh}")"
}

@test "Passes when the release is published with this installer" {
  respond 1 "${GITHUB_SHA}"
  respond_state 2 published
  respond_published_installer 3 '<?php // installer'

  run "${CI_DIR}/create-eddy-release.sh"

  assert_success
  assert_output_contains "Release '5.4.0' is already published with this installer."
  assert_equal "release download 5.4.0 --dir ${RUNNER_TEMP}/published --pattern install.php" "$(mock_get_call_args "${mock_gh}" 3)"
  assert_equal 3 "$(mock_get_call_num "${mock_gh}")"
}

@test "Fails when the release is published with another installer" {
  respond 1 "${GITHUB_SHA}"
  respond_state 2 published
  respond_published_installer 3 '<?php // other'

  run "${CI_DIR}/create-eddy-release.sh"

  assert_failure
  assert_output_contains "::error::Release '5.4.0' is published without this installer, and an immutable release takes no new assets. Release a new version with a tag push, as RELEASING.md describes."
  assert_equal 3 "$(mock_get_call_num "${mock_gh}")"
}

@test "Fails when the release is published without an installer" {
  respond 1 "${GITHUB_SHA}"
  respond_state 2 published
  respond 3 '' 1
  mock_set_side_effect "${mock_gh}" "echo 'no assets match the file pattern' >&2" 3

  run "${CI_DIR}/create-eddy-release.sh"

  assert_failure
  assert_output_contains "::error::Release '5.4.0' is published without this installer"
}

@test "Fails with a download error when the published installer can't be downloaded" {
  respond 1 "${GITHUB_SHA}"
  respond_state 2 published
  respond 3 '' 1
  mock_set_side_effect "${mock_gh}" "echo 'HTTP 502: Bad Gateway' >&2" 3

  run "${CI_DIR}/create-eddy-release.sh"

  assert_failure
  assert_output_contains "::error::Could not download the installer of the published release '5.4.0'. Re-run the job."
  assert_output_not_contains 'is published without this installer'
}
