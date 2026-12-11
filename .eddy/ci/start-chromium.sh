#!/usr/bin/env bash
##
# Start a Selenium Chromium container on port 4444 and wait up to 30 seconds
# for it to report ready.
#
# Usage: start-chromium.sh <image>

set -euo pipefail

# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

image="${1}"

# 'grep' reads the whole response rather than quitting at the first match, so
# 'curl' never writes to a closed pipe, which 'pipefail' would report.
ready() {
  curl -s --max-time 1 http://localhost:4444/status | grep '"ready": true' >/dev/null
}

docker run -d --name chromium -p 4444:4444 "${image}"

# A slow answer counts against the 30 seconds too.
deadline=$((SECONDS + 30))
for _ in $(seq 1 30); do
  ready && break
  [ "${SECONDS}" -lt "${deadline}" ] || break
  sleep 1
done

ready || fail 'Chromium failed to become ready after 30 seconds.'
