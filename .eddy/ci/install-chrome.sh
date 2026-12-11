#!/usr/bin/env bash
##
# Install Google Chrome with Homebrew unless the app is already there.
#
# Environment: CHROME_APP (the app bundle to look for, '/Applications/Google
# Chrome.app' by default).

set -euo pipefail

[ -d "${CHROME_APP:-/Applications/Google Chrome.app}" ] || brew install --cask google-chrome
