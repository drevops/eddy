# AGENTS.md

This file provides guidance to AI agents when working with code in this repository.

## Overview

<!-- #;< META -->
This is a Drupal extension scaffold template for creating contributed modules or themes. The installer at `https://eddy.drevops.com/install` turns the example extension below into yours.

<!-- #;> META -->
Your Extension (`your_extension`) is a Drupal module. The project provides a complete development environment with CI configuration, testing setup, and deployment automation for publishing to Drupal.org.

## Development Commands
<!-- #;< DEV_COMMAND_WRAPPER -->

**HARD RULE - use the provided command wrappers, never the tool binaries directly.** When `make` or `ahoy` exposes a command for a task, use that command; do not call the underlying binary directly. Each wrapper runs the tool where CI runs it, in `build/` for most tools, with the config, plugins, and environment that CI uses, so a raw invocation from the repository root silently diverges from CI - it can pass locally while CI fails (or vice versa), or crash outright when a relative path resolves against the wrong directory. If no wrapped command covers what you need, extend the `make` or `ahoy` target rather than making a one-off raw call; if that is not feasible, stop and ask.
<!-- #;> DEV_COMMAND_WRAPPER -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->

**HARD RULE - run each tool exactly as `CONTRIBUTING.md` shows.** This project has no command wrapper, so the commands below run directly. Most tools run from `build/`, which holds the config, plugins, and environment that CI uses, so a raw invocation from the repository root silently diverges from CI - it can pass locally while CI fails (or vice versa), or crash outright when a relative path resolves against the wrong directory.
<!-- #;> DEV_NO_COMMAND_WRAPPER -->

**HARD RULE - never modify `scripts/eddy-tooling`.** It comes from Eddy as-is, and a scaffold update replaces it with the release's copy. To change what a tooling command does, declare a patch for the `drevops/eddy-tooling` package in a `composer.dev.json` in the project root. To hold the project on other tooling releases, change the constraint in `scripts/.eddy-tooling-version`, which the first run of `scripts/eddy-tooling` writes, and commit the file.
<!-- #;< DEV_MAKEFILE -->

Run each tool through its `make` wrapper, never the binary directly:

<!-- #;< DEV_PHPCS -->
- **PHPCS / PHPCBF**: `make lint` / `make lint-fix` - never `vendor/bin/phpcs` or `vendor/bin/phpcbf`.
<!-- #;> DEV_PHPCS -->
<!-- #;< DEV_PHPSTAN -->
- **PHPStan**: `make lint`, and `make phpstan-baseline` to regenerate `phpstan-baseline.neon` - never `vendor/bin/phpstan`.
<!-- #;> DEV_PHPSTAN -->
<!-- #;< DEV_RECTOR -->
- **Rector**: `make lint` (dry-run) / `make lint-fix` - never `vendor/bin/rector`.
<!-- #;> DEV_RECTOR -->
<!-- #;< DEV_TWIGCS -->
- **Twig CS Fixer**: `make lint` / `make lint-fix` - never `vendor/bin/twig-cs-fixer`.
<!-- #;> DEV_TWIGCS -->
<!-- #;< DEV_TWIGSTAN -->
- **TwigStan**: `make lint` - never `vendor/bin/twigstan`.
<!-- #;> DEV_TWIGSTAN -->
<!-- #;< DEV_COMPOSER_NORMALIZE -->
- **Composer Normalize**: `make lint` / `make lint-fix` - never `composer normalize` in the project root, which has no plugin installed.
<!-- #;> DEV_COMPOSER_NORMALIZE -->
<!-- #;< DEV_SDC -->
- **SDC Devel**: `make lint-sdc`, on a provisioned site - never `drush sdc-devel:validate`, which exits with code 0 whatever it finds.
<!-- #;> DEV_SDC -->
<!-- #;< DEV_NODEJS_LINT -->
- **ESLint / Stylelint**: `make lint` / `make lint-fix` - never `npx eslint` or `npx stylelint`.
<!-- #;> DEV_NODEJS_LINT -->
<!-- #;< DEV_CSPELL -->
- **CSpell**: `make lint` - never `npx cspell`.
<!-- #;> DEV_CSPELL -->
<!-- #;< DEV_PHPUNIT -->
- **PHPUnit**: `make test` / `make test-unit` / `make test-kernel` / `make test-functional` - never `vendor/bin/phpunit`.
<!-- #;> DEV_PHPUNIT -->
<!-- #;< DEV_JEST -->
- **Jest**: `make test-javascript` - never `npx jest`.
<!-- #;> DEV_JEST -->
- **Drush**: `make drush <command>` - never `build/vendor/bin/drush` directly.
<!-- #;> DEV_MAKEFILE -->
<!-- #;< DEV_AHOY -->

