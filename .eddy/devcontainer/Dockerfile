# The image that the '.devcontainer/devcontainer.json' of a project starts, as
# ghcr.io/drevops/eddy-devcontainer-php<version>. PHP_VERSION selects the stage
# of the base image, so 1 definition builds the image of every PHP version.
#
# Each step removes what it downloads and the package lists in its own layer.
ARG PHP_VERSION=8.3

# Trixie, as Drupal 12 needs SQLite 3.45 or later and bookworm has 3.40.
FROM mcr.microsoft.com/devcontainers/php:8.3-trixie@sha256:95d4b39308890ead34bc9dc834c675708fc54f9177328771c6bead4833bc4b17 AS php8.3
FROM mcr.microsoft.com/devcontainers/php:8.4-trixie@sha256:539c5fbf9815b6d365c191051ced1cd3e549b87c05ef3c0ea375c16813f70445 AS php8.4
FROM mcr.microsoft.com/devcontainers/php:8.5-trixie@sha256:d97527358866dc51c034031fb257bbfb1a3a8b86047c498ad72118a2b2c30177 AS php8.5

# hadolint ignore=DL3006
FROM php${PHP_VERSION}

LABEL org.opencontainers.image.title="Eddy dev container" \
      org.opencontainers.image.description="PHP, Composer, Node.js and Chromium for building and testing a Drupal extension made with Eddy" \
      org.opencontainers.image.source="https://github.com/drevops/eddy" \
      org.opencontainers.image.url="https://eddy.drevops.com/development/dev-container" \
      org.opencontainers.image.licenses="GPL-2.0-or-later" \
      org.opencontainers.image.vendor="DrevOps"

SHELL ["/bin/bash", "-o", "pipefail", "-c"]

# Leave out the documentation of the packages installed from here on, apart
# from their copyright files, and Chromium's Vulkan validation layer, which
# only debugging uses. dpkg applies the rules to package upgrades too.
RUN printf '%s\n' \
      'path-exclude=/usr/share/doc/*' \
      'path-include=/usr/share/doc/*/copyright' \
      'path-exclude=/usr/share/man/*' \
      'path-exclude=/usr/share/info/*' \
      'path-exclude=/usr/lib/chromium/libVkLayer_khronos_validation.so' \
      > /etc/dpkg/dpkg.cfg.d/eddy-slim

