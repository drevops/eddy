#!/usr/bin/env bash
#
# Installs what the base PHP image lacks to build and test an Eddy project.
# It runs as root while the image builds.
set -euo pipefail

ARCH="$(dpkg --print-architecture)"
export DEBIAN_FRONTEND=noninteractive

echo "==> System packages"
# The image libraries are for gd. sqlite3 is the client that 'drush sql:cli'
# runs. Eddy's 'browser-start' finds chromium and chromedriver on PATH. Google
# Chrome has no Linux arm64 build, so the image uses Debian's Chromium.
apt-get update
apt-get install -y --no-install-recommends \
  libpng-dev libjpeg62-turbo-dev libfreetype-dev libwebp-dev \
  sqlite3 chromium chromium-driver make
rm -rf /var/lib/apt/lists/*

echo "==> PHP extensions"
# Drupal core requires gd, which the base image leaves out. pcov collects the
# code coverage of 'test'. sodium and pdo_sqlite come with the base image.
docker-php-ext-configure gd --with-jpeg --with-freetype --with-webp
docker-php-ext-install -j"$(nproc)" gd
pecl install pcov
docker-php-ext-enable pcov
rm -rf /tmp/pear

# The base image starts Xdebug on every PHP run, and each run then warns that
# no debugger is listening. Xdebug stays installed but off: 'XDEBUG=1' starts
# the webserver with '-d xdebug.mode=debug'. The XDEBUG_MODE environment
# variable would override that flag, so the mode is set in an ini file.
printf 'xdebug.mode=off\n' > /usr/local/etc/php/conf.d/zz-xdebug-off.ini

echo "==> Chromium without a screen"
# A container has no display, and the tests don't pass --headless. chromedriver
# starts /usr/lib/chromium/chromium itself, past Debian's wrapper and its
# flags, so the binary moves aside and a shim that adds the flag takes its
# place. dpkg-divert keeps the shim through package upgrades.
dpkg-divert --quiet --local --rename --divert /usr/lib/chromium/chromium.real --add /usr/lib/chromium/chromium
cat > /usr/lib/chromium/chromium <<'SHIM'
#!/bin/sh
exec /usr/lib/chromium/chromium.real --headless=new "$@"
SHIM
chmod 0755 /usr/lib/chromium/chromium

echo "==> cloudflared"
# For the public tunnel that 'CLOUDFLARE_TUNNEL=1' opens. The image is rebuilt
# every week, so it takes the latest release.
curl -fsSL -o /tmp/cloudflared.deb \
  "https://github.com/cloudflare/cloudflared/releases/latest/download/cloudflared-linux-${ARCH}.deb"
dpkg -i /tmp/cloudflared.deb
rm /tmp/cloudflared.deb

echo "==> Git"
# A workspace that Docker Desktop shares from the host doesn't keep the file
# stat data that git compares, so a rebase can stop on "local changes" in a
# clean tree. Comparing less of it stops that.
git config --system core.checkStat minimal

echo "==> Checks"
# Kept in the image, so a container can tell what it has.
install -m 0755 "$(dirname "$0")/check.sh" /usr/local/bin/eddy-devcontainer-check
# Node comes from a feature, which is added after this script.
eddy-devcontainer-check --base