Run each tool through its `ahoy` wrapper, never the binary directly:

<!-- #;< DEV_PHPCS -->
- **PHPCS / PHPCBF**: `ahoy lint` / `ahoy lint-fix` - never `vendor/bin/phpcs` or `vendor/bin/phpcbf`.
<!-- #;> DEV_PHPCS -->
<!-- #;< DEV_PHPSTAN -->
- **PHPStan**: `ahoy lint`, and `ahoy phpstan-baseline` to regenerate `phpstan-baseline.neon` - never `vendor/bin/phpstan`.
<!-- #;> DEV_PHPSTAN -->
<!-- #;< DEV_RECTOR -->
- **Rector**: `ahoy lint` (dry-run) / `ahoy lint-fix` - never `vendor/bin/rector`.
<!-- #;> DEV_RECTOR -->
<!-- #;< DEV_TWIGCS -->
- **Twig CS Fixer**: `ahoy lint` / `ahoy lint-fix` - never `vendor/bin/twig-cs-fixer`.
<!-- #;> DEV_TWIGCS -->
<!-- #;< DEV_TWIGSTAN -->
- **TwigStan**: `ahoy lint` - never `vendor/bin/twigstan`.
<!-- #;> DEV_TWIGSTAN -->
<!-- #;< DEV_COMPOSER_NORMALIZE -->
- **Composer Normalize**: `ahoy lint` / `ahoy lint-fix` - never `composer normalize` in the project root, which has no plugin installed.
<!-- #;> DEV_COMPOSER_NORMALIZE -->
<!-- #;< DEV_SDC -->
- **SDC Devel**: `ahoy lint-sdc`, on a provisioned site - never `drush sdc-devel:validate`, which exits with code 0 whatever it finds.
<!-- #;> DEV_SDC -->
<!-- #;< DEV_NODEJS_LINT -->
- **ESLint / Stylelint**: `ahoy lint` / `ahoy lint-fix` - never `npx eslint` or `npx stylelint`.
<!-- #;> DEV_NODEJS_LINT -->
<!-- #;< DEV_CSPELL -->
- **CSpell**: `ahoy lint` - never `npx cspell`.
<!-- #;> DEV_CSPELL -->
<!-- #;< DEV_PHPUNIT -->
- **PHPUnit**: `ahoy test` / `ahoy test-unit` / `ahoy test-kernel` / `ahoy test-functional` - never `vendor/bin/phpunit`.
<!-- #;> DEV_PHPUNIT -->
<!-- #;< DEV_JEST -->
- **Jest**: `ahoy test-javascript` - never `npx jest`.
<!-- #;> DEV_JEST -->
- **Drush**: `ahoy drush <command>` - never `build/vendor/bin/drush` directly.
<!-- #;> DEV_AHOY -->

### Build and Environment Management
<!-- #;< DEV_MAKEFILE -->

**Using Make:**
- `make build` - Complete build (assemble → start → provision)
- `make assemble` - Assemble codebase with dependencies
- `make start` - Start PHP development server
- `make stop` - Stop development server
- `make provision` - Install/provision Drupal site
- `make reset` - Clean build directory, logs and installed tooling (aliases: `make delete`, `make destroy`)
<!-- #;> DEV_MAKEFILE -->
<!-- #;< DEV_AHOY -->

**Using Ahoy:**
- `ahoy build` - Complete build process
- `ahoy assemble` - Assemble codebase
- `ahoy start` - Start development server
- `ahoy stop` - Stop development server
- `ahoy provision` - Provision Drupal site
- `ahoy reset` - Clean build directory, logs and installed tooling (aliases: `ahoy delete`, `ahoy destroy`)
<!-- #;> DEV_AHOY -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->

