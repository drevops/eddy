# The image that the '.devcontainer/devcontainer.json' of a project names, as
# ghcr.io/drevops/eddy-devcontainer:<php>. The PHP version is a build argument,
# so this one definition gives the image of every PHP version that CI tests.
ARG PHP_VERSION=8.3

# Trixie, as Drupal 12 needs SQLite 3.45 or later and bookworm has 3.40.
FROM mcr.microsoft.com/devcontainers/php:${PHP_VERSION}-trixie

COPY install.sh check.sh /tmp/eddy-devcontainer/
RUN bash /tmp/eddy-devcontainer/install.sh && rm -rf /tmp/eddy-devcontainer
