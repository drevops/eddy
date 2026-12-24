@@ -150,12 +150,6 @@
 ## Coding standards
 
 The following tools check the codebase. The `drevops/eddy-tooling` package supplies the configuration file of each tool and copies it into the build. A file in the project root replaces the tooling's copy as a whole:
-- PHPCS checks PHP code against the `Drupal`, `DrupalPractice`, `DrevOps` and `PHPCompatibility` standards.
-- PHPStan analyzes PHP code statically.
-- Drupal Rector finds deprecated PHP code and fixes it.
-- Twig CS Fixer checks Twig templates.
-- TwigStan analyzes Twig templates statically.
-- Composer Normalize checks the key order and formatting of `composer.json`.
 - ESLint checks JavaScript code.
 - Stylelint checks CSS code.
 - CSpell checks the spelling.
@@ -180,32 +174,6 @@
 ```bash
 ahoy lint-fix
 ```
-
-### PHPStan baseline
-
-`phpstan-baseline.neon` in the project root lists the errors that PHPStan ignores. `phpstan.neon` includes it, and Drupal.org GitLab CI reads the same file, so both ignore the same errors.
-
-To write every error that PHPStan reports into the baseline, assemble the codebase, then run:
-
-```bash
-ahoy phpstan-baseline
-```
-
-Run the command again after you fix an error, so the baseline drops it. Commit `phpstan-baseline.neon`.
-
-### Analyzing Twig templates
-
-[TwigStan](https://github.com/twigstan/twigstan) finds mistyped variables, missing array keys and calls to methods that don't exist. It analyzes only the templates that declare their variables in a [`{% types %}` tag](https://twig.symfony.com/doc/3.x/tags/types.html), and skips the others. Declare every variable that the template uses:
-
-```twig
-{% types {
-  title: 'string',
-  attributes: '\\Drupal\\Core\\Template\\Attribute',
-  count?: 'int',
-} %}
-```
-
-A `?` after the name marks a variable that isn't always set.
 
 ### Validating Single Directory Components
 
