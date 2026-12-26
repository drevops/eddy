<p align="center">
  <a href="https://eddy.drevops.com/" rel="noopener">
  <img width="320" src="logo.svg" alt="Eddy logo"></a>
</p>

<h1 align="center">Eddy</h1>
<h3 align="center">Template for contributed Drupal modules and themes</h3>

<div align="center">

[![GitHub Issues](https://img.shields.io/github/issues/drevops/eddy.svg)](https://github.com/drevops/eddy/issues)
[![GitHub Pull Requests](https://img.shields.io/github/issues-pr/drevops/eddy.svg)](https://github.com/drevops/eddy/pulls)
[![Build, test and deploy](https://github.com/drevops/eddy/actions/workflows/test.yml/badge.svg)](https://github.com/drevops/eddy/actions/workflows/test.yml)
[![codecov](https://codecov.io/gh/drevops/eddy/branch/main/graph/badge.svg)](https://app.codecov.io/gh/drevops/eddy/branch/main)
![GitHub release (latest by date)](https://img.shields.io/github/v/release/drevops/eddy)
[![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-orange.svg)](LICENSE)
![Renovate](https://img.shields.io/badge/renovate-enabled-green?logo=renovatebot)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/drevops/eddy/badge)](https://scorecard.dev/viewer/?uri=github.com/drevops/eddy)
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/17350/badge)](https://www.bestpractices.dev/projects/17350)

![PHP 8.3](https://img.shields.io/badge/PHP-8.3-777BB4.svg)
![PHP 8.4](https://img.shields.io/badge/PHP-8.4-777BB4.svg)
![PHP 8.5](https://img.shields.io/badge/PHP-8.5-777BB4.svg)
![Drupal 11](https://img.shields.io/badge/Drupal-11-006AA9.svg)
![Drupal 12](https://img.shields.io/badge/Drupal-12-004B7A.svg)

📘 **[Read the documentation](https://eddy.drevops.com/)**

</div>

---

**Eddy** is a template for maintaining a contributed Drupal module or theme on GitHub. Start your extension from it and you get CI on GitHub Actions, a local Drupal site to develop and test against, coding standards checks and mirroring of the code to [Drupal.org](https://drupal.org).

Eddy isn't for building websites: use [Vortex](https://github.com/drevops/vortex) for that. The 2 templates do separate jobs, and a repository uses only 1 of them.

## Features

- ⚙️ **[CI on GitHub Actions](https://eddy.drevops.com/continuous-integration)** - PHP `8.3` and `8.5`, the lowest and highest PHP of each Drupal major, and Drupal `stable`, `legacy` and `canary` tiers on 11 and 12, with code coverage on [codecov.io](https://codecov.io). The setup works with Drupal.org GitLab CI too.
- 💻 **[Local development](https://eddy.drevops.com/development)** - a Drupal site built on the PHP of your host by the same commands that CI runs, through `make` or [Ahoy](https://github.com/ahoy-cli/ahoy), with your development dependencies, suggested extensions and patches, and an optional [dev container](https://eddy.drevops.com/development/dev-container) for Codespaces, DevPod and VS Code.
- 🧹 **[Coding standards](https://eddy.drevops.com/development/coding-standards)** - PHPCS, PHPStan, Drupal Rector, Twig CS Fixer, TwigStan, SDC Devel, Composer Normalize, ESLint, Stylelint, CSpell and Prettier.
- 🧪 **[Tests](https://eddy.drevops.com/testing)** - PHPUnit Unit, Kernel, Functional and FunctionalJavascript tests, in a local Chrome or a Selenium container, and JavaScript tests with [Jest](https://jestjs.io/).
- 🚚 **[Deployment](https://eddy.drevops.com/deployment)** - mirroring of the code and its tags to Drupal.org, or any other git remote, once CI passes.
- 🤖 **[Renovate](https://eddy.drevops.com/updating/renovate)** - grouped pull requests that keep dependencies up to date.
- 🔒 **[Security](https://eddy.drevops.com/continuous-integration/audit)** - OpenSSF Scorecard, CodeQL and Semgrep code scanning, least-privilege workflows, Renovate updates that wait 12 hours after each release and npm installs that run no install scripts.
- 📝 **Docs for your extension** - [README.md](README.dist.md), [CONTRIBUTING.md](CONTRIBUTING.dist.md), [RELEASING.md](RELEASING.dist.md) and [SECURITY.md](SECURITY.dist.md) templates.

Eddy tests itself the way it tests a project created from it, and deploys to [drevops/eddy_destination](https://github.com/drevops/eddy_destination) as a working example.

➡️ See the [projects using Eddy](https://eddy.drevops.com/#projects-using-eddy).

## Quick start

In a new, empty directory:

```bash
curl -fsSL https://eddy.drevops.com/install > install.php && php install.php
```

The command runs the installer of the latest Eddy release, which downloads that release into the directory and then asks about your extension. Build the site with `make build` or `ahoy build`, then check it with `lint` and `test` through the same wrapper. Without a wrapper, the generated `CONTRIBUTING.md` lists the `scripts/eddy-tooling` and `vendor/bin/eddy-*` commands that do the same jobs.

![Installation process](.eddy/assets/install.svg)

<details>
<summary>Verify the installer before you run it</summary>

`https://eddy.drevops.com/install` serves the `install.php` attached to the latest Eddy release. Each release signs the checksums of that file with GPG and records a GitHub build attestation for it.

1. In a new, empty directory, download the installer of the latest release:

   ```bash
   curl -fsSL https://eddy.drevops.com/install > install.php
   ```

2. Verify the installer with the [GitHub CLI](https://cli.github.com), with the version of the [latest release](https://github.com/drevops/eddy/releases/latest) in place of `5.6.3`:

   ```bash
   gh attestation verify install.php --repo drevops/eddy --signer-workflow drevops/eddy/.github/workflows/eddy-release.yml --source-ref refs/tags/5.6.3
   ```

   Or verify it with GPG:

   ```bash
   BASE=https://github.com/drevops/eddy/releases/latest/download
   KEY=7B8D3C9793E0FF52EAABFEC8E5322FD0EC15511E

   curl -fsSLO $BASE/SHA256SUMS
   curl -fsSLO $BASE/SHA256SUMS.asc

   gpg --keyserver hkps://keys.openpgp.org --recv-keys $KEY
   gpg --verify SHA256SUMS.asc SHA256SUMS
   sha256sum --ignore-missing -c SHA256SUMS    # macOS: shasum -a 256 --ignore-missing -c SHA256SUMS
   ```

   Confirm that `gpg --verify` reports a good signature from the key with this fingerprint:

   ```text
   7B8D 3C97 93E0 FF52 EAAB  FEC8 E532 2FD0 EC15 511E
   ```

3. Run the verified installer:

   ```bash
   php install.php
   ```

[Verify the installer](https://eddy.drevops.com/installation#verify-the-installer) explains what each check proves.

</details>

To start from a copy of the template instead, such as a repository created with **Use this template**, run `curl -fsSL https://eddy.drevops.com/install > install.php && php install.php` from the root of the copy.

➡️ [Installation](https://eddy.drevops.com/installation) walks through every step, from the download to the first deployment to Drupal.org.

## Updating

If you use Claude Code, ask Claude to "update scaffold" in your project, and it merges the latest release into your extension through a pull request. You can update by hand too.

➡️ [Updating your extension](https://eddy.drevops.com/updating) covers both, and [Upgrading from 4.x](https://eddy.drevops.com/updating/upgrading-from-4x) covers the one-off move from a 4.x release.

## Contributing

Contributions are welcome.

➡️ See [Contributing](https://eddy.drevops.com/contributing) for how to build and test the scaffold, run its self-tests and work on the documentation.

## Security

➡️ Report a vulnerability privately, as [SECURITY.md](SECURITY.md) describes.
