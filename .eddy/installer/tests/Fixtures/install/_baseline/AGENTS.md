# AGENTS.md

This file provides guidance to AI agents when working with code in this repository.

## Overview

Force Crystal (`force_crystal`) is a Drupal module. The project provides a complete development environment with CI configuration, testing setup, and deployment automation for publishing to Drupal.org.

## Development Commands

**HARD RULE - use the provided command wrappers, never the tool binaries directly.** When `ahoy` exposes a command for a task, use that command; do not call the underlying binary directly. Each wrapper runs the tool where CI runs it, in `build/` for most tools, with the config, plugins, and environment that CI uses, so a raw invocation from the repository root silently diverges from CI - it can pass locally while CI fails (or vice versa), or crash outright when a relative path resolves against the wrong directory. If no wrapped command covers what you need, extend the `ahoy` target rather than making a one-off raw call; if that is not feasible, stop and ask.

**HARD RULE - never modify `scripts/eddy-tooling`.** It comes from Eddy as-is, and a scaffold update replaces it with the release's copy. To change what a tooling command does, declare a patch for the `drevops/eddy-tooling` package in a `composer.dev.json` in the project root. To hold the project on other tooling releases, change the constraint in `scripts/.eddy-tooling-version`, which the first run of `scripts/eddy-tooling` writes, and commit the file.

Run each tool through its `ahoy` wrapper, never the binary directly:

- **PHPCS / PHPCBF**: `ahoy lint` / `ahoy lint-fix` - never `vendor/bin/phpcs` or `vendor/bin/phpcbf`.
- **PHPStan**: `ahoy lint`, and `ahoy phpstan-baseline` to regenerate `phpstan-baseline.neon` - never `vendor/bin/phpstan`.
- **Rector**: `ahoy lint` (dry-run) / `ahoy lint-fix` - never `vendor/bin/rector`.
- **Twig CS Fixer**: `ahoy lint` / `ahoy lint-fix` - never `vendor/bin/twig-cs-fixer`.
- **Composer Normalize**: `ahoy lint` / `ahoy lint-fix` - never `composer normalize` in the project root, which has no plugin installed.
- **SDC Devel**: `ahoy lint-sdc`, on a provisioned site - never `drush sdc-devel:validate`, which exits with code 0 whatever it finds.
- **ESLint / Stylelint**: `ahoy lint` / `ahoy lint-fix` - never `npx eslint` or `npx stylelint`.
- **CSpell**: `ahoy lint` - never `npx cspell`.
- **PHPUnit**: `ahoy test` / `ahoy test-unit` / `ahoy test-kernel` / `ahoy test-functional` - never `vendor/bin/phpunit`.
- **Jest**: `ahoy test-javascript` - never `npx jest`.
- **Drush**: `ahoy drush <command>` - never `build/vendor/bin/drush` directly.

### Build and Environment Management

**Using Ahoy:**
- `ahoy build` - Complete build process
- `ahoy assemble` - Assemble codebase
- `ahoy start` - Start development server
- `ahoy stop` - Stop development server
- `ahoy provision` - Provision Drupal site
- `ahoy reset` - Clean build directory, logs and installed tooling (aliases: `ahoy delete`, `ahoy destroy`)

### Code Quality

**Linting:**
- `ahoy lint` - Run all linting tools
- `ahoy lint-fix` - Auto-fix coding standards violations
- `ahoy lint-sdc` - Validate Single Directory Components on the provisioned site. `lint` leaves it out, because it needs a site
- `ahoy phpstan-baseline` - Regenerate the PHPStan baseline in `phpstan-baseline.neon`, which Drupal.org GitLab CI reads too

**Testing:**
- `ahoy test` - Run all tests
- `ahoy test-unit` - Run unit tests only
- `ahoy test-kernel` - Run kernel tests only
- `ahoy test-functional` - Run functional tests only
- `ahoy test-functional-javascript` - Run FunctionalJavascript tests (uses the local Chrome by default; set `WEBDRIVER_BACKEND=selenium` for Docker)
- `ahoy test-javascript` - Run JavaScript unit tests with Jest (alias: `ahoy test-js`)
- `ahoy browser-start` - Start the browser for FunctionalJavascript tests (local Chrome by default; set `WEBDRIVER_BACKEND=selenium` for Docker)
- `ahoy browser-stop` - Stop the browser

### Drupal Commands

- `ahoy drush <command>` - Run Drush commands
- `ahoy login` - Get one-time login link

### Diagnostics

