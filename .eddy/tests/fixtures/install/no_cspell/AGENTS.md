@@ -20,7 +20,6 @@
 - **Twig CS Fixer**: `ahoy lint` / `ahoy lint-fix` - never `vendor/bin/twig-cs-fixer`.
 - **SDC Devel**: `ahoy lint-sdc`, on a provisioned site - never `drush sdc-devel:validate`, which exits with code 0 whatever it finds.
 - **ESLint / Stylelint**: `ahoy lint` / `ahoy lint-fix` - never `npx eslint` or `npx stylelint`.
-- **CSpell**: `ahoy lint` - never `npx cspell`.
 - **PHPUnit**: `ahoy test` / `ahoy test-unit` / `ahoy test-kernel` / `ahoy test-functional` - never `vendor/bin/phpunit`.
 - **Jest**: `ahoy test-javascript` - never `npx jest`.
 - **Drush**: `ahoy drush <command>` - never `build/vendor/bin/drush` directly.
@@ -109,7 +108,6 @@
 
 The `drevops/eddy-tooling` package supplies the configuration file of each tool, and `assemble` copies it into `build/`. To change one, run `vendor/bin/eddy-eject <file>` to copy the tooling's version into the project root, edit the copy, then run `assemble` again. A file in the project root replaces the tooling's copy as a whole.
 
-- **CSpell**: Spell checking across the codebase (project words in `.cspell-project-words.txt`, which the tooling supplies until the project ejects it)
 - **PHPCS**: Drupal, DrupalPractice, DrevOps and PHPCompatibility standards
 - **PHPStan**: Static analysis with Drupal extensions (baseline at `phpstan-baseline.neon`)
 - **Rector**: Automated refactoring and deprecation fixes
@@ -139,7 +137,6 @@
 - `assemble` links each top-level file and directory of the project on its own, apart from `build/`, `vendor/` and names that start with a dot, so a top-level entry added after the build, such as a new `components/` or `templates/` directory, stays invisible to Drupal until `assemble`, `start` and `provision` run again. `assemble` replaces `build/`, including the site's `settings.php`, so `provision` reinstalls the site in a fresh database
 - SQLite database created in `build/site_force_crystal.sqlite`, so `assemble` and `reset` remove it with the build
 - The PHP and JavaScript quality tools run from within the `build/` directory
-- CSpell runs from the project root
 
 ## Updating the scaffold
 
