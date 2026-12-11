#!/usr/bin/env bash
##
# Install the tooling commands and start chromedriver with them, from the
# repository root.

set -euo pipefail

./scripts/eddy-tooling
vendor/bin/eddy-browser-start
