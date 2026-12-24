@@ -8,61 +8,30 @@
 
 ## Development Commands
 
-**HARD RULE - use the provided command wrappers, never the tool binaries directly.** When `ahoy` exposes a command for a task, use that command; do not call the underlying binary directly. Each wrapper runs the tool where CI runs it, in `build/` for most tools, with the config, plugins, and environment that CI uses, so a raw invocation from the repository root silently diverges from CI - it can pass locally while CI fails (or vice versa), or crash outright when a relative path resolves against the wrong directory. If no wrapped command covers what you need, extend the `ahoy` target rather than making a one-off raw call; if that is not feasible, stop and ask.
+**HARD RULE - run each tool exactly as `CONTRIBUTING.md` shows.** This project has no command wrapper, so the commands below run directly. Most tools run from `build/`, which holds the config, plugins, and environment that CI uses, so a raw invocation from the repository root silently diverges from CI - it can pass locally while CI fails (or vice versa), or crash outright when a relative path resolves against the wrong directory.
 
 **HARD RULE - never modify `scripts/eddy-tooling`.** It comes from Eddy as-is, and a scaffold update replaces it with the release's copy. To change what a tooling command does, declare a patch for the `drevops/eddy-tooling` package in a `composer.dev.json` in the project root. To hold the project on other tooling releases, change the constraint in `scripts/.eddy-tooling-version`, which the first run of `scripts/eddy-tooling` writes, and commit the file.
 
-Run each tool through its `ahoy` wrapper, never the binary directly:
-
-- **PHPCS / PHPCBF**: `ahoy lint` / `ahoy lint-fix` - never `vendor/bin/phpcs` or `vendor/bin/phpcbf`.
-- **PHPStan**: `ahoy lint`, and `ahoy phpstan-baseline` to regenerate `phpstan-baseline.neon` - never `vendor/bin/phpstan`.
-- **Rector**: `ahoy lint` (dry-run) / `ahoy lint-fix` - never `vendor/bin/rector`.
-- **Twig CS Fixer**: `ahoy lint` / `ahoy lint-fix` - never `vendor/bin/twig-cs-fixer`.
-- **TwigStan**: `ahoy lint` - never `vendor/bin/twigstan`.
-- **Composer Normalize**: `ahoy lint` / `ahoy lint-fix` - never `composer normalize` in the project root, which has no plugin installed.
-- **SDC Devel**: `ahoy lint-sdc`, on a provisioned site - never `drush sdc-devel:validate`, which exits with code 0 whatever it finds.
-- **ESLint / Stylelint**: `ahoy lint` / `ahoy lint-fix` - never `npx eslint` or `npx stylelint`.
-- **CSpell**: `ahoy lint` - never `npx cspell`.
-- **PHPUnit**: `ahoy test` / `ahoy test-unit` / `ahoy test-kernel` / `ahoy test-functional` - never `vendor/bin/phpunit`.
-- **Jest**: `ahoy test-javascript` - never `npx jest`.
-- **Drush**: `ahoy drush <command>` - never `build/vendor/bin/drush` directly.
-
 ### Build and Environment Management
 
-**Using Ahoy:**
-- `ahoy build` - Complete build process
-- `ahoy assemble` - Assemble codebase
-- `ahoy start` - Start development server
-- `ahoy stop` - Stop development server
-- `ahoy provision` - Provision Drupal site
-- `ahoy reset` - Clean build directory, logs and installed tooling (aliases: `ahoy delete`, `ahoy destroy`)
+- `scripts/eddy-tooling` - Install the tooling commands into `vendor/bin/`. Run it before the commands below
+- `vendor/bin/eddy-assemble` - Assemble codebase with dependencies
+- `vendor/bin/eddy-start` - Start PHP development server
+- `vendor/bin/eddy-stop` - Stop development server
+- `vendor/bin/eddy-provision` - Install/provision Drupal site
 
 ### Code Quality
 
-**Linting:**
-- `ahoy lint` - Run all linting tools
-- `ahoy lint-fix` - Auto-fix coding standards violations
-- `ahoy lint-sdc` - Validate Single Directory Components on the provisioned site. `lint` leaves it out, because it needs a site
-- `ahoy phpstan-baseline` - Regenerate the PHPStan baseline in `phpstan-baseline.neon`, which Drupal.org GitLab CI reads too
+Run the linters and the tests with the commands that `CONTRIBUTING.md` lists.
 
-**Testing:**
-- `ahoy test` - Run all tests
-- `ahoy test-unit` - Run unit tests only
-- `ahoy test-kernel` - Run kernel tests only
-- `ahoy test-functional` - Run functional tests only
-- `ahoy test-functional-javascript` - Run FunctionalJavascript tests (uses the local Chrome by default; set `WEBDRIVER_BACKEND=selenium` for Docker)
-- `ahoy test-javascript` - Run JavaScript unit tests with Jest (alias: `ahoy test-js`)
-- `ahoy browser-start` - Start the browser for FunctionalJavascript tests (local Chrome by default; set `WEBDRIVER_BACKEND=selenium` for Docker)
-- `ahoy browser-stop` - Stop the browser
-
 ### Drupal Commands
 