- `scripts/eddy-tooling` - Install the tooling commands into `vendor/bin/`. Run it before the commands below
- `vendor/bin/eddy-assemble` - Assemble codebase with dependencies
- `vendor/bin/eddy-start` - Start PHP development server
- `vendor/bin/eddy-stop` - Stop development server
- `vendor/bin/eddy-provision` - Install/provision Drupal site
<!-- #;> DEV_NO_COMMAND_WRAPPER -->

### Code Quality
<!-- #;< DEV_COMMAND_WRAPPER -->

**Linting:**
<!-- #;< DEV_MAKEFILE -->
- `make lint` - Run all linting tools
- `make lint-fix` - Auto-fix coding standards violations
<!-- #;< DEV_SDC -->
- `make lint-sdc` - Validate Single Directory Components on the provisioned site. `lint` leaves it out, because it needs a site
<!-- #;> DEV_SDC -->
<!-- #;< DEV_PHPSTAN -->
- `make phpstan-baseline` - Regenerate the PHPStan baseline in `phpstan-baseline.neon`, which Drupal.org GitLab CI reads too
<!-- #;> DEV_PHPSTAN -->
<!-- #;> DEV_MAKEFILE -->
<!-- #;< DEV_AHOY -->
- `ahoy lint` - Run all linting tools
- `ahoy lint-fix` - Auto-fix coding standards violations
<!-- #;< DEV_SDC -->
- `ahoy lint-sdc` - Validate Single Directory Components on the provisioned site. `lint` leaves it out, because it needs a site
<!-- #;> DEV_SDC -->
<!-- #;< DEV_PHPSTAN -->
- `ahoy phpstan-baseline` - Regenerate the PHPStan baseline in `phpstan-baseline.neon`, which Drupal.org GitLab CI reads too
<!-- #;> DEV_PHPSTAN -->
<!-- #;> DEV_AHOY -->

**Testing:**
<!-- #;< DEV_MAKEFILE -->
- `make test` - Run all tests
<!-- #;< DEV_PHPUNIT -->
- `make test-unit` - Run unit tests only
- `make test-kernel` - Run kernel tests only
- `make test-functional` - Run functional tests only
<!-- #;> DEV_PHPUNIT -->
<!-- #;< DEV_FUNCTIONAL_JAVASCRIPT -->
- `make test-functional-javascript` - Run FunctionalJavascript tests (uses the local Chrome by default; set `WEBDRIVER_BACKEND=selenium` for Docker)
<!-- #;> DEV_FUNCTIONAL_JAVASCRIPT -->
<!-- #;< DEV_JEST -->
- `make test-javascript` - Run JavaScript unit tests with Jest (alias: `make test-js`)
<!-- #;> DEV_JEST -->
<!-- #;< DEV_FUNCTIONAL_JAVASCRIPT -->
- `make browser-start` - Start the browser for FunctionalJavascript tests (local Chrome by default; set `WEBDRIVER_BACKEND=selenium` for Docker)
- `make browser-stop` - Stop the browser
<!-- #;> DEV_FUNCTIONAL_JAVASCRIPT -->
<!-- #;> DEV_MAKEFILE -->
<!-- #;< DEV_AHOY -->
- `ahoy test` - Run all tests
<!-- #;< DEV_PHPUNIT -->
- `ahoy test-unit` - Run unit tests only
- `ahoy test-kernel` - Run kernel tests only
- `ahoy test-functional` - Run functional tests only
<!-- #;> DEV_PHPUNIT -->
<!-- #;< DEV_FUNCTIONAL_JAVASCRIPT -->
- `ahoy test-functional-javascript` - Run FunctionalJavascript tests (uses the local Chrome by default; set `WEBDRIVER_BACKEND=selenium` for Docker)
<!-- #;> DEV_FUNCTIONAL_JAVASCRIPT -->
<!-- #;< DEV_JEST -->
- `ahoy test-javascript` - Run JavaScript unit tests with Jest (alias: `ahoy test-js`)
<!-- #;> DEV_JEST -->
<!-- #;< DEV_FUNCTIONAL_JAVASCRIPT -->
- `ahoy browser-start` - Start the browser for FunctionalJavascript tests (local Chrome by default; set `WEBDRIVER_BACKEND=selenium` for Docker)
- `ahoy browser-stop` - Stop the browser
<!-- #;> DEV_FUNCTIONAL_JAVASCRIPT -->
<!-- #;> DEV_AHOY -->
<!-- #;> DEV_COMMAND_WRAPPER -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->

