@@ -8,26 +8,28 @@
 
 ## Development Commands
 
-**HARD RULE - use the provided command wrappers, never the tool binaries directly.** When `ahoy` exposes a command for a task, use that command; do not call the underlying binary directly. Each wrapper runs the tool where CI runs it, in `build/` for most tools, with the config, plugins, and environment that CI uses, so a raw invocation from the repository root silently diverges from CI - it can pass locally while CI fails (or vice versa), or crash outright when a relative path resolves against the wrong directory. If no wrapped command covers what you need, extend the `ahoy` target rather than making a one-off raw call; if that is not feasible, stop and ask.
+**HARD RULE - use the provided command wrappers, never the tool binaries directly.** When `make` or `ahoy` exposes a command for a task, use that command; do not call the underlying binary directly. Each wrapper runs the tool where CI runs it, in `build/` for most tools, with the config, plugins, and environment that CI uses, so a raw invocation from the repository root silently diverges from CI - it can pass locally while CI fails (or vice versa), or crash outright when a relative path resolves against the wrong directory. If no wrapped command covers what you need, extend the `make` or `ahoy` target rather than making a one-off raw call; if that is not feasible, stop and ask.
 
 **HARD RULE - never modify `scripts/eddy-tooling`.** It comes from Eddy as-is, and a scaffold update replaces it with the release's copy. To change what a tooling command does, declare a patch for the `drevops/eddy-tooling` package in a `composer.dev.json` in the project root. To hold the project on other tooling releases, change the constraint in `scripts/.eddy-tooling-version`, which the first run of `scripts/eddy-tooling` writes, and commit the file.
 
+Run each tool through its `make` wrapper, never the binary directly:
+
+- **Drush**: `make drush <command>` - never `build/vendor/bin/drush` directly.
+
 Run each tool through its `ahoy` wrapper, never the binary directly:
 
-- **PHPCS / PHPCBF**: `ahoy lint` / `ahoy lint-fix` - never `vendor/bin/phpcs` or `vendor/bin/phpcbf`.
-- **PHPStan**: `ahoy lint`, and `ahoy phpstan-baseline` to regenerate `phpstan-baseline.neon` - never `vendor/bin/phpstan`.
-- **Rector**: `ahoy lint` (dry-run) / `ahoy lint-fix` - never `vendor/bin/rector`.
-- **Twig CS Fixer**: `ahoy lint` / `ahoy lint-fix` - never `vendor/bin/twig-cs-fixer`.
-- **Composer Normalize**: `ahoy lint` / `ahoy lint-fix` - never `composer normalize` in the project root, which has no plugin installed.
-- **SDC Devel**: `ahoy lint-sdc`, on a provisioned site - never `drush sdc-devel:validate`, which exits with code 0 whatever it finds.
-- **ESLint / Stylelint**: `ahoy lint` / `ahoy lint-fix` - never `npx eslint` or `npx stylelint`.
-- **CSpell**: `ahoy lint` - never `npx cspell`.
-- **PHPUnit**: `ahoy test` / `ahoy test-unit` / `ahoy test-kernel` / `ahoy test-functional` - never `vendor/bin/phpunit`.
-- **Jest**: `ahoy test-javascript` - never `npx jest`.
 - **Drush**: `ahoy drush <command>` - never `build/vendor/bin/drush` directly.
 
 ### Build and Environment Management
 
+**Using Make:**
+- `make build` - Complete build (assemble → start → provision)
+- `make assemble` - Assemble codebase with dependencies
+- `make start` - Start PHP development server
+- `make stop` - Stop development server
+- `make provision` - Install/provision Drupal site
+- `make reset` - Clean build directory, logs and installed tooling (aliases: `make delete`, `make destroy`)
+
 **Using Ahoy:**
 - `ahoy build` - Complete build process
 - `ahoy assemble` - Assemble codebase
@@ -39,35 +41,31 @@
 ### Code Quality
 
 **Linting:**
+- `make lint` - Run all linting tools
+- `make lint-fix` - Auto-fix coding standards violations
 - `ahoy lint` - Run all linting tools
 - `ahoy lint-fix` - Auto-fix coding standards violations
-- `ahoy lint-sdc` - Validate Single Directory Components on the provisioned site. `lint` leaves it out, because it needs a site
-- `ahoy phpstan-baseline` - Regenerate the PHPStan baseline in `phpstan-baseline.neon`, which Drupal.org GitLab CI reads too
 
 **Testing:**
+- `make test` - Run all tests
 - `ahoy test` - Run all tests
-- `ahoy test-unit` - Run unit tests only
-- `ahoy test-kernel` - Run kernel tests only
-- `ahoy test-functional` - Run functional tests only
-- `ahoy test-functional-javascript` - Run FunctionalJavascript tests (uses the local Chrome by default; set `WEBDRIVER_BACKEND=selenium` for Docker)
-- `ahoy test-javascript` - Run JavaScript unit tests with Jest (alias: `ahoy test-js`)
-- `ahoy browser-start` - Start the browser for FunctionalJavascript tests (local Chrome by default; set `WEBDRIVER_BACKEND=selenium` for Docker)
-- `ahoy browser-stop` - Stop the browser
 
 ### Drupal Commands
 
