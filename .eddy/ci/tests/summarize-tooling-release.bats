#!/usr/bin/env bats
##
# Tests for summarize-tooling-release.sh.

load _helper.bash

@test "Adds the commits and the archive checksum to the job summary" {
  export RELEASE_VERSION='1.3.0'
  export RELEASE_ARCHIVE='eddy-tooling-1.3.0.tar.gz'
  export MIRROR_REPO='drevops/eddy-tooling'
  export MIRROR_SHA="$(printf 'a1%.0s' {1..20})"
  export GITHUB_SHA="$(printf 'b2%.0s' {1..20})"
  local sha256="$(printf 'c3%.0s' {1..32})"
  mkdir .release
  printf '%s  %s\n' "${sha256}" "${RELEASE_ARCHIVE}" >.release/SHA256SUMS
  printf 'Earlier step\n' >"${GITHUB_STEP_SUMMARY}"

  run "${CI_DIR}/summarize-tooling-release.sh"

  assert_success
  assert_equal "Earlier step
## Tooling 1.3.0

| | |
|---|---|
| Mirror commit | [\`${MIRROR_SHA}\`](https://github.com/drevops/eddy-tooling/commit/${MIRROR_SHA}) |
| Source commit | [\`${GITHUB_SHA}\`](https://github.com/drevops/eddy/commit/${GITHUB_SHA}) |
| \`eddy-tooling-1.3.0.tar.gz\` | \`${sha256}\` |" "$(cat "${GITHUB_STEP_SUMMARY}")"
}