Run the linters and the tests with the commands that `CONTRIBUTING.md` lists.
<!-- #;> DEV_NO_COMMAND_WRAPPER -->

### Drupal Commands

<!-- #;< DEV_MAKEFILE -->
- `make drush <command>` - Run Drush commands. Put `--` before the arguments when they include an option, such as `make drush -- config:get system.site --format=json`, because `make` reads an option on its command line as its own. An argument can't hold a space or name a `make` target, such as `help`, unless it's an option value joined with `=`
- `make login` - Get one-time login link
<!-- #;> DEV_MAKEFILE -->
<!-- #;< DEV_AHOY -->
- `ahoy drush <command>` - Run Drush commands
- `ahoy login` - Get one-time login link
<!-- #;> DEV_AHOY -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->
- `build/vendor/bin/drush -l "$(vendor/bin/eddy-info site-url)" <command>` - Run Drush commands
- `vendor/bin/eddy-login` - Get one-time login link
<!-- #;> DEV_NO_COMMAND_WRAPPER -->

### Diagnostics

<!-- #;< DEV_MAKEFILE -->
- `make info` - Print a read-only summary of PHP/Drupal/Composer/Drush/Node/npm and tooling versions, webserver host/port (with source), site URL, XDebug state, WebDriver port, build directory, database path, active profile and the tooling files that the project commits or `assemble` generates. (alias: `make describe`)
<!-- #;> DEV_MAKEFILE -->
<!-- #;< DEV_AHOY -->
- `ahoy info` - Print a read-only summary of PHP/Drupal/Composer/Drush/Node/npm and tooling versions, webserver host/port (with source), site URL, XDebug state, WebDriver port, build directory, database path, active profile and the tooling files that the project commits or `assemble` generates. (alias: `ahoy describe`)
<!-- #;> DEV_AHOY -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->
- `vendor/bin/eddy-info` - Print a read-only summary of PHP/Drupal/Composer/Drush/Node/npm and tooling versions, webserver host/port (with source), site URL, XDebug state, WebDriver port, build directory, database path, active profile and the tooling files that the project commits or `assemble` generates.
<!-- #;> DEV_NO_COMMAND_WRAPPER -->

## Project Structure

**Key Directories:**
<!-- #;< EXTENSION_MODULE -->
- `src/` - Extension source code (services, forms, etc.)
<!-- #;< DEV_PHPUNIT -->
- `tests/src/` - PHPUnit tests (Unit/, Kernel/, Functional/)
<!-- #;> DEV_PHPUNIT -->
- `config/schema/` - Configuration schema definitions
<!-- #;> EXTENSION_MODULE -->
<!-- #;< EXTENSION_THEME -->
- `css/` and `js/` - Stylesheets and JavaScript behaviors of the theme's global library
<!-- #;< DEV_PHPUNIT -->
- `tests/src/` - PHPUnit tests (Unit/, FunctionalJavascript/)
<!-- #;> DEV_PHPUNIT -->
<!-- #;> EXTENSION_THEME -->
- `build/` - Assembled Drupal codebase (symlinked extension)
- `vendor/` - The installed `drevops/eddy-tooling` package, whose commands (`vendor/bin/eddy-*`) assemble, start, provision and deploy the extension. Not committed and not part of the extension
- `scripts/eddy-tooling` - Installs the tooling package into `vendor/`, from the releases that the constraint in `scripts/.eddy-tooling-version` allows, and records the newest release there when the file is missing. The command wrappers and CI run it before the tooling commands
- `scripts/` - Custom lifecycle hooks: post-assemble (`assemble-*.sh`), post-provision (`provision-*.sh`), post-start (`start-*.sh`), and pre-stop (`stop-*.sh`). Run automatically during each phase in lexicographic order; non-zero exit aborts the parent. Excluded from distribution archives via `.gitattributes`

<!-- #;< META -->
**Template Files (before installation):**
- `your_extension.*` - Template extension files
- `YourExtensionService.php` - Main service class template

<!-- #;> META -->
## Architecture

