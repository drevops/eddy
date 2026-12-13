@@ -19,10 +19,7 @@
 - **Rector**: `ahoy lint` (dry-run) / `ahoy lint-fix` - never `vendor/bin/rector`.
 - **Twig CS Fixer**: `ahoy lint` / `ahoy lint-fix` - never `vendor/bin/twig-cs-fixer`.
 - **SDC Devel**: `ahoy lint-sdc`, on a provisioned site - never `drush sdc-devel:validate`, which exits with code 0 whatever it finds.
-- **ESLint / Stylelint**: `ahoy lint` / `ahoy lint-fix` - never `npx eslint` or `npx stylelint`.
-- **CSpell**: `ahoy lint` - never `npx cspell`.
 - **PHPUnit**: `ahoy test` / `ahoy test-unit` / `ahoy test-kernel` / `ahoy test-functional` - never `vendor/bin/phpunit`.
-- **Jest**: `ahoy test-javascript` - never `npx jest`.
 - **Drush**: `ahoy drush <command>` - never `build/vendor/bin/drush` directly.
 
 ### Build and Environment Management
@@ -49,7 +46,6 @@
 - `ahoy test-kernel` - Run kernel tests only
 - `ahoy test-functional` - Run functional tests only
 - `ahoy test-functional-javascript` - Run FunctionalJavascript tests (uses the local Chrome by default; set `WEBDRIVER_BACKEND=selenium` for Docker)
-- `ahoy test-javascript` - Run JavaScript unit tests with Jest (alias: `ahoy test-js`)
 - `ahoy browser-start` - Start the browser for FunctionalJavascript tests (local Chrome by default; set `WEBDRIVER_BACKEND=selenium` for Docker)
 - `ahoy browser-stop` - Stop the browser
 
@@ -95,7 +91,7 @@
 - `SDC_DEVEL_FAIL_LEVEL` - Least severe Single Directory Component finding that fails `vendor/bin/eddy-lint-sdc`: `emergency`, `alert`, `critical`, `error`, `warning`, `notice`, `info` or `debug`. Defaults to `warning`
 - `LOGIN_QRCODE` - Set to `1` to also render the `login` link as a terminal QR code (needs `qrencode`)
 - `GITHUB_TOKEN` - GitHub API token to avoid rate limits
-- `DEBUG` - Set to `1` to stream the full output of the underlying commands (Composer, npm, Drush). By default this output is suppressed and shown only when a command fails
+- `DEBUG` - Set to `1` to stream the full output of the underlying commands (Composer, Drush). By default this output is suppressed and shown only when a command fails
 
 ## Development Workflow
 
@@ -109,14 +105,11 @@
 
 The `drevops/eddy-tooling` package supplies the configuration file of each tool, and `assemble` copies it into `build/`. To change one, run `vendor/bin/eddy-eject <file>` to copy the tooling's version into the project root, edit the copy, then run `assemble` again. A file in the project root replaces the tooling's copy as a whole.
 
-- **CSpell**: Spell checking across the codebase (project words in `.cspell-project-words.txt`, which the tooling supplies until the project ejects it)
 - **PHPCS**: Drupal, DrupalPractice, DrevOps and PHPCompatibility standards
 - **PHPStan**: Static analysis with Drupal extensions (baseline at `phpstan-baseline.neon`)
 - **Rector**: Automated refactoring and deprecation fixes
 - **Twig CS Fixer**: Twig template formatting
 - **SDC Devel**: Single Directory Component validation of the `*.component.yml` definitions and Twig templates in `components/`, on the provisioned site
-- **ESLint**: JavaScript linting with Prettier formatting
-- **Stylelint**: CSS linting
 
 ## CI/CD Support
 
@@ -138,8 +131,7 @@
 - Extension files are symlinked from root into `build/web/modules/custom/`
 - `assemble` links each top-level file and directory of the project on its own, apart from `build/`, `vendor/` and names that start with a dot, so a top-level entry added after the build, such as a new `components/` or `templates/` directory, stays invisible to Drupal until `assemble`, `start` and `provision` run again. `assemble` replaces `build/`, including the site's `settings.php`, so `provision` reinstalls the site in a fresh database
 - SQLite database created in `build/site_force_crystal.sqlite`, so `assemble` and `reset` remove it with the build
-- The PHP and JavaScript quality tools run from within the `build/` directory
-- CSpell runs from the project root
+- The PHP quality tools run from within the `build/` directory
 
 ## Updating the scaffold
 
