#!/usr/bin/env bash
#
# Checks that the image has every tool an Eddy project needs, and that
# Chromium answers a WebDriver session. With --base, it skips the tools that
# features add, which the image build installs after this check runs.
set -euo pipefail

fail() {
  echo "FAIL: $*" >&2
  exit 1
}

for extension in gd pdo_sqlite sodium pcov xdebug; do
  php -r "exit(extension_loaded('${extension}') ? 0 : 1);" || fail "PHP has no ${extension} extension"
done

# Drupal 12 needs SQLite 3.45 or later, and PHP uses the system library.
sqlite="$(php -r 'echo SQLite3::version()["versionString"];')"
# shellcheck disable=SC2016 # The PHP code reads its argument, not a shell variable.
php -r 'exit(version_compare($argv[1], "3.45", ">=") ? 0 : 1);' "${sqlite}" || fail "PHP's SQLite is ${sqlite}, and Drupal 12 needs 3.45 or later"
echo "sqlite: ${sqlite}"

# Xdebug is off, so a PHP run prints no warning about a missing debugger. With
# the mode off, ini_get() reads no mode at all, so the output is the test.
noise="$(php -r '' 2>&1)"
[ -z "${noise}" ] || fail "a PHP run printed: ${noise}"
# The flag that 'XDEBUG=1' passes still turns step debugging on.
debug="$(php -d xdebug.mode=debug -d xdebug.start_with_request=no -r 'echo implode(",", xdebug_info("mode"));' 2>&1)"
[ "${debug}" = debug ] || fail "-d xdebug.mode=debug gave the mode '${debug}'"

[ "$(git config --system core.checkStat)" = minimal ] || fail "git core.checkStat is not minimal"

tools=(composer sqlite3 make chromium chromedriver cloudflared)
[ "${1:-}" = --base ] || tools+=(node npm)
for tool in "${tools[@]}"; do
  command -v "${tool}" > /dev/null || fail "${tool} is not on PATH"
done

php --version | head -1
for tool in "${tools[@]}"; do
  case "${tool}" in
    make | sqlite3) ;;
    *) printf '%s: %s\n' "${tool}" "$("${tool}" --version 2>&1 | head -1)" ;;
  esac
done

# The real test of the browser: chromedriver starts Chromium headless, as
# Eddy's 'browser-start' and Drupal's WebDriver tests do, and reads a page.
port=9515
# A log of its own: the check runs as root while the image builds, and again
# as the container user, who can't write to a log that root left behind.
log="$(mktemp)"
chromedriver --port="${port}" --verbose --log-path="${log}" > /dev/null 2>&1 &
driver=$!
trap 'kill "${driver}" 2>/dev/null || true; rm -f "${log}"' EXIT
ready=
for _ in $(seq 1 50); do
  curl -fs "http://127.0.0.1:${port}/status" > /dev/null && ready=1 && break
  sleep 0.2
done
[ -n "${ready}" ] || fail "chromedriver did not start. Its log: $(tail -5 "${log}")"
answer="$(curl -sS -H 'Content-Type: application/json' \
  -d '{"capabilities":{"alwaysMatch":{"browserName":"chrome","goog:chromeOptions":{"args":["--no-sandbox"]}}}}' \
  "http://127.0.0.1:${port}/session")"
session="$(printf '%s' "${answer}" | php -r 'echo json_decode(stream_get_contents(STDIN))->value->sessionId ?? "";')"
[ -n "${session}" ] || fail "chromedriver started no Chromium session. It answered: ${answer}. Its log: $(grep -iE 'Launching|binary|exited|error|DISPLAY|headless' "${log}" | head -20)"
curl -fsS -H 'Content-Type: application/json' -d '{"url":"data:text/html,<title>ok</title>"}' \
  "http://127.0.0.1:${port}/session/${session}/url" > /dev/null
title="$(curl -fsS "http://127.0.0.1:${port}/session/${session}/title" | php -r 'echo json_decode(stream_get_contents(STDIN))->value;')"
curl -fsS -X DELETE "http://127.0.0.1:${port}/session/${session}" > /dev/null
[ "${title}" = ok ] || fail "Chromium read the page title as '${title}'"
echo "chromium: answered a headless WebDriver session"