<!-- #;< EXTENSION_MODULE -->
- **Service-based architecture**: Main functionality in services registered via `*.services.yml`
- **Configuration-driven**: Uses Drupal configuration system with schema validation
<!-- #;< DEV_PHPUNIT -->
- **Test coverage**: Unit, kernel, and functional test examples provided
<!-- #;> DEV_PHPUNIT -->
- **Form integration**: Admin forms in `src/Form/` for configuration
<!-- #;> EXTENSION_MODULE -->
<!-- #;< EXTENSION_THEME -->
- **No base theme**: `base theme: false`, so Drupal's default templates render every page until the theme overrides them in `templates/`
- **Theme hooks**: `your_extension.theme` adds a `div[data-your-extension-time]` element to every page, which `js/your_extension.js` fills with the page load time
- **Global library**: The `libraries` key in `your_extension.info.yml` attaches the `global` library from `your_extension.libraries.yml` to every page
<!-- #;< DEV_PHPUNIT -->
- **Test coverage**: Unit test example for the theme hooks provided, plus a FunctionalJavascript smoke test example with the theme installed as the default theme
<!-- #;> DEV_PHPUNIT -->
<!-- #;> EXTENSION_THEME -->

## Environment Variables

- `DRUPAL_VERSION` - Target Drupal version (e.g., `11`, `12`, `11.4.0`, `12@beta`). Defaults to the highest major in the `core_version_requirement` of the `.info.yml` file that has a stable release
- `WEBSERVER_HOST` - Development server host (default: localhost)
- `WEBSERVER_PORT` - Development server port. Auto-discovered from range 8000-8099 and written to `.env` if not already set
<!-- #;< DEV_FUNCTIONAL_JAVASCRIPT -->
- `WEBDRIVER_BACKEND` - FunctionalJavascript WebDriver backend: `chromedriver` (default, drives the locally installed Chrome with no Docker) or `selenium` (Docker container)
- `WEBDRIVER_PORT` - Port for the WebDriver endpoint (both backends). Auto-discovered from 4444 and written to `.env` if not already set, so several projects can run FunctionalJavascript tests simultaneously. The endpoint in `phpunit.xml` is the default for port 4444; tests reach the resolved port because the FunctionalJavascript base class rewrites the port in `MINK_DRIVER_ARGS_WEBDRIVER` from this variable, so FunctionalJavascript tests must extend that base class (or export their own `MINK_DRIVER_ARGS_WEBDRIVER`)
- `WEBDRIVER_HOST` - Address the FunctionalJavascript browser uses to reach the PHP webserver. Defaults to `localhost` with `chromedriver`, and to `host.docker.internal` (macOS) or `172.17.0.1` (other systems) with `selenium`
<!-- #;> DEV_FUNCTIONAL_JAVASCRIPT -->
- `WEBSERVER_WAIT_TIMEOUT` - Seconds that `start` waits for the development server to accept connections (default: 5)
- `DRUPAL_PROFILE` - Install profile that `provision` installs the site from (default: `standard`)
- `XDEBUG` - Set to `1` to start the development server with XDebug step-debugging
- `CLOUDFLARE_TUNNEL` - Set to `1` to expose the development server through a public Cloudflare quick tunnel. The tunnel opens after a site is installed, and its URL goes to `.env` as `TUNNEL_URL`
<!-- #;< DEV_SDC -->
- `SDC_DEVEL_FAIL_LEVEL` - Least severe Single Directory Component finding that fails `vendor/bin/eddy-lint-sdc`: `emergency`, `alert`, `critical`, `error`, `warning`, `notice`, `info` or `debug`. Defaults to `warning`
<!-- #;> DEV_SDC -->
<!-- #;< DEV_COMMAND_WRAPPER -->
- `LOGIN_QRCODE` - Set to `1` to also render the `login` link as a terminal QR code (needs `qrencode`)
<!-- #;> DEV_COMMAND_WRAPPER -->
- `GITHUB_TOKEN` - GitHub API token to avoid rate limits
- `DEBUG` - Set to `1` to stream the full output of the underlying commands (Composer, npm, Drush). By default this output is suppressed and shown only when a command fails

## Development Workflow

<!-- #;< META -->
Run `curl -fsSL https://eddy.drevops.com/install > install.php && php install.php` once, from the root of a fresh copy of the template, to turn it into your extension. The script deletes itself when it finishes, unless you answer no to "Remove this script". Then:

