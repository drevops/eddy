@@ -14,12 +14,6 @@
 
 Run each tool through its `ahoy` wrapper, never the binary directly:
 
-- **PHPCS / PHPCBF**: `ahoy lint` / `ahoy lint-fix` - never `vendor/bin/phpcs` or `vendor/bin/phpcbf`.
-- **PHPStan**: `ahoy lint`, and `ahoy phpstan-baseline` to regenerate `phpstan-baseline.neon` - never `vendor/bin/phpstan`.
-- **Rector**: `ahoy lint` (dry-run) / `ahoy lint-fix` - never `vendor/bin/rector`.
-- **Twig CS Fixer**: `ahoy lint` / `ahoy lint-fix` - never `vendor/bin/twig-cs-fixer`.
-- **TwigStan**: `ahoy lint` - never `vendor/bin/twigstan`.
-- **Composer Normalize**: `ahoy lint` / `ahoy lint-fix` - never `composer normalize` in the project root, which has no plugin installed.
 - **SDC Devel**: `ahoy lint-sdc`, on a provisioned site - never `drush sdc-devel:validate`, which exits with code 0 whatever it finds.
 - **ESLint / Stylelint**: `ahoy lint` / `ahoy lint-fix` - never `npx eslint` or `npx stylelint`.
 - **CSpell**: `ahoy lint` - never `npx cspell`.
@@ -43,7 +37,6 @@
 - `ahoy lint` - Run all linting tools
 - `ahoy lint-fix` - Auto-fix coding standards violations
 - `ahoy lint-sdc` - Validate Single Directory Components on the provisioned site. `lint` leaves it out, because it needs a site
-- `ahoy phpstan-baseline` - Regenerate the PHPStan baseline in `phpstan-baseline.neon`, which Drupal.org GitLab CI reads too
 
 **Testing:**
 - `ahoy test` - Run all tests
@@ -114,12 +107,6 @@
 To change a file, run `ahoy eject <file>` to copy the tooling's version into the project root, edit the copy, then run `assemble` again. `ahoy info` lists the files that the project commits and the files that `assemble` generates.
 
 - **CSpell**: Spell checking across the codebase (project words in `.cspell-project-words.txt`, which the tooling supplies until the project ejects it)
-- **PHPCS**: Drupal, DrupalPractice, DrevOps and PHPCompatibility standards
-- **PHPStan**: Static analysis with Drupal extensions (baseline at `phpstan-baseline.neon`)
-- **Rector**: Automated refactoring and deprecation fixes
-- **Twig CS Fixer**: Twig template formatting
-- **TwigStan**: Static analysis of the Twig templates that declare their variables in a `{% types %}` tag. Add the tag to a template to have it analyzed
-- **Composer Normalize**: Key order and formatting of the extension's `composer.json`, through the `ergebnis/composer-normalize` plugin installed in `build/`
 - **SDC Devel**: Single Directory Component validation of the `*.component.yml` definitions and Twig templates in `components/`, on the provisioned site
 - **ESLint**: JavaScript and YAML linting, with Prettier formatting of JavaScript
 - **Stylelint**: CSS linting
@@ -144,7 +131,7 @@
 - Extension files are symlinked from root into `build/web/modules/custom/`
 - `assemble` links each top-level file and directory of the project on its own, apart from `build/`, `vendor/` and names that start with a dot, so a top-level entry added after the build, such as a new `components/` or `templates/` directory, stays invisible to Drupal until `assemble`, `start` and `provision` run again. `assemble` replaces `build/`, including the site's `settings.php`, so `provision` reinstalls the site in a fresh database
 - SQLite database created in `build/site_force_crystal.sqlite`, so `assemble` and `reset` remove it with the build
-- The PHP and JavaScript quality tools run from within the `build/` directory
+- The JavaScript quality tools run from within the `build/` directory
 - CSpell runs from the project root
 
 ## Agent skills
