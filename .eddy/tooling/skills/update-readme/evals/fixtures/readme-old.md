<div align="center">
  <a href="" rel="noopener">
  <img width=200px height=200px src="logo.png" alt="Session Notes logo"></a>
</div>

<h1 align="center">Private notes for Drupal editors.</h1>

<div align="center">

[![GitHub Issues](https://img.shields.io/github/issues/acme/session_notes.svg)](https://github.com/acme/session_notes/issues)
[![Test](https://github.com/acme/session_notes/actions/workflows/test.yml/badge.svg)](https://github.com/acme/session_notes/actions/workflows/test.yml)

</div>

---

## Use case

Editors reviewing a long page often want to jot down what to fix next time without leaving a public comment.

## How it works

1. Grant the `add session notes` permission to your editor role.
2. Open any node in its full view. A **Add a note** form appears below the content.
3. Notes show only to the person who wrote them, under **Your notes**.

The note form appears only in the full view mode.

Cron deletes notes older than the retention period, 30 days by default. Change it at `/admin/config/content/session-notes`.

## Requirements

Requires the [Token](https://www.drupal.org/project/token) module.

## Install

    composer require drupal/session_notes

## Maintenance

Run `ahoy build` to build a local site, and `ahoy test` to run the tests.

## Issues

https://www.drupal.org/project/issues/session_notes

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for local development, building the site, checking coding standards and running the tests. Maintainers release new versions as [RELEASING.md](RELEASING.md) describes.

## Security

Report a vulnerability privately, as [SECURITY.md](SECURITY.md) describes.

---
_This repository was created using the [Eddy](https://github.com/drevops/eddy) project template_
