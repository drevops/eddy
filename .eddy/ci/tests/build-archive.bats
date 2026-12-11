#!/usr/bin/env bats
##
# Tests for build-archive.sh.

load _helper.bash

@test "Archives a ref under a prefix and records its checksum" {
  fixture_git_repo "${WORK_DIR}" 'install.php=<?php' >/dev/null
  git tag '5.4.0'
  fixture_git_commit "${WORK_DIR}" 'later.txt=After the tag' >/dev/null
  export RELEASE_ARCHIVE='eddy-5.4.0.tar.gz'

  run "${CI_DIR}/build-archive.sh" 'eddy-5.4.0' 'refs/tags/5.4.0'

  assert_success
  assert_file_exists '.release/eddy-5.4.0.tar.gz'

  run tar -tzf '.release/eddy-5.4.0.tar.gz'
  assert_any_line 'eddy-5.4.0/install.php'
  assert_no_line 'eddy-5.4.0/later.txt'

  local sha256="$(sha256sum '.release/eddy-5.4.0.tar.gz' | cut -d ' ' -f 1)"
  assert_file_contains "${GITHUB_ENV}" "RELEASE_ARCHIVE_SHA256=${sha256}"
}

@test "Reports the archive and its checksum" {
  fixture_git_repo "${WORK_DIR}" 'install.php=<?php' >/dev/null
  export RELEASE_ARCHIVE='eddy-tooling-1.3.0.tar.gz'

  run "${CI_DIR}/build-archive.sh" 'eddy-tooling-1.3.0' 'HEAD'

  assert_success
  assert_output_matches '^Archive: eddy-tooling-1\.3\.0\.tar\.gz \([0-9a-f]{64}\)$'
}

@test "Fails for a ref that does not exist" {
  fixture_git_repo "${WORK_DIR}" 'install.php=<?php' >/dev/null
  export RELEASE_ARCHIVE='eddy-5.9.0.tar.gz'

  run "${CI_DIR}/build-archive.sh" 'eddy-5.9.0' 'refs/tags/5.9.0'

  assert_failure
  assert_file_not_contains "${GITHUB_ENV}" 'RELEASE_ARCHIVE_SHA256'
}
