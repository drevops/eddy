@@ -9,7 +9,6 @@
      - PHP 8.3 or newer for Drupal 11
      - PHP 8.5 or newer for Drupal 12
    - Composer
-   - Node.js __VERSION__ or later with npm, for the JavaScript tools that the build installs
    - [Ahoy](https://github.com/ahoy-cli/ahoy)
 2. Clone this repository.
 3. Build the site:
@@ -155,9 +154,6 @@
 - Drupal Rector finds deprecated PHP code and fixes it.
 - Twig CS Fixer checks Twig templates.
 - Composer Normalize checks the key order and formatting of `composer.json`.
-- ESLint checks JavaScript code.
-- Stylelint checks CSS code.
-- CSpell checks the spelling.
 
 To change a configuration file, copy the tooling's version into the project root, edit the copy, then run the build again:
 
@@ -299,7 +295,6 @@
 
 CI runs the `Test` workflow, `test.yml`, on the pull request. Its `Test` checks build the site on each Drupal major that the extension supports.
 The `Test` checks run the PHPUnit tests on that site.
-The `Test` checks run the Jest tests.
 The `Lint` checks run the coding standards tools.
 A maintainer merges the pull request after every check passes and the review is done.
 
