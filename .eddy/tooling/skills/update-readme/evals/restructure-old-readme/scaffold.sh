#!/usr/bin/env bash
set -euo pipefail

cp -R "$(dirname "$0")/../fixtures/session_notes/." .
cp "$(dirname "$0")/../fixtures/readme-old.md" README.md
