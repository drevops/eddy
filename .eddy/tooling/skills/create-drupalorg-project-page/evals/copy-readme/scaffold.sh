#!/usr/bin/env bash
set -euo pipefail

cp -R "$(dirname "$0")/../fixtures/session_notes/." .
git init -q
git remote add origin https://github.com/acme/session_notes.git
