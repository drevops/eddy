@@ -4,7 +4,7 @@
 
 ## Overview
 
-Force Crystal (`force_crystal`) is a Drupal module. The project provides a complete development environment with CI configuration, testing setup, and deployment automation for publishing to Drupal.org.
+Force Crystal (`force_crystal`) is a Drupal theme. The project provides a complete development environment with CI configuration, testing setup, and deployment automation for publishing to Drupal.org.
 
 ## Development Commands
 
@@ -66,9 +66,8 @@
 ## Project Structure
 
 **Key Directories:**
-- `src/` - Extension source code (services, forms, etc.)
-- `tests/src/` - PHPUnit tests (Unit/, Kernel/, Functional/)
-- `config/schema/` - Configuration schema definitions
+- `css/` and `js/` - Stylesheets and JavaScript behaviors of the theme's global library
+- `tests/src/` - PHPUnit tests (Unit/, FunctionalJavascript/)
 - `build/` - Assembled Drupal codebase (symlinked extension)
 - `vendor/` - The installed `drevops/eddy-tooling` package, whose commands (`vendor/bin/eddy-*`) assemble, start, provision and deploy the extension. Not committed and not part of the extension
 - `scripts/eddy-tooling` - Installs the tooling package into `vendor/`, from the releases that the constraint in `scripts/.eddy-tooling-version` allows, and records the newest release there when the file is missing. The command wrappers and CI run it before the tooling commands
@@ -76,10 +75,10 @@
 
 ## Architecture
 
-- **Service-based architecture**: Main functionality in services registered via `*.services.yml`
-- **Configuration-driven**: Uses Drupal configuration system with schema validation
-- **Test coverage**: Unit, kernel, and functional test examples provided
-- **Form integration**: Admin forms in `src/Form/` for configuration
+- **No base theme**: `base theme: false`, so Drupal's default templates render every page until the theme overrides them in `templates/`
+- **Theme hooks**: `force_crystal.theme` adds a `div[data-force_crystal-time]` element to every page, which `js/force_crystal.js` fills with the page load time
+- **Global library**: The `libraries` key in `force_crystal.info.yml` attaches the `global` library from `force_crystal.libraries.yml` to every page
+- **Test coverage**: Unit test example for the theme hooks provided, plus a FunctionalJavascript smoke test example with the theme installed as the default theme
 
 ## Environment Variables
 
@@ -101,7 +100,7 @@
 ## Development Workflow
 
 1. Build environment: `ahoy build`
-2. Develop Force Crystal code in `src/`
+2. Develop your theme: Twig templates in `templates/`, hooks in `force_crystal.theme`, styles in `css/` and behaviors in `js/`
 3. Check standards: `ahoy lint`
 4. Run tests: `ahoy test`
 5. Access site at the URL that `ahoy info` reports
@@ -140,7 +139,7 @@
 ## Important Notes
 
 - The `build/` directory contains the assembled Drupal site
-- Extension files are symlinked from root into `build/web/modules/custom/`
+- Extension files are symlinked from root into `build/web/themes/custom/`
 - `assemble` links each top-level file and directory of the project on its own, apart from `build/`, `vendor/` and names that start with a dot, so a top-level entry added after the build, such as a new `components/` or `templates/` directory, stays invisible to Drupal until `assemble`, `start` and `provision` run again. `assemble` replaces `build/`, including the site's `settings.php`, so `provision` reinstalls the site in a fresh database
 - SQLite database created in `build/site_force_crystal.sqlite`, so `assemble` and `reset` remove it with the build
 - The PHP and JavaScript quality tools run from within the `build/` directory