<!-- #;> META -->
<!-- #;< DEV_COMMAND_WRAPPER -->
1. Build environment: `make build` or `ahoy build`
<!-- #;> DEV_COMMAND_WRAPPER -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->
1. Build environment: `scripts/eddy-tooling`, then `vendor/bin/eddy-assemble`, `vendor/bin/eddy-start` and `vendor/bin/eddy-provision`
<!-- #;> DEV_NO_COMMAND_WRAPPER -->
<!-- #;< EXTENSION_MODULE -->
2. Develop your extension code in `src/`
<!-- #;> EXTENSION_MODULE -->
<!-- #;< EXTENSION_THEME -->
2. Develop your theme: Twig templates in `templates/`, hooks in `your_extension.theme`, styles in `css/` and behaviors in `js/`
<!-- #;> EXTENSION_THEME -->
<!-- #;< DEV_COMMAND_WRAPPER -->
3. Check standards: `make lint` or `ahoy lint`
4. Run tests: `make test` or `ahoy test`
5. Access site at the URL that `make info` or `ahoy info` reports
<!-- #;> DEV_COMMAND_WRAPPER -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->
3. Check standards: run the linters that `CONTRIBUTING.md` lists
4. Run tests: run the tests that `CONTRIBUTING.md` lists
5. Access site at the URL that `vendor/bin/eddy-info site-url` prints
<!-- #;> DEV_NO_COMMAND_WRAPPER -->

## Code Quality Tools

The `drevops/eddy-tooling` package supplies the configuration file of each tool, and `assemble` copies it into `build/`. A file in the project root replaces the tooling's copy as a whole.
<!-- #;< DEV_COMMAND_WRAPPER -->

To change a file, run `make eject <file>` or `ahoy eject <file>` to copy the tooling's version into the project root, edit the copy, then run `assemble` again. `make info` or `ahoy info` lists the files that the project commits and the files that `assemble` generates.
<!-- #;> DEV_COMMAND_WRAPPER -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->

To change a file, run `vendor/bin/eddy-eject <file>` to copy the tooling's version into the project root, edit the copy, then run `assemble` again. `vendor/bin/eddy-info` lists the files that the project commits and the files that `assemble` generates.
<!-- #;> DEV_NO_COMMAND_WRAPPER -->

<!-- #;< DEV_CSPELL -->
- **CSpell**: Spell checking across the codebase (project words in `.cspell-project-words.txt`, which the tooling supplies until the project ejects it)
<!-- #;> DEV_CSPELL -->
<!-- #;< DEV_PHPCS -->
- **PHPCS**: Drupal, DrupalPractice, DrevOps and PHPCompatibility standards
<!-- #;> DEV_PHPCS -->
<!-- #;< DEV_PHPSTAN -->
- **PHPStan**: Static analysis with Drupal extensions (baseline at `phpstan-baseline.neon`)
<!-- #;> DEV_PHPSTAN -->
<!-- #;< DEV_RECTOR -->
- **Rector**: Automated refactoring and deprecation fixes
<!-- #;> DEV_RECTOR -->
<!-- #;< DEV_TWIGCS -->
- **Twig CS Fixer**: Twig template formatting
<!-- #;> DEV_TWIGCS -->
<!-- #;< DEV_TWIGSTAN -->
- **TwigStan**: Static analysis of the Twig templates that declare their variables in a `{% types %}` tag. Add the tag to a template to have it analyzed
<!-- #;> DEV_TWIGSTAN -->
<!-- #;< DEV_COMPOSER_NORMALIZE -->
- **Composer Normalize**: Key order and formatting of the extension's `composer.json`, through the `ergebnis/composer-normalize` plugin installed in `build/`
<!-- #;> DEV_COMPOSER_NORMALIZE -->
<!-- #;< DEV_SDC -->
- **SDC Devel**: Single Directory Component validation of the `*.component.yml` definitions and Twig templates in `components/`, on the provisioned site
<!-- #;> DEV_SDC -->
<!-- #;< DEV_ESLINT -->
- **ESLint**: JavaScript and YAML linting, with Prettier formatting of JavaScript
<!-- #;> DEV_ESLINT -->
<!-- #;< DEV_STYLELINT -->
- **Stylelint**: CSS linting
<!-- #;> DEV_STYLELINT -->

## CI/CD Support

- **GitHub Actions**: `.github/workflows/test.yml` and deployment
- **Matrix testing**:
<!-- #;< DRUPAL_11 -->
  - Drupal 11 on PHP 8.3-8.5
