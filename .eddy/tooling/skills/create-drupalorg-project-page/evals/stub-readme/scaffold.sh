#!/usr/bin/env bash
set -euo pipefail

cp -R "$(dirname "$0")/../fixtures/session_notes/." .
cp "$(dirname "$0")/../fixtures/readme-stub.md" README.md
git init -q
git remote add origin https://github.com/acme/session_notes.git