- `ahoy info` - Print a read-only summary of PHP/Drupal/Composer/Drush/Node/npm and tooling versions, webserver host/port (with source), site URL, XDebug state, WebDriver port, build directory, database path, active profile and the tooling files that the project commits or `assemble` generates. (alias: `ahoy describe`)

## Project Structure

**Key Directories:**
- `src/` - Extension source code (services, forms, etc.)
- `tests/src/` - PHPUnit tests (Unit/, Kernel/, Functional/)
- `config/schema/` - Configuration schema definitions
- `build/` - Assembled Drupal codebase (symlinked extension)
- `vendor/` - The installed `drevops/eddy-tooling` package, whose commands (`vendor/bin/eddy-*`) assemble, start, provision and deploy the extension. Not committed and not part of the extension
- `scripts/eddy-tooling` - Installs the tooling package into `vendor/`, from the releases that the constraint in `scripts/.eddy-tooling-version` allows, and records the newest release there when the file is missing. The command wrappers and CI run it before the tooling commands
- `scripts/` - Custom lifecycle hooks: post-assemble (`assemble-*.sh`), post-provision (`provision-*.sh`), post-start (`start-*.sh`), and pre-stop (`stop-*.sh`). Run automatically during each phase in lexicographic order; non-zero exit aborts the parent. Excluded from distribution archives via `.gitattributes`

## Architecture

- **Service-based architecture**: Main functionality in services registered via `*.services.yml`
- **Configuration-driven**: Uses Drupal configuration system with schema validation
- **Test coverage**: Unit, kernel, and functional test examples provided
- **Form integration**: Admin forms in `src/Form/` for configuration

## Environment Variables

- `DRUPAL_VERSION` - Target Drupal version (e.g., `11`, `12`, `__VERSION__`, `12@beta`). Defaults to the highest major in the `core_version_requirement` of the `.info.yml` file that has a stable release
- `WEBSERVER_HOST` - Development server host (default: localhost)
- `WEBSERVER_PORT` - Development server port. Auto-discovered from range 8000-8099 and written to `.env` if not already set
- `WEBDRIVER_BACKEND` - FunctionalJavascript WebDriver backend: `chromedriver` (default, drives the locally installed Chrome with no Docker) or `selenium` (Docker container)
- `WEBDRIVER_PORT` - Port for the WebDriver endpoint (both backends). Auto-discovered from 4444 and written to `.env` if not already set, so several projects can run FunctionalJavascript tests simultaneously. The endpoint in `phpunit.xml` is the default for port 4444; tests reach the resolved port because the FunctionalJavascript base class rewrites the port in `MINK_DRIVER_ARGS_WEBDRIVER` from this variable, so FunctionalJavascript tests must extend that base class (or export their own `MINK_DRIVER_ARGS_WEBDRIVER`)
- `WEBDRIVER_HOST` - Address the FunctionalJavascript browser uses to reach the PHP webserver. Defaults to `localhost` with `chromedriver`, and to `host.docker.internal` (macOS) or `172.17.0.1` (other systems) with `selenium`
- `WEBSERVER_WAIT_TIMEOUT` - Seconds that `start` waits for the development server to accept connections (default: 5)
- `DRUPAL_PROFILE` - Install profile that `provision` installs the site from (default: `standard`)
- `XDEBUG` - Set to `1` to start the development server with XDebug step-debugging
- `CLOUDFLARE_TUNNEL` - Set to `1` to expose the development server through a public Cloudflare quick tunnel. `start` writes the tunnel URL to `.env` as `TUNNEL_URL`
- `SDC_DEVEL_FAIL_LEVEL` - Least severe Single Directory Component finding that fails `vendor/bin/eddy-lint-sdc`: `emergency`, `alert`, `critical`, `error`, `warning`, `notice`, `info` or `debug`. Defaults to `warning`
- `LOGIN_QRCODE` - Set to `1` to also render the `login` link as a terminal QR code (needs `qrencode`)
- `GITHUB_TOKEN` - GitHub API token to avoid rate limits
- `DEBUG` - Set to `1` to stream the full output of the underlying commands (Composer, npm, Drush). By default this output is suppressed and shown only when a command fails

## Development Workflow

1. Build environment: `ahoy build`
2. Develop Force Crystal code in `src/`
3. Check standards: `ahoy lint`
4. Run tests: `ahoy test`
5. Access site at the URL that `ahoy info` reports

## Code Quality Tools

The `drevops/eddy-tooling` package supplies the configuration file of each tool, and `assemble` copies it into `build/`. A file in the project root replaces the tooling's copy as a whole.

