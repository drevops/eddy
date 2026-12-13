@@ -136,10 +136,6 @@
 ## Coding standards
 
 The following tools check the codebase. The `drevops/eddy-tooling` package supplies the configuration file of each tool and copies it into the build. To change one, run `vendor/bin/eddy-eject <file>` to copy the tooling's version into the project root, edit the copy, then run the build again. A file in the project root replaces the tooling's copy as a whole:
-- PHPCS checks PHP code against the `Drupal`, `DrupalPractice`, `DrevOps` and `PHPCompatibility` standards.
-- PHPStan analyzes PHP code statically.
-- Drupal Rector finds deprecated PHP code and fixes it.
-- Twig CS Fixer checks Twig templates.
 - ESLint checks JavaScript code.
 - Stylelint checks CSS code.
 - CSpell checks the spelling.
@@ -157,18 +153,6 @@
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
 
 ### Validating Single Directory Components
 