<!-- #;> DRUPAL_11 -->
<!-- #;< DRUPAL_12 -->
  - Drupal 12 on PHP 8.5
<!-- #;> DRUPAL_12 -->
- **Automated deployment**: Mirror to Drupal.org after CI passes, for branches and for version tags on the default branch and the major branches. Version tags deploy through the `release` environment, with required reviewers, and the default branch and the `.x` branches through `canary`. Both environments hold the `DEPLOY_*` secrets and allow only the default branch and the major branches, so pull request jobs can't read them
<!-- #;< DEV_AUDIT -->
- **Audit**: `.github/workflows/audit.yml` uploads OpenSSF Scorecard, CodeQL and Semgrep results to code scanning
<!-- #;> DEV_AUDIT -->
<!-- #;< DEV_RELEASE_DRAFTER -->
- **Release notes**: `.github/workflows/draft-release-notes.yml` keeps a draft release with the merged pull requests, through Release Drafter (config at `.github/release-drafter.yml`)
<!-- #;> DEV_RELEASE_DRAFTER -->
<!-- #;< DEV_ASSIGN_AUTHOR -->
- **Pull request assignment**: `.github/workflows/assign-author.yml` assigns each pull request without an assignee to its author
<!-- #;> DEV_ASSIGN_AUTHOR -->
<!-- #;< DEV_PR_TEMPLATE -->
- **Pull request template**: `.github/PULL_REQUEST_TEMPLATE.md` prefills the description of a new pull request
<!-- #;> DEV_PR_TEMPLATE -->
- **Workflow permissions**: Every workflow starts from `permissions: {}` and grants each job only what it needs
- **Releases**: `RELEASING.md` describes the release flow and `SECURITY.md` the security policy

## Important Notes

- The `build/` directory contains the assembled Drupal site
- Extension files are symlinked from root into `build/web/modules/custom/` (module) or `build/web/themes/custom/` (theme)
- `assemble` links each top-level file and directory of the project on its own, apart from `build/`, `vendor/` and names that start with a dot, so a top-level entry added after the build, such as a new `components/` or `templates/` directory, stays invisible to Drupal until `assemble`, `start` and `provision` run again. `assemble` replaces `build/`, including the site's `settings.php`, so `provision` reinstalls the site in a fresh database
- SQLite database created in `build/site_[EXTENSION_NAME].sqlite`, so `assemble` and `reset` remove it with the build
- The PHP and JavaScript quality tools run from within the `build/` directory
<!-- #;< DEV_CSPELL -->
- CSpell runs from the project root
<!-- #;> DEV_CSPELL -->

## Agent skills

The `drevops/eddy-tooling` package ships the skills below in `vendor/drevops/eddy-tooling/skills/`, so they match the tooling release that the project installs. Read the skill's `SKILL.md` there and follow its steps.

<!-- #;< DEV_COMMAND_WRAPPER -->
When `vendor/` has no such file, such as in a fresh clone, run `make info` or `ahoy info` first, which installs the tooling. When the file is still missing, the tooling release that `scripts/.eddy-tooling-version` allows predates the skill: tell the user.
<!-- #;> DEV_COMMAND_WRAPPER -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->
When `vendor/` has no such file, such as in a fresh clone, run `php scripts/eddy-tooling` first, which installs the tooling. When the file is still missing, the tooling release that `scripts/.eddy-tooling-version` allows predates the skill: tell the user.
<!-- #;> DEV_NO_COMMAND_WRAPPER -->

### Updating the scaffold

When the user asks to update this project's scaffold (e.g. "update scaffold" or "update Eddy"), follow `vendor/drevops/eddy-tooling/skills/update-consumer-eddy/SKILL.md`.

### README

When the user asks to write, fill in or restructure the README (e.g. "update the README"), follow `vendor/drevops/eddy-tooling/skills/update-readme/SKILL.md`. It fills in each section from the extension's code, in the structure that the Drupal.org project page copies.

### Drupal.org project page

When the user asks to write or update the extension's Drupal.org project page (e.g. "update the Drupal.org project page"), follow `vendor/drevops/eddy-tooling/skills/create-drupalorg-project-page/SKILL.md`. It copies the README into the page body and writes it to `.artifacts/drupalorg-project-page.html` for you to paste into the project's description on Drupal.org.
