@@ -20,7 +20,6 @@
 - **Twig CS Fixer**: `ahoy lint` / `ahoy lint-fix` - never `vendor/bin/twig-cs-fixer`.
 - **TwigStan**: `ahoy lint` - never `vendor/bin/twigstan`.
 - **Composer Normalize**: `ahoy lint` / `ahoy lint-fix` - never `composer normalize` in the project root, which has no plugin installed.
-- **SDC Devel**: `ahoy lint-sdc`, on a provisioned site - never `drush sdc-devel:validate`, which exits with code 0 whatever it finds.
 - **ESLint / Stylelint**: `ahoy lint` / `ahoy lint-fix` - never `npx eslint` or `npx stylelint`.
 - **CSpell**: `ahoy lint` - never `npx cspell`.
 - **PHPUnit**: `ahoy test` / `ahoy test-unit` / `ahoy test-kernel` / `ahoy test-functional` - never `vendor/bin/phpunit`.
@@ -42,7 +41,6 @@
 **Linting:**
 - `ahoy lint` - Run all linting tools
 - `ahoy lint-fix` - Auto-fix coding standards violations
-- `ahoy lint-sdc` - Validate Single Directory Components on the provisioned site. `lint` leaves it out, because it needs a site
 - `ahoy phpstan-baseline` - Regenerate the PHPStan baseline in `phpstan-baseline.neon`, which Drupal.org GitLab CI reads too
 
 **Testing:**
@@ -94,7 +92,6 @@
 - `DRUPAL_PROFILE` - Install profile that `provision` installs the site from (default: `standard`)
 - `XDEBUG` - Set to `1` to start the development server with XDebug step-debugging
 - `CLOUDFLARE_TUNNEL` - Set to `1` to expose the development server through a public Cloudflare quick tunnel. The tunnel opens after a site is installed, and its URL goes to `.env` as `TUNNEL_URL`
-- `SDC_DEVEL_FAIL_LEVEL` - Least severe Single Directory Component finding that fails `vendor/bin/eddy-lint-sdc`: `emergency`, `alert`, `critical`, `error`, `warning`, `notice`, `info` or `debug`. Defaults to `warning`
 - `LOGIN_QRCODE` - Set to `1` to also render the `login` link as a terminal QR code (needs `qrencode`)
 - `GITHUB_TOKEN` - GitHub API token to avoid rate limits
 - `DEBUG` - Set to `1` to stream the full output of the underlying commands (Composer, npm, Drush). By default this output is suppressed and shown only when a command fails
@@ -120,7 +117,6 @@
 - **Twig CS Fixer**: Twig template formatting
 - **TwigStan**: Static analysis of the Twig templates that declare their variables in a `{% types %}` tag. Add the tag to a template to have it analyzed
 - **Composer Normalize**: Key order and formatting of the extension's `composer.json`, through the `ergebnis/composer-normalize` plugin installed in `build/`
-- **SDC Devel**: Single Directory Component validation of the `*.component.yml` definitions and Twig templates in `components/`, on the provisioned site
 - **ESLint**: JavaScript and YAML linting, with Prettier formatting of JavaScript
 - **Stylelint**: CSS linting
 
