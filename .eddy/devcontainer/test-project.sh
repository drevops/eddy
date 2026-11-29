#!/usr/bin/env bash
#
# Tests a generated project inside its dev container. The 'eddy-devcontainer'
# workflow runs it from the project root with the Dev Containers CLI, with
# '.eddy' mounted at /opt/eddy and a Composer home that serves the tooling of
# the commit at /opt/composer-home.
#
# Usage: test-project.sh <php-version>
set -euo pipefail

expected_php="${1:?Pass the PHP version the project names.}"

fail() {
  echo "FAIL: $*" >&2
  exit 1
}

[ -f composer.dev.json ] || fail "$(pwd) is not the root of a project"

echo "==> PHP"
# shellcheck disable=SC2016 # The PHP code reads its argument, not a shell variable.
php -r 'exit(PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION === $argv[1] ? 0 : 1);' "${expected_php}" || fail "PHP is $(php -r 'echo PHP_VERSION;'), and the project names ${expected_php}"
for extension in sodium pcov xdebug; do
  php -m | grep -qx "${extension}" || fail "php -m does not list ${extension}"
done
noise="$(php -r '' 2>&1)"
[ -z "${noise}" ] || fail "Xdebug is not off: a PHP run printed ${noise}"
debug="$(php -d xdebug.mode=debug -d xdebug.start_with_request=no -r 'echo implode(",", xdebug_info("mode"));' 2>&1)"
[ "${debug}" = debug ] || fail "-d xdebug.mode=debug gave the mode '${debug}'"

echo "==> Tools"
node --version
npm --version
if [ -f .ahoy.yml ]; then
  ahoy --version
fi

echo "==> A package that needs sodium"
scratch="$(mktemp -d)"
composer --working-dir="${scratch}" require --dry-run --no-interaction lcobucci/jwt
rm -rf "${scratch}"

echo "==> The build directory"
mountpoint -q build || fail "build/ is not a volume"
[ -O build ] || fail "build/ is not owned by $(id -un)"

echo "==> The tooling of this commit"
[ -x vendor/bin/eddy-assemble ] || fail "postCreateCommand did not install the tooling"
rm -rf vendor
COMPOSER_HOME=/opt/composer-home scripts/eddy-tooling

echo "==> Build"
make build
url="$(vendor/bin/eddy-info site-url)"
curl -fsS -o /dev/null "${url}" || fail "the site at ${url} does not answer"
# A second build empties the build volume, which it can't remove.
make build
mountpoint -q build || fail "build/ is no longer a volume"

echo "==> Lint and test"
make lint
make test