To change a file, run `ahoy eject <file>` to copy the tooling's version into the project root, edit the copy, then run `assemble` again. `ahoy info` lists the files that the project commits and the files that `assemble` generates.

- **CSpell**: Spell checking across the codebase (project words in `.cspell-project-words.txt`, which the tooling supplies until the project ejects it)
- **PHPCS**: Drupal, DrupalPractice, DrevOps and PHPCompatibility standards
- **PHPStan**: Static analysis with Drupal extensions (baseline at `phpstan-baseline.neon`)
- **Rector**: Automated refactoring and deprecation fixes
- **Twig CS Fixer**: Twig template formatting
- **Composer Normalize**: Key order and formatting of the extension's `composer.json`, through the `ergebnis/composer-normalize` plugin installed in `build/`
- **SDC Devel**: Single Directory Component validation of the `*.component.yml` definitions and Twig templates in `components/`, on the provisioned site
- **ESLint**: JavaScript and YAML linting, with Prettier formatting of JavaScript
- **Stylelint**: CSS linting

## CI/CD Support

- **GitHub Actions**: `.github/workflows/test.yml` and deployment
- **Matrix testing**:
  - Drupal 11 on PHP 8.3-8.5
  - Drupal 12 on PHP 8.5
- **Coverage comment**: The `comment-coverage` job of `test.yml` posts the PHPUnit coverage of every test job as 1 comment on each pull request from the repository. Set the `CI_CODE_COVERAGE_PR_COMMENT_SKIP` repository variable to `1` to turn it off
- **Automated deployment**: Mirror to Drupal.org after CI passes, for branches and for version tags on the default branch and the major branches. Version tags deploy through the `release` environment, with required reviewers, and the default branch and the `.x` branches through `canary`. Both environments hold the `DEPLOY_*` secrets and allow only the default branch and the major branches, so pull request jobs can't read them
- **Audit**: `.github/workflows/audit.yml` uploads OpenSSF Scorecard, CodeQL and Semgrep results to code scanning
- **Release notes**: `.github/workflows/draft-release-notes.yml` keeps a draft release with the merged pull requests, through Release Drafter (config at `.github/release-drafter.yml`)
- **Pull request assignment**: `.github/workflows/assign-author.yml` assigns each pull request without an assignee to its author
- **Pull request template**: `.github/PULL_REQUEST_TEMPLATE.md` prefills the description of a new pull request
- **Workflow permissions**: Every workflow starts from `permissions: {}` and grants each job only what it needs
- **Releases**: `RELEASING.md` describes the release flow and `SECURITY.md` the security policy

## Important Notes

- The `build/` directory contains the assembled Drupal site
- Extension files are symlinked from root into `build/web/modules/custom/`
- `assemble` links each top-level file and directory of the project on its own, apart from `build/`, `vendor/` and names that start with a dot, so a top-level entry added after the build, such as a new `components/` or `templates/` directory, stays invisible to Drupal until `assemble`, `start` and `provision` run again. `assemble` replaces `build/`, including the site's `settings.php`, so `provision` reinstalls the site in a fresh database
- SQLite database created in `build/site_force_crystal.sqlite`, so `assemble` and `reset` remove it with the build
- The PHP and JavaScript quality tools run from within the `build/` directory
- CSpell runs from the project root

## Agent skills

The `drevops/eddy-tooling` package ships the skills below in `vendor/drevops/eddy-tooling/skills/`, so they match the tooling release that the project installs. Read the skill's `SKILL.md` there and follow its steps.

When `vendor/` has no such file, such as in a fresh clone, run `ahoy info` first, which installs the tooling. When the file is still missing, the tooling release that `scripts/.eddy-tooling-version` allows predates the skill: tell the user.

### Updating the scaffold

When the user asks to update this project's scaffold (e.g. "update scaffold" or "update Eddy"), follow `vendor/drevops/eddy-tooling/skills/update-consumer-eddy/SKILL.md`.

### README

When the user asks to write, fill in or restructure the README (e.g. "update the README"), follow `vendor/drevops/eddy-tooling/skills/update-readme/SKILL.md`. It fills in each section from the extension's code, in the structure that the Drupal.org project page copies.

### Drupal.org project page

When the user asks to write or update the extension's Drupal.org project page (e.g. "update the Drupal.org project page"), follow `vendor/drevops/eddy-tooling/skills/create-drupalorg-project-page/SKILL.md`. It copies the README into the page body and writes it to `.artifacts/drupalorg-project-page.html` for you to paste into the project's description on Drupal.org.