+- `make drush <command>` - Run Drush commands. Put `--` before the arguments when they include an option, such as `make drush -- config:get system.site --format=json`, because `make` reads an option on its command line as its own. An argument can't hold a space or name a `make` target, such as `help`, unless it's an option value joined with `=`
+- `make login` - Get one-time login link
 - `ahoy drush <command>` - Run Drush commands
 - `ahoy login` - Get one-time login link
 
 ### Diagnostics
 
-- `ahoy info` - Print a read-only summary of PHP/Drupal/Composer/Drush/Node/npm and tooling versions, webserver host/port (with source), site URL, XDebug state, WebDriver port, build directory, database path, active profile and the tooling files that the project commits or `assemble` generates. (alias: `ahoy describe`)
+- `make info` - Print a read-only summary of PHP/Drupal/Composer/Drush/Node/npm and tooling versions, webserver host/port (with source), site URL, XDebug state, build directory, database path, active profile and the tooling files that the project commits or `assemble` generates. (alias: `make describe`)
+- `ahoy info` - Print a read-only summary of PHP/Drupal/Composer/Drush/Node/npm and tooling versions, webserver host/port (with source), site URL, XDebug state, build directory, database path, active profile and the tooling files that the project commits or `assemble` generates. (alias: `ahoy describe`)
 
 ## Project Structure
 
 **Key Directories:**
 - `src/` - Extension source code (services, forms, etc.)
-- `tests/src/` - PHPUnit tests (Unit/, Kernel/, Functional/)
 - `config/schema/` - Configuration schema definitions
 - `build/` - Assembled Drupal codebase (symlinked extension)
 - `vendor/` - The installed `drevops/eddy-tooling` package, whose commands (`vendor/bin/eddy-*`) assemble, start, provision and deploy the extension. Not committed and not part of the extension
@@ -78,7 +76,6 @@
 
 - **Service-based architecture**: Main functionality in services registered via `*.services.yml`
 - **Configuration-driven**: Uses Drupal configuration system with schema validation
-- **Test coverage**: Unit, kernel, and functional test examples provided
 - **Form integration**: Admin forms in `src/Form/` for configuration
 
 ## Environment Variables
@@ -86,42 +83,28 @@
 - `DRUPAL_VERSION` - Target Drupal version (e.g., `11`, `12`, `__VERSION__`, `12@beta`). Defaults to the highest major in the `core_version_requirement` of the `.info.yml` file that has a stable release
 - `WEBSERVER_HOST` - Development server host (default: localhost)
 - `WEBSERVER_PORT` - Development server port. Auto-discovered from range 8000-8099 and written to `.env` if not already set
-- `WEBDRIVER_BACKEND` - FunctionalJavascript WebDriver backend: `chromedriver` (default, drives the locally installed Chrome with no Docker) or `selenium` (Docker container)
-- `WEBDRIVER_PORT` - Port for the WebDriver endpoint (both backends). Auto-discovered from 4444 and written to `.env` if not already set, so several projects can run FunctionalJavascript tests simultaneously. The endpoint in `phpunit.xml` is the default for port 4444; tests reach the resolved port because the FunctionalJavascript base class rewrites the port in `MINK_DRIVER_ARGS_WEBDRIVER` from this variable, so FunctionalJavascript tests must extend that base class (or export their own `MINK_DRIVER_ARGS_WEBDRIVER`)
-- `WEBDRIVER_HOST` - Address the FunctionalJavascript browser uses to reach the PHP webserver. Defaults to `localhost` with `chromedriver`, and to `host.docker.internal` (macOS) or `172.17.0.1` (other systems) with `selenium`
 - `WEBSERVER_WAIT_TIMEOUT` - Seconds that `start` waits for the development server to accept connections (default: 5)
 - `DRUPAL_PROFILE` - Install profile that `provision` installs the site from (default: `standard`)
 - `XDEBUG` - Set to `1` to start the development server with XDebug step-debugging
 - `CLOUDFLARE_TUNNEL` - Set to `1` to expose the development server through a public Cloudflare quick tunnel. `start` writes the tunnel URL to `.env` as `TUNNEL_URL`
-- `SDC_DEVEL_FAIL_LEVEL` - Least severe Single Directory Component finding that fails `vendor/bin/eddy-lint-sdc`: `emergency`, `alert`, `critical`, `error`, `warning`, `notice`, `info` or `debug`. Defaults to `warning`
 - `LOGIN_QRCODE` - Set to `1` to also render the `login` link as a terminal QR code (needs `qrencode`)
 - `GITHUB_TOKEN` - GitHub API token to avoid rate limits
-- `DEBUG` - Set to `1` to stream the full output of the underlying commands (Composer, npm, Drush). By default this output is suppressed and shown only when a command fails
+- `DEBUG` - Set to `1` to stream the full output of the underlying commands (Composer, Drush). By default this output is suppressed and shown only when a command fails
 
 ## Development Workflow
 
