@@ -7,7 +7,6 @@
 1. Install the following tools:
    - PHP with SQLite support
    - Composer
-   - Node.js __VERSION__ or later with npm, for the JavaScript tools that the build installs
    - [Ahoy](https://github.com/ahoy-cli/ahoy)
 2. Clone this repository.
 3. Build the site:
@@ -140,9 +139,6 @@
 - PHPStan analyzes PHP code statically.
 - Drupal Rector finds deprecated PHP code and fixes it.
 - Twig CS Fixer checks Twig templates.
-- ESLint checks JavaScript code.
-- Stylelint checks CSS code.
-- CSpell checks the spelling.
 
 To change a configuration file, copy the tooling's version into the project root, edit the copy, then run the build again:
 
