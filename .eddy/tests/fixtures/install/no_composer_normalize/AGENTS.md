@@ -18,7 +18,6 @@
 - **PHPStan**: `ahoy lint`, and `ahoy phpstan-baseline` to regenerate `phpstan-baseline.neon` - never `vendor/bin/phpstan`.
 - **Rector**: `ahoy lint` (dry-run) / `ahoy lint-fix` - never `vendor/bin/rector`.
 - **Twig CS Fixer**: `ahoy lint` / `ahoy lint-fix` - never `vendor/bin/twig-cs-fixer`.
-- **Composer Normalize**: `ahoy lint` / `ahoy lint-fix` - never `composer normalize` in the project root, which has no plugin installed.
 - **SDC Devel**: `ahoy lint-sdc`, on a provisioned site - never `drush sdc-devel:validate`, which exits with code 0 whatever it finds.
 - **ESLint / Stylelint**: `ahoy lint` / `ahoy lint-fix` - never `npx eslint` or `npx stylelint`.
 - **CSpell**: `ahoy lint` - never `npx cspell`.
@@ -117,7 +116,6 @@
 - **PHPStan**: Static analysis with Drupal extensions (baseline at `phpstan-baseline.neon`)
 - **Rector**: Automated refactoring and deprecation fixes
 - **Twig CS Fixer**: Twig template formatting
-- **Composer Normalize**: Key order and formatting of the extension's `composer.json`, through the `ergebnis/composer-normalize` plugin installed in `build/`
 - **SDC Devel**: Single Directory Component validation of the `*.component.yml` definitions and Twig templates in `components/`, on the provisioned site
 - **ESLint**: JavaScript and YAML linting, with Prettier formatting of JavaScript
 - **Stylelint**: CSS linting