-- `ahoy drush <command>` - Run Drush commands
-- `ahoy login` - Get one-time login link
+- `build/vendor/bin/drush -l "$(vendor/bin/eddy-info site-url)" <command>` - Run Drush commands
+- `vendor/bin/eddy-login` - Get one-time login link
 
 ### Diagnostics
 
-- `ahoy info` - Print a read-only summary of PHP/Drupal/Composer/Drush/Node/npm and tooling versions, webserver host/port (with source), site URL, XDebug state, WebDriver port, build directory, database path, active profile and the tooling files that the project commits or `assemble` generates. (alias: `ahoy describe`)
+- `vendor/bin/eddy-info` - Print a read-only summary of PHP/Drupal/Composer/Drush/Node/npm and tooling versions, webserver host/port (with source), site URL, XDebug state, WebDriver port, build directory, database path, active profile and the tooling files that the project commits or `assemble` generates.
 
 ## Project Structure
 
@@ -72,7 +41,7 @@
 - `config/schema/` - Configuration schema definitions
 - `build/` - Assembled Drupal codebase (symlinked extension)
 - `vendor/` - The installed `drevops/eddy-tooling` package, whose commands (`vendor/bin/eddy-*`) assemble, start, provision and deploy the extension. Not committed and not part of the extension
-- `scripts/eddy-tooling` - Installs the tooling package into `vendor/`, from the releases that the constraint in `scripts/.eddy-tooling-version` allows, and records the newest release there when the file is missing. The command wrappers and CI run it before the tooling commands
+- `scripts/eddy-tooling` - Installs the tooling package into `vendor/`, from the releases that the constraint in `scripts/.eddy-tooling-version` allows, and records the newest release there when the file is missing. CI runs it before the tooling commands
 - `scripts/` - Custom lifecycle hooks: post-assemble (`assemble-*.sh`), post-provision (`provision-*.sh`), post-start (`start-*.sh`), and pre-stop (`stop-*.sh`). Run automatically during each phase in lexicographic order; non-zero exit aborts the parent. Excluded from distribution archives via `.gitattributes`
 
 ## Architecture
@@ -95,23 +64,22 @@
 - `XDEBUG` - Set to `1` to start the development server with XDebug step-debugging
 - `CLOUDFLARE_TUNNEL` - Set to `1` to expose the development server through a public Cloudflare quick tunnel. The tunnel opens after a site is installed, and its URL goes to `.env` as `TUNNEL_URL`
 - `SDC_DEVEL_FAIL_LEVEL` - Least severe Single Directory Component finding that fails `vendor/bin/eddy-lint-sdc`: `emergency`, `alert`, `critical`, `error`, `warning`, `notice`, `info` or `debug`. Defaults to `warning`
-- `LOGIN_QRCODE` - Set to `1` to also render the `login` link as a terminal QR code (needs `qrencode`)
 - `GITHUB_TOKEN` - GitHub API token to avoid rate limits
 - `DEBUG` - Set to `1` to stream the full output of the underlying commands (Composer, npm, Drush). By default this output is suppressed and shown only when a command fails
 
 ## Development Workflow
 
-1. Build environment: `ahoy build`
+1. Build environment: `scripts/eddy-tooling`, then `vendor/bin/eddy-assemble`, `vendor/bin/eddy-start` and `vendor/bin/eddy-provision`
 2. Develop Force Crystal code in `src/`
-3. Check standards: `ahoy lint`
-4. Run tests: `ahoy test`
-5. Access site at the URL that `ahoy info` reports
+3. Check standards: run the linters that `CONTRIBUTING.md` lists
+4. Run tests: run the tests that `CONTRIBUTING.md` lists
+5. Access site at the URL that `vendor/bin/eddy-info site-url` prints
 
 ## Code Quality Tools
 
 The `drevops/eddy-tooling` package supplies the configuration file of each tool, and `assemble` copies it into `build/`. A file in the project root replaces the tooling's copy as a whole.
 
-To change a file, run `ahoy eject <file>` to copy the tooling's version into the project root, edit the copy, then run `assemble` again. `ahoy info` lists the files that the project commits and the files that `assemble` generates.
+To change a file, run `vendor/bin/eddy-eject <file>` to copy the tooling's version into the project root, edit the copy, then run `assemble` again. `vendor/bin/eddy-info` lists the files that the project commits and the files that `assemble` generates.
 
 - **CSpell**: Spell checking across the codebase (project words in `.cspell-project-words.txt`, which the tooling supplies until the project ejects it)
 - **PHPCS**: Drupal, DrupalPractice, DrevOps and PHPCompatibility standards
@@ -151,7 +119,7 @@
 
 The `drevops/eddy-tooling` package ships the skills below in `vendor/drevops/eddy-tooling/skills/`, so they match the tooling release that the project installs. Read the skill's `SKILL.md` there and follow its steps.
 
-When `vendor/` has no such file, such as in a fresh clone, run `ahoy info` first, which installs the tooling. When the file is still missing, the tooling release that `scripts/.eddy-tooling-version` allows predates the skill: tell the user.
+When `vendor/` has no such file, such as in a fresh clone, run `php scripts/eddy-tooling` first, which installs the tooling. When the file is still missing, the tooling release that `scripts/.eddy-tooling-version` allows predates the skill: tell the user.
 
 ### Updating the scaffold
 
