@@ -154,7 +154,6 @@
 - PHPStan analyzes PHP code statically.
 - Drupal Rector finds deprecated PHP code and fixes it.
 - Twig CS Fixer checks Twig templates.
-- TwigStan analyzes Twig templates statically.
 - Composer Normalize checks the key order and formatting of `composer.json`.
 - ESLint checks JavaScript code.
 - Stylelint checks CSS code.
@@ -192,20 +191,6 @@
 ```
 
 Run the command again after you fix an error, so the baseline drops it. Commit `phpstan-baseline.neon`.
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
 
