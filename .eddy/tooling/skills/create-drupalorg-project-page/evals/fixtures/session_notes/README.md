<div align="center">
  <a href="https://www.drupal.org/project/session_notes" rel="noopener">
  <img width=200px height=200px src="logo.png" alt="Session Notes logo"></a>
</div>

<h1 align="center">Session Notes</h1>

<div align="center">

[![GitHub Issues](https://img.shields.io/github/issues/acme/session_notes.svg)](https://github.com/acme/session_notes/issues)
[![Build, test and deploy](https://github.com/acme/session_notes/actions/workflows/test.yml/badge.svg)](https://github.com/acme/session_notes/actions/workflows/test.yml)
![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-orange.svg)

</div>

---

![A node with 2 private notes below its content](.github/assets/screenshot.png)

**Session Notes** lets editors keep private notes on any page of a Drupal site. It's for editors who review long pages and want to remember what to fix next time, without leaving a public comment.

## Features

- **Private notes on any page** - Write a note below any node you can view, and only you ever see it.
- **Automatic cleanup** - Old notes disappear on their own, so the list under each page stays short.
- **Length limit** - Keep notes brief by capping how many characters a note can hold.

## Installation

```bash
composer require drupal/session_notes
drush pm:install session_notes
```

## Post-installation

1. Grant the **Add session notes** permission to the roles that keep notes.
2. Open any node in its full view, and write a note in the **Add a note** field below the content.
3. Optional: change how long notes stay, as [Keep notes for longer](#keep-notes-for-longer) shows.

The note form appears only in the full view mode.

### Keep notes for longer

Cron deletes notes older than 30 days by default. To change the number of days, go to **Configuration > Content authoring > Session notes** at `/admin/config/content/session-notes` and set **Keep notes for**.

## Additional requirements

- [Token](https://www.drupal.org/project/token)

## Recommended modules

- [Diff](https://www.drupal.org/project/diff) - Compares the revisions that a note refers to.

## Similar projects

None.

## Supporting this project

- [Open Collective](https://opencollective.com/session-notes)

## Community documentation

- [Storage guide](docs/storage.md) - How notes are stored and loaded.

## Note storage

The module stores each note in the `session_notes` table:

| Column | Holds |
|---|---|
| `nid` | The node the note belongs to |
| `uid` | The author of the note |
| `created` | When the note was saved |

To load the notes of a user on a node in your own code, call the storage service:

```php
$notes = \Drupal::service('session_notes.storage')->loadForNode($nid, $uid);
```

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for local development, building the site, checking coding standards and running the tests. Maintainers release new versions as [RELEASING.md](RELEASING.md) describes.

## Security

Notes are user input, so the module renders each one as plain text, which escapes any markup in it.

Report a vulnerability privately, as [SECURITY.md](SECURITY.md) describes.

---
_This repository was created using the [Eddy](https://github.com/drevops/eddy) project template_
