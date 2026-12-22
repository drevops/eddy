#!/usr/bin/env bash
set -euo pipefail

# This release has no Audit tool. The answers drop Jest and Stylelint.
bash "$(dirname "$0")/../fixtures/project.sh" 5.3.3 phpcs,phpstan,rector,twigcs,eslint,cspell,phpunit,functional_javascript,renovate
