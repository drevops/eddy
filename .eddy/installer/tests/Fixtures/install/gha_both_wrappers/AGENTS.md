@@ -8,10 +8,25 @@
 
 ## Development Commands
 
-**HARD RULE - use the provided command wrappers, never the tool binaries directly.** When `ahoy` exposes a command for a task, use that command; do not call the underlying binary directly. Each wrapper runs the tool where CI runs it, in `build/` for most tools, with the config, plugins, and environment that CI uses, so a raw invocation from the repository root silently diverges from CI - it can pass locally while CI fails (or vice versa), or crash outright when a relative path resolves against the wrong directory. If no wrapped command covers what you need, extend the `ahoy` target rather than making a one-off raw call; if that is not feasible, stop and ask.
+**HARD RULE - use the provided command wrappers, never the tool binaries directly.** When `make` or `ahoy` exposes a command for a task, use that command; do not call the underlying binary directly. Each wrapper runs the tool where CI runs it, in `build/` for most tools, with the config, plugins, and environment that CI uses, so a raw invocation from the repository root silently diverges from CI - it can pass locally while CI fails (or vice versa), or crash outright when a relative path resolves against the wrong directory. If no wrapped command covers what you need, extend the `make` or `ahoy` target rather than making a one-off raw call; if that is not feasible, stop and ask.
 
 **HARD RULE - never modify `scripts/eddy-tooling`.** It comes from Eddy as-is, and a scaffold update replaces it with the release's copy. To change what a tooling command does, declare a patch for the `drevops/eddy-tooling` package in a `composer.dev.json` in the project root. To hold the project on other tooling releases, change the constraint in `scripts/.eddy-tooling-version`, which the first run of `scripts/eddy-tooling` writes, and commit the file.
 
+Run each tool through its `make` wrapper, never the binary directly:
+
+- **PHPCS / PHPCBF**: `make lint` / `make lint-fix` - never `vendor/bin/phpcs` or `vendor/bin/phpcbf`.
+- **PHPStan**: `make lint`, and `make phpstan-baseline` to regenerate `phpstan-baseline.neon` - never `vendor/bin/phpstan`.
+- **Rector**: `make lint` (dry-run) / `make lint-fix` - never `vendor/bin/rector`.
+- **Twig CS Fixer**: `make lint` / `make lint-fix` - never `vendor/bin/twig-cs-fixer`.
+- **TwigStan**: `make lint` - never `vendor/bin/twigstan`.
+- **Composer Normalize**: `make lint` / `make lint-fix` - never `composer normalize` in the project root, which has no plugin installed.
+- **SDC Devel**: `make lint-sdc`, on a provisioned site - never `drush sdc-devel:validate`, which exits with code 0 whatever it finds.
+- **ESLint / Stylelint**: `make lint` / `make lint-fix` - never `npx eslint` or `npx stylelint`.
+- **CSpell**: `make lint` - never `npx cspell`.
+- **PHPUnit**: `make test` / `make test-unit` / `make test-kernel` / `make test-functional` - never `vendor/bin/phpunit`.
+- **Jest**: `make test-javascript` - never `npx jest`.
+- **Drush**: `make drush <command>` - never `build/vendor/bin/drush` directly.
+
 Run each tool through its `ahoy` wrapper, never the binary directly:
 
 - **PHPCS / PHPCBF**: `ahoy lint` / `ahoy lint-fix` - never `vendor/bin/phpcs` or `vendor/bin/phpcbf`.
@@ -29,6 +44,14 @@
 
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
@@ -40,6 +63,10 @@
 ### Code Quality
 
 **Linting:**
+- `make lint` - Run all linting tools
+- `make lint-fix` - Auto-fix coding standards violations
+- `make lint-sdc` - Validate Single Directory Components on the provisioned site. `lint` leaves it out, because it needs a site
+- `make phpstan-baseline` - Regenerate the PHPStan baseline in `phpstan-baseline.neon`, which Drupal.org GitLab CI reads too
 - `ahoy lint` - Run all linting tools
 - `ahoy lint-fix` - Auto-fix coding standards violations
 - `ahoy lint-sdc` - Validate Single Directory Components on the provisioned site. `lint` leaves it out, because it needs a site
@@ -46,6 +73,14 @@
 - `ahoy phpstan-baseline` - Regenerate the PHPStan baseline in `phpstan-baseline.neon`, which Drupal.org GitLab CI reads too
 
 **Testing:**
+- `make test` - Run all tests
+- `make test-unit` - Run unit tests only
+- `make test-kernel` - Run kernel tests only
+- `make test-functional` - Run functional tests only
+- `make test-functional-javascript` - Run FunctionalJavascript tests (uses the local Chrome by default; set `WEBDRIVER_BACKEND=selenium` for Docker)
+- `make test-javascript` - Run JavaScript unit tests with Jest (alias: `make test-js`)
+- `make browser-start` - Start the browser for FunctionalJavascript tests (local Chrome by default; set `WEBDRIVER_BACKEND=selenium` for Docker)
+- `make browser-stop` - Stop the browser
 - `ahoy test` - Run all tests
 - `ahoy test-unit` - Run unit tests only
 - `ahoy test-kernel` - Run kernel tests only
@@ -57,11 +92,14 @@
 
 ### Drupal Commands
 
+- `make drush <command>` - Run Drush commands. Put `--` before the arguments when they include an option, such as `make drush -- config:get system.site --format=json`, because `make` reads an option on its command line as its own. An argument can't hold a space or name a `make` target, such as `help`, unless it's an option value joined with `=`
+- `make login` - Get one-time login link
 - `ahoy drush <command>` - Run Drush commands
 - `ahoy login` - Get one-time login link
 
 ### Diagnostics
 
+- `make info` - Print a read-only summary of PHP/Drupal/Composer/Drush/Node/npm and tooling versions, webserver host/port (with source), site URL, XDebug state, WebDriver port, build directory, database path, active profile and the tooling files that the project commits or `assemble` generates. (alias: `make describe`)
 - `ahoy info` - Print a read-only summary of PHP/Drupal/Composer/Drush/Node/npm and tooling versions, webserver host/port (with source), site URL, XDebug state, WebDriver port, build directory, database path, active profile and the tooling files that the project commits or `assemble` generates. (alias: `ahoy describe`)
 
 ## Project Structure
@@ -101,17 +139,17 @@
 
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
 
 - **CSpell**: Spell checking across the codebase (project words in `.cspell-project-words.txt`, which the tooling supplies until the project ejects it)
 - **PHPCS**: Drupal, DrupalPractice, DrevOps and PHPCompatibility standards
@@ -151,7 +189,7 @@
 
 The `drevops/eddy-tooling` package ships the skills below in `vendor/drevops/eddy-tooling/skills/`, so they match the tooling release that the project installs. Read the skill's `SKILL.md` there and follow its steps.
 
-When `vendor/` has no such file, such as in a fresh clone, run `ahoy info` first, which installs the tooling. When the file is still missing, the tooling release that `scripts/.eddy-tooling-version` allows predates the skill: tell the user.
+When `vendor/` has no such file, such as in a fresh clone, run `make info` or `ahoy info` first, which installs the tooling. When the file is still missing, the tooling release that `scripts/.eddy-tooling-version` allows predates the skill: tell the user.
 
 ### Updating the scaffold
 
