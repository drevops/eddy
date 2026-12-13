@@ -19,7 +19,6 @@
 - **Rector**: `ahoy lint` (dry-run) / `ahoy lint-fix` - never `vendor/bin/rector`.
 - **Twig CS Fixer**: `ahoy lint` / `ahoy lint-fix` - never `vendor/bin/twig-cs-fixer`.
 - **SDC Devel**: `ahoy lint-sdc`, on a provisioned site - never `drush sdc-devel:validate`, which exits with code 0 whatever it finds.
-- **ESLint / Stylelint**: `ahoy lint` / `ahoy lint-fix` - never `npx eslint` or `npx stylelint`.
 - **CSpell**: `ahoy lint` - never `npx cspell`.
 - **PHPUnit**: `ahoy test` / `ahoy test-unit` / `ahoy test-kernel` / `ahoy test-functional` - never `vendor/bin/phpunit`.
 - **Jest**: `ahoy test-javascript` - never `npx jest`.
@@ -113,8 +112,6 @@
 - **Rector**: Automated refactoring and deprecation fixes
 - **Twig CS Fixer**: Twig template formatting
 - **SDC Devel**: Single Directory Component validation of the `*.component.yml` definitions and Twig templates in `components/`, on the provisioned site
-- **ESLint**: JavaScript linting with Prettier formatting (config at `.eslintrc.json`)
-- **Stylelint**: CSS linting (config at `.stylelintrc.js`)
 
 ## CI/CD Support
 
@@ -136,7 +133,7 @@
 - Extension files are symlinked from root into `build/web/modules/custom/`
 - `assemble` links each top-level file and directory of the project on its own, apart from `build/`, `vendor/` and names that start with a dot, so a top-level entry added after the build, such as a new `components/` or `templates/` directory, stays invisible to Drupal until `assemble`, `start` and `provision` run again. `assemble` replaces `build/`, including the site's `settings.php`, so `provision` reinstalls the site in a fresh database
 - SQLite database created in `build/site_force_crystal.sqlite`, so `assemble` and `reset` remove it with the build
-- The PHP and JavaScript quality tools run from within the `build/` directory
+- The PHP quality tools run from within the `build/` directory
 - CSpell runs from the project root
 
 ## Updating the scaffold