-1. Build environment: `ahoy build`
+1. Build environment: `make build` or `ahoy build`
 2. Develop Force Crystal code in `src/`
-3. Check standards: `ahoy lint`
-4. Run tests: `ahoy test`
-5. Access site at the URL that `ahoy info` reports
+3. Check standards: `make lint` or `ahoy lint`
+4. Run tests: `make test` or `ahoy test`
+5. Access site at the URL that `make info` or `ahoy info` reports
 
 ## Code Quality Tools
 
 The `drevops/eddy-tooling` package supplies the configuration file of each tool, and `assemble` copies it into `build/`. A file in the project root replaces the tooling's copy as a whole.
 
-To change a file, run `ahoy eject <file>` to copy the tooling's version into the project root, edit the copy, then run `assemble` again. `ahoy info` lists the files that the project commits and the files that `assemble` generates.
+To change a file, run `make eject <file>` or `ahoy eject <file>` to copy the tooling's version into the project root, edit the copy, then run `assemble` again. `make info` or `ahoy info` lists the files that the project commits and the files that `assemble` generates.
 
-- **CSpell**: Spell checking across the codebase (project words in `.cspell-project-words.txt`, which the tooling supplies until the project ejects it)
-- **PHPCS**: Drupal, DrupalPractice, DrevOps and PHPCompatibility standards
-- **PHPStan**: Static analysis with Drupal extensions (baseline at `phpstan-baseline.neon`)
-- **Rector**: Automated refactoring and deprecation fixes
-- **Twig CS Fixer**: Twig template formatting
-- **Composer Normalize**: Key order and formatting of the extension's `composer.json`, through the `ergebnis/composer-normalize` plugin installed in `build/`
-- **SDC Devel**: Single Directory Component validation of the `*.component.yml` definitions and Twig templates in `components/`, on the provisioned site
-- **ESLint**: JavaScript and YAML linting, with Prettier formatting of JavaScript
-- **Stylelint**: CSS linting
-
 ## CI/CD Support
 
 - **GitHub Actions**: `.github/workflows/test.yml` and deployment
@@ -128,12 +111,7 @@
 - **Matrix testing**:
   - Drupal 11 on PHP 8.3-8.5
   - Drupal 12 on PHP 8.5
-- **Coverage comment**: The first `test` job of `test.yml` posts its PHPUnit coverage as 1 comment on each pull request from the repository. Set the `CI_CODE_COVERAGE_PR_COMMENT_SKIP` repository variable to `1` to turn it off
 - **Automated deployment**: Mirror to Drupal.org after CI passes, for branches and for version tags on the default branch and the major branches. Version tags deploy through the `release` environment, with required reviewers, and the default branch and the `.x` branches through `canary`. Both environments hold the `DEPLOY_*` secrets and allow only the default branch and the major branches, so pull request jobs can't read them
-- **Audit**: `.github/workflows/audit.yml` uploads OpenSSF Scorecard, CodeQL and Semgrep results to code scanning
-- **Release notes**: `.github/workflows/draft-release-notes.yml` keeps a draft release with the merged pull requests, through Release Drafter (config at `.github/release-drafter.yml`)
-- **Pull request assignment**: `.github/workflows/assign-author.yml` assigns each pull request without an assignee to its author
-- **Pull request template**: `.github/PULL_REQUEST_TEMPLATE.md` prefills the description of a new pull request
 - **Workflow permissions**: Every workflow starts from `permissions: {}` and grants each job only what it needs
 - **Releases**: `RELEASING.md` describes the release flow and `SECURITY.md` the security policy
 
@@ -143,14 +121,12 @@
 - Extension files are symlinked from root into `build/web/modules/custom/`
 - `assemble` links each top-level file and directory of the project on its own, apart from `build/`, `vendor/` and names that start with a dot, so a top-level entry added after the build, such as a new `components/` or `templates/` directory, stays invisible to Drupal until `assemble`, `start` and `provision` run again. `assemble` replaces `build/`, including the site's `settings.php`, so `provision` reinstalls the site in a fresh database
 - SQLite database created in `build/site_force_crystal.sqlite`, so `assemble` and `reset` remove it with the build
-- The PHP and JavaScript quality tools run from within the `build/` directory
-- CSpell runs from the project root
 
 ## Agent skills
 
 The `drevops/eddy-tooling` package ships the skills below in `vendor/drevops/eddy-tooling/skills/`, so they match the tooling release that the project installs. Read the skill's `SKILL.md` there and follow its steps.
 
-When `vendor/` has no such file, such as in a fresh clone, run `ahoy info` first, which installs the tooling. When the file is still missing, the tooling release that `scripts/.eddy-tooling-version` allows predates the skill: tell the user.
+When `vendor/` has no such file, such as in a fresh clone, run `make info` or `ahoy info` first, which installs the tooling. When the file is still missing, the tooling release that `scripts/.eddy-tooling-version` allows predates the skill: tell the user.
 
 ### Updating the scaffold
 
