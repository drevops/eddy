#!/usr/bin/env bats
##
# Tests for upgrade-sqlite.sh.

load _helper.bash

setup() {
  _helper_setup
  export SQLITE_BUILD_DIR="${BATS_TEST_TMPDIR}/build"
  mkdir -p "${SQLITE_BUILD_DIR}"

  # A release archive whose 'configure' records its arguments and the
  # directory it runs in.
  local source="${BATS_TEST_TMPDIR}/source/sqlite-autoconf-3450300"
  mkdir -p "${source}"
  printf '#!/usr/bin/env bash\n{ pwd; printf "%%s\\n" "$@"; } >%q\n' "${BATS_TEST_TMPDIR}/configure.log" >"${source}/configure"
  chmod +x "${source}/configure"
  export SQLITE_ARCHIVE="${BATS_TEST_TMPDIR}/sqlite.tar.gz"
  tar -czf "${SQLITE_ARCHIVE}" -C "${BATS_TEST_TMPDIR}/source" sqlite-autoconf-3450300

  mock_wget="$(mock_command wget)"
  mock_make="$(mock_command make)"
  mock_sudo="$(mock_command sudo)"
  mock_brew="$(mock_command brew)"
}

# Answer 'wget' with the release archive at the path that '-O' names.
mock_download() {
  mock_set_side_effect "${mock_wget}" 'cp "${SQLITE_ARCHIVE}" "${3}"' 1
}

@test "Builds and installs the SQLite release on Linux" {
  export RUNNER_OS='Linux'
  mock_download

  run "${CI_DIR}/upgrade-sqlite.sh"

  assert_success
  mock_assert_calls \
    "wget 'https://www.sqlite.org/2024/sqlite-autoconf-3450300.tar.gz' '-O' '${SQLITE_BUILD_DIR}/sqlite.tar.gz'" \
    "make" \
    "sudo 'make' 'install'" \
    "sudo 'ldconfig'"
  assert_file_exists "${SQLITE_BUILD_DIR}/sqlite-autoconf-3450300/configure"
  run cat "${BATS_TEST_TMPDIR}/configure.log"
  assert_output "$(cd "${SQLITE_BUILD_DIR}/sqlite-autoconf-3450300" && pwd)
CFLAGS=-DSQLITE_ENABLE_COLUMN_METADATA=1
--prefix=/usr/local"
}

@test "Builds in /tmp by default on Linux" {
  export RUNNER_OS='Linux'
  unset SQLITE_BUILD_DIR
  mock_set_status "${mock_wget}" 1 1

  run "${CI_DIR}/upgrade-sqlite.sh"

  assert_failure
  assert_equal "https://www.sqlite.org/2024/sqlite-autoconf-3450300.tar.gz -O /tmp/sqlite.tar.gz" "$(mock_get_call_args "${mock_wget}" 1)"
}

@test "Fails on Linux when the download fails" {
  export RUNNER_OS='Linux'
  mock_set_status "${mock_wget}" 1 1

  run "${CI_DIR}/upgrade-sqlite.sh"

  assert_failure
  assert_file_not_exists "${BATS_TEST_TMPDIR}/configure.log"
  mock_assert_not_called make
  mock_assert_not_called sudo
}

@test "Fails on Linux when the build fails, without installing" {
  export RUNNER_OS='Linux'
  mock_download
  mock_set_status "${mock_make}" 2 1

  run "${CI_DIR}/upgrade-sqlite.sh"

  assert_failure
  mock_assert_not_called sudo
}

@test "Installs the Homebrew formula and exports its paths on macOS" {
  export RUNNER_OS='macOS'
  local spec="$(mock_spec_add "${mock_brew}")"
  mock_spec_arg "${spec}" 1 equals 'install'
  mock_spec_arg "${spec}" 2 equals 'sqlite3'
  spec="$(mock_spec_add "${mock_brew}")"
  mock_spec_arg "${spec}" 1 equals '--prefix'
  mock_spec_arg "${spec}" 2 equals 'sqlite3'
  mock_spec_set_output "${spec}" '/opt/homebrew/opt/sqlite'

  run "${CI_DIR}/upgrade-sqlite.sh"

  assert_success
  mock_assert_calls "brew 'install' 'sqlite3'" "brew '--prefix' 'sqlite3'"
  run cat "${GITHUB_PATH}"
  assert_output '/opt/homebrew/opt/sqlite/bin'
  run cat "${GITHUB_ENV}"
  assert_output 'LDFLAGS=-L/opt/homebrew/opt/sqlite/lib
CPPFLAGS=-I/opt/homebrew/opt/sqlite/include
PKG_CONFIG_PATH=/opt/homebrew/opt/sqlite/lib/pkgconfig'
}

@test "Fails on macOS when the formula does not install" {
  export RUNNER_OS='macOS'
  mock_set_status "${mock_brew}" 1 1

  run "${CI_DIR}/upgrade-sqlite.sh"

  assert_failure
  assert_equal 1 "$(mock_get_call_num "${mock_brew}")"
  assert_equal "" "$(cat "${GITHUB_PATH}")"
  assert_equal "" "$(cat "${GITHUB_ENV}")"
}

@test "Fails on another operating system" {
  export RUNNER_OS='Windows'

  run "${CI_DIR}/upgrade-sqlite.sh"

  assert_failure
  assert_output_contains '::error::No sqlite3 upgrade for Windows.'
  mock_assert_no_calls
}