# Install the system packages. sqlite3 is the client that 'drush sql:cli'
# runs. Eddy's 'browser-start' finds chromium and chromedriver on PATH, and
# Google Chrome has no Linux arm64 build.
#
# chromedriver starts /usr/lib/chromium/chromium directly, without Debian's
# wrapper and its flags, and a container has no display. A shim that adds
# '--headless=new' replaces the binary, and dpkg-divert keeps the shim through
# package upgrades.
# hadolint ignore=DL3008
RUN apt-get update -qq && \
    apt-get install -y --no-install-recommends chromium chromium-driver sqlite3 && \
    dpkg-divert --quiet --local --rename --divert /usr/lib/chromium/chromium.real --add /usr/lib/chromium/chromium && \
    printf '#!/bin/sh\nexec /usr/lib/chromium/chromium.real --headless=new "$@"\n' > /usr/lib/chromium/chromium && \
    chmod 0755 /usr/lib/chromium/chromium && \
    apt-get clean && \
    rm -rf /var/lib/apt/lists/*

# Install PIE, the PHP Foundation's extension installer, which builds pcov in
# the next step and stays on PATH for other extensions. The release assets
# can be replaced after publication, so the checksum of 'pie.phar' is pinned.
# Renovate updates the checksum with the version.
# @see https://github.com/php/pie/releases
# renovate: datasource=github-release-attachments depName=php/pie
RUN version=1.6.4 && \
    sha256=16e87b4e3870dc3045690afaf0b6833dab4af23b418cebd121aedb96ffe1946d && \
    curl -fsSL -o /tmp/pie.phar "https://github.com/php/pie/releases/download/${version}/pie.phar" && \
    echo "${sha256}  /tmp/pie.phar" | sha256sum -c - && \
    install -m 0755 /tmp/pie.phar /usr/local/bin/pie && \
    rm /tmp/pie.phar && \
    pie --version

# Install the gd extension, which Drupal core requires and the base image
# leaves out, zip, which Composer unpacks dist archives with and extensions
# may require, and pcov, which collects the code coverage of 'test'. The build
# headers are purged once the extensions are built, and only the libraries
# that the extensions link to stay installed. PIE builds pcov from the commit
# that Packagist lists for the release, and downloads it with 1 GitHub API
# call. It needs the zip extension to unpack the download.
# @see https://github.com/krakjoe/pcov/tags
# renovate: datasource=github-tags depName=krakjoe/pcov extractVersion=^v(?<version>.*)$
# hadolint ignore=DL3008
RUN version=1.0.12 && \
    saved="$(apt-mark showmanual)" && \
    apt-get update -qq && \
    apt-get install -y --no-install-recommends libfreetype-dev libjpeg62-turbo-dev libpng-dev libwebp-dev libzip-dev && \
    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp && \
    docker-php-ext-install -j"$(nproc)" gd zip && \
    pie install --no-interaction --skip-enable-extension "pecl/pcov:${version}" && \
    docker-php-ext-enable pcov && \
    apt-mark auto '.*' > /dev/null && \
    printf '%s\n' "${saved}" | xargs -r apt-mark manual > /dev/null && \
    find "$(php -r 'echo ini_get("extension_dir");')" -name '*.so' -exec ldd {} + \
      | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' \
      | sort -u | xargs -r dpkg-query --search | cut -d: -f1 | sort -u | xargs -r apt-mark manual > /dev/null && \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false && \
    apt-get clean && \
    rm -rf /var/lib/apt/lists/* ~/.config/pie ~/.cache/composer ~/.composer/.htaccess && \
    find ~ -maxdepth 1 \( -name .cache -o -name .config \) -type d -empty -delete

# Install Node.js, the major version that the CI of a project runs. The C
# headers stay out: node-gyp downloads the headers of the running version.
# The checksums file is verified against the keyring of the active Node.js
# releasers, pinned to a commit of nodejs/release-keys, so a release signed by
# a releaser who joins later fails until the commit moves. A regex manager of
# its own in 'renovate.json' moves the commit, as it has no version to follow.
# 'gpg --decrypt' also passes a message with no signature, so the step needs a
# VALIDSIG line.
# @see https://nodejs.org/download/release/
# @see https://github.com/nodejs/release-keys
# renovate: datasource=node depName=node versioning=node
RUN version=26.15.1 && \
    keys=aa9c60e03ede6da1e133786ee621a6083b3a5e71 && \
    arch="$(dpkg --print-architecture)" && \
    if [ "${arch}" = "amd64" ]; then arch="x64"; fi && \
    dir="node-v${version}-linux-${arch}" && \
    file="${dir}.tar.xz" && \
    GNUPGHOME="$(mktemp -d)" && \
    export GNUPGHOME && \
    curl -fsSL -o /tmp/node-keys.kbx "https://raw.githubusercontent.com/nodejs/release-keys/${keys}/gpg-only-active-keys/pubring.kbx" && \
    curl -fsSL -o /tmp/node-sums.asc "https://nodejs.org/dist/v${version}/SHASUMS256.txt.asc" && \
    gpg --batch --no-default-keyring --keyring /tmp/node-keys.kbx --trust-model always --status-file "${GNUPGHOME}/status" --output /tmp/node-sums-verified.txt --decrypt /tmp/node-sums.asc && \
    grep -q '^\[GNUPG:\] VALIDSIG ' "${GNUPGHOME}/status" && \
    curl -fsSL -o "/tmp/${file}" "https://nodejs.org/dist/v${version}/${file}" && \
    grep " ${file}\$" /tmp/node-sums-verified.txt | sed "s| ${file}\$| /tmp/${file}|" | sha256sum -c - && \
    rm -rf "${GNUPGHOME}" /tmp/node-keys.kbx /tmp/node-sums.asc /tmp/node-sums-verified.txt && \
    tar -xJ -C /usr/local --strip-components=1 --no-same-owner --anchored --no-wildcards-match-slash \
      --exclude="${dir}/*.md" --exclude="${dir}/LICENSE" --exclude="${dir}/include" --exclude="${dir}/share/doc" --exclude="${dir}/share/man" \
      -f "/tmp/${file}" && \
    rm "/tmp/${file}" && \
    node --version && \
    npm --version

# Install Ahoy, the command wrapper of a project's '.ahoy.yml'. The release
# assets download with no GitHub API call, so no rate limit applies. The
# release assets can be replaced after publication, so the checksum of the
# release's checksums file is pinned, and the binary is checked against that
# file. Renovate updates the checksum with the version, which is the release
# tag, as Renovate looks the release up by its tag.
# @see https://github.com/ahoy-cli/ahoy/releases
# renovate: datasource=github-release-attachments depName=ahoy-cli/ahoy
RUN version=v3.1.0 && \
    sha256=cbf0d233b12bb8fc86f2cc72965707daf1f7852b699c0854f9515547d4c45f8c && \
    base="https://github.com/ahoy-cli/ahoy/releases/download/${version}" && \
    sums="ahoy_${version#v}_checksums.txt" && \
    file="ahoy-bin-linux-$(dpkg --print-architecture)-static" && \
    curl -fsSL -o "/tmp/${sums}" "${base}/${sums}" && \
    echo "${sha256}  /tmp/${sums}" | sha256sum -c - && \
    curl -fsSL -o "/tmp/${file}" "${base}/${file}" && \
    grep " ${file}\$" "/tmp/${sums}" | sed "s| ${file}\$| /tmp/${file}|" | sha256sum -c - && \
    install -m 0755 "/tmp/${file}" /usr/local/bin/ahoy && \
    rm "/tmp/${sums}" "/tmp/${file}"

# Install cloudflared, for the public tunnel that 'CLOUDFLARE_TUNNEL=1' opens,
# from Cloudflare's signed package repository. The repository serves only the
# latest release, so the version is not pinned. Only the key with the
# fingerprint that Cloudflare publishes reaches the keyring that apt trusts, so
# an extra key in the download signs nothing. gpg also exports a key by the
# fingerprint of a subkey, so the first fingerprint, the primary key's, must
# match.
# @see https://pkg.cloudflare.com/index.html
# hadolint ignore=DL3008
RUN fingerprint=CC94B39C77AE7342A68B89628A682D308D4E5E73 && \
    keyring=/usr/share/keyrings/cloudflare-public-v2.gpg && \
    GNUPGHOME="$(mktemp -d)" && \
    export GNUPGHOME && \
    curl -fsSL https://pkg.cloudflare.com/cloudflare-public-v2.gpg | gpg --batch --import && \
    gpg --batch --export "${fingerprint}" > "${keyring}" && \
    gpg --show-keys --with-colons "${keyring}" | grep -m 1 '^fpr:' | grep -qx "fpr:::::::::${fingerprint}:" && \
    [ "$(gpg --show-keys --with-colons "${keyring}" | grep -c '^pub:')" = 1 ] && \
    rm -rf "${GNUPGHOME}" && \
    printf 'deb [signed-by=%s] https://pkg.cloudflare.com/cloudflared any main\n' "${keyring}" > /etc/apt/sources.list.d/cloudflared.list && \
    apt-get update -qq && \
    apt-get install -y --no-install-recommends cloudflared && \
    apt-get clean && \
    rm -rf /var/lib/apt/lists/* && \
    cloudflared --version

# Turn Xdebug off. The base image starts it on every PHP run, and each run
# warns that no debugger is listening. 'XDEBUG=1' starts the webserver with
# '-d xdebug.mode=debug', which the XDEBUG_MODE environment variable would
# override, so the mode is set in an ini file.
#
# The image has no php.ini, so PHP's default memory limit of 128M applies,
# which PHPStan's workers exceed. CI runs with no limit.
#
# A workspace that Docker Desktop shares from the host doesn't keep the file
# stat data that git compares, so a rebase can stop on "local changes" in a
# clean tree.
#
# sudo resets the environment, and 'docker-php-ext-install' needs PHP_INI_DIR.
RUN printf 'xdebug.mode=off\nmemory_limit=-1\n' > "${PHP_INI_DIR}/conf.d/zz-eddy.ini" && \
    git config --system core.checkStat minimal && \
    printf 'Defaults env_keep += "PHP_INI_DIR"\n' > /etc/sudoers.d/eddy-php-ini-dir && \
    chmod 0440 /etc/sudoers.d/eddy-php-ini-dir && \
    visudo -cq

# 'start' serves on localhost, which is ::1 in this image, and a port forward
# connects to 127.0.0.1. With the address named, the webserver listens where
# the forward connects, and the links that Eddy prints still open. Browsers
# refuse links to 0.0.0.0.
ENV WEBSERVER_HOST=127.0.0.1

# Tools pass the host's locale into the container, and bash warns when a
# terminal sets LC_CTYPE or LC_COLLATE to a locale that the system lacks, so
# the common English locales are generated. LC_ALL takes precedence over LANG
# and each LC_* variable, so perl and apt don't warn about any other locale.
RUN sed -i -E 's/^# (en_(AU|CA|GB|IE|NZ|US)\.UTF-8 UTF-8)$/\1/' /etc/locale.gen && \
    locale-gen > /dev/null
ENV LC_ALL=C.UTF-8
