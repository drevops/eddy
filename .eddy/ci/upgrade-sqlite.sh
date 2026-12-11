#!/usr/bin/env bash
##
# Upgrade sqlite3 on a Linux or a macOS runner.
#
# Linux builds the SQLite release from source into '/usr/local'. macOS
# installs the Homebrew formula and exports its paths to later steps.
#
# Environment: GITHUB_ENV, GITHUB_PATH, RUNNER_OS, SQLITE_BUILD_DIR (the
# directory that Linux downloads and builds in, '/tmp' by default).
# Output: on macOS, the formula's 'bin' in GITHUB_PATH, and 'LDFLAGS',
# 'CPPFLAGS' and 'PKG_CONFIG_PATH' in GITHUB_ENV.

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

case "${RUNNER_OS}" in
  Linux)
    dir="${SQLITE_BUILD_DIR:-/tmp}"
    wget https://www.sqlite.org/2024/sqlite-autoconf-3450300.tar.gz -O "${dir}/sqlite.tar.gz"
    tar -xzf "${dir}/sqlite.tar.gz" -C "${dir}"
    cd "${dir}/sqlite-autoconf-3450300"
    ./configure CFLAGS="-DSQLITE_ENABLE_COLUMN_METADATA=1" --prefix=/usr/local
    make
    sudo make install
    sudo ldconfig
    ;;

  macOS)
    brew install sqlite3
    brew_prefix="$(brew --prefix sqlite3)"
    echo "${brew_prefix}/bin" >>"${GITHUB_PATH}"
    {
      echo "LDFLAGS=-L${brew_prefix}/lib"
      echo "CPPFLAGS=-I${brew_prefix}/include"
      echo "PKG_CONFIG_PATH=${brew_prefix}/lib/pkgconfig"
    } >>"${GITHUB_ENV}"
    ;;

  *)
    fail "No sqlite3 upgrade for ${RUNNER_OS}."
    ;;
esac
