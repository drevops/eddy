#!/usr/bin/env bash
##
# Builds the project that a case updates, in the current directory.
#
# Generates the Session Notes module from an older Eddy release with answers
# that differ from the installer defaults, commits it on '2.x' as a scaffold
# update, commits lines of the project's own and pushes both to a local bare
# 'origin'.
#
# Usage: project.sh [version] [tools]
#
# Needs the network, 'curl', 'php', 'git' and 'sha256sum' or 'shasum'.
#
set -euo pipefail

FROM_VERSION="${1:-5.5.0}"
TOOLS="${2:-phpcs,phpstan,rector,eslint,cspell,phpunit,functional_javascript,renovate,audit,assign_author,pr_template}"

fixtures_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
release_url="https://github.com/drevops/eddy/releases/download/${FROM_VERSION}"

# An answer left in the environment would reach the installer.
while read -r name; do unset "${name}"; done < <(compgen -e | grep '^INSTALL_' || true)
unset EDDY_GITHUB_TOKEN GITHUB_TOKEN GH_TOKEN

curl -fsSL -O "${release_url}/install.php"
curl -fsSL -O "${release_url}/SHA256SUMS"

if command -v sha256sum >/dev/null; then
  sha256sum --ignore-missing -c SHA256SUMS
else
  shasum -a 256 --ignore-missing -c SHA256SUMS
fi

INSTALL_NAME='Session Notes' \
  INSTALL_DRUPAL_VERSION=11 \
  INSTALL_COMMAND_WRAPPER=makefile \
  INSTALL_TOOLS="${TOOLS}" \
  INSTALL_GITHUB_REPOSITORY=acme/session_notes \
  INSTALL_BRANCHES=2.x \
  php install.php </dev/null >/dev/null

git init -q -b 2.x
git config user.name 'Session Notes'
git config user.email 'maintainer@example.com'
git config commit.gpgsign false
git config core.hooksPath .git/hooks
git add -A
git commit -q -m "Updated scaffold to ${FROM_VERSION}."

cp -R "${fixtures_dir}/session_notes/." .
sed -i.bak 's/^core_version_requirement: .*/core_version_requirement: ^11.5/' session_notes.info.yml
printf '\n# Local change to the tooling installer.\n' >>scripts/eddy-tooling

# The release's AGENTS.md downloads another copy of the update skill.
sed -i.bak '/^## Updating the scaffold$/,$d' AGENTS.md
rm -f ./*.bak

git add -A
git commit -q -m 'Added the session notes service.'

# '.artifacts' is git-ignored, so the bare repository stays out of the project.
git init -q --bare .artifacts/origin.git
git remote add origin "${PWD}/.artifacts/origin.git"
git push -q -u origin 2.x
git remote set-head origin 2.x
