@@ -9,12 +9,16 @@
      - PHP 8.3 or newer for Drupal 11
      - PHP 8.5 or newer for Drupal 12
    - Composer
-   - Node.js __VERSION__ or later with npm, for the JavaScript tools that the build installs
-   - [Ahoy](https://github.com/ahoy-cli/ahoy)
+   - Make
+   - [Ahoy](https://github.com/ahoy-cli/ahoy), optional, as an alternative to `make`
 2. Clone this repository.
 3. Build the site:
 
    ```bash
+   make build
+   ```
+
+   ```bash
    ahoy build
    ```
 
@@ -39,6 +43,12 @@
 The `build` command is a wrapper for 3 commands that each run 1 stage:
 
 ```bash
+make assemble     # Assemble the codebase
+make start        # Start the PHP server
+make provision    # Provision the Drupal website
+```
+
+```bash
 ahoy assemble     # Assemble the codebase
 ahoy start        # Start the PHP server
 ahoy provision    # Provision the Drupal website
@@ -48,7 +58,7 @@
 
 The `info` command prints a read-only summary of the environment, such as the PHP, Drupal and Drush versions, the site URL and the database path. The `login` command prints a new one-time login link.
 
-The `reset` command stops the development server and the browser that the FunctionalJavascript tests use, and removes the `build`, `.logs` and `vendor` directories.
+The `reset` command stops the development server and removes the `build`, `.logs` and `vendor` directories.
 
 ### Drupal versions
 
@@ -62,6 +72,20 @@
 
 ```bash
 # Newest stable Drupal 11 release.
+DRUPAL_VERSION=11 make build
+
+# Newest Drupal 11.4.x patch release.
+DRUPAL_VERSION=__VERSION__ make build
+
+# Newest Drupal 11 beta, release candidate or stable release.
+DRUPAL_VERSION=11@beta make build
+
+# Newest stable Drupal 12 release, or newest pre-release if none.
+DRUPAL_VERSION=12 make build
+```
+
+```bash
+# Newest stable Drupal 11 release.
 DRUPAL_VERSION=11 ahoy build
 
 # Newest Drupal 11.4.x patch release.
@@ -110,8 +134,6 @@
 
 The provision command installs a Drupal site from the `standard` profile. It enables the extension and every `drupal/*` module and theme in the `suggest` section of `composer.json`. To install from another profile, set the `DRUPAL_PROFILE` environment variable.
 
-The provision command also enables SDC Devel, which validates the Single Directory Components.
-
 The start command serves the site on `localhost` and prints its URL. To serve the site on another host name, set the `WEBSERVER_HOST` environment variable.
 
 The start command resolves the port, `WEBSERVER_PORT`, in this order:
@@ -135,6 +157,11 @@
 The development server can run with [XDebug](https://xdebug.org/docs/install) step-debugging. Install the XDebug PHP extension on your host first, so that `php -v` prints `with Xdebug`. Then restart the server with XDebug turned on or off:
 
 ```bash
+make debug      # restart with XDebug enabled
+make start      # restart without XDebug
+```
+
+```bash
 ahoy debug      # restart with XDebug enabled
 ahoy start      # restart without XDebug
 ```
@@ -149,26 +176,12 @@
 
 ## Coding standards
 
-The following tools check the codebase. The `drevops/eddy-tooling` package supplies the configuration file of each tool and copies it into the build. A file in the project root replaces the tooling's copy as a whole:
-- PHPCS checks PHP code against the `Drupal`, `DrupalPractice`, `DrevOps` and `PHPCompatibility` standards.
-- PHPStan analyzes PHP code statically.
-- Drupal Rector finds deprecated PHP code and fixes it.
-- Twig CS Fixer checks Twig templates.
-- TwigStan analyzes Twig templates statically.
-- Composer Normalize checks the key order and formatting of `composer.json`.
-- ESLint checks JavaScript code.
-- Stylelint checks CSS code.
-- CSpell checks the spelling.
+To run every check:
 
-To change a configuration file, copy the tooling's version into the project root, edit the copy, then run the build again:
-
 ```bash
-ahoy eject phpcs.xml    # Copy the tooling's phpcs.xml into the project root
-ahoy info               # List the committed files and the generated files
+make lint
 ```
 
-To run every check:
-
 ```bash
 ahoy lint
 ```
@@ -178,126 +191,25 @@
 To fix the issues that have an automatic fix, run the fixers:
 
 ```bash
-ahoy lint-fix
+make lint-fix
 ```
 
-### PHPStan baseline
-
-`phpstan-baseline.neon` in the project root lists the errors that PHPStan ignores. `phpstan.neon` includes it, and Drupal.org GitLab CI reads the same file, so both ignore the same errors.
-
-To write every error that PHPStan reports into the baseline, assemble the codebase, then run:
-
 ```bash
-ahoy phpstan-baseline
+ahoy lint-fix
 ```
 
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
-
-### Validating Single Directory Components
-
-[SDC Devel](https://www.drupal.org/project/sdc_devel) validates the `*.component.yml` definitions and Twig templates in `components/`. It runs on the provisioned site, so `lint` leaves it out. After you add a `components` directory, assemble, start and provision the site again, so the build links the directory and Drupal finds the components. Assembling stops the PHP server, and starting it brings the site back.
-
-To validate the components:
-
-```bash
-ahoy lint-sdc
-```
-
-The command prints every finding and fails on a Warning or a more severe finding. Notice, Info and Debug findings only print. To fail on Notice findings too, set `SDC_DEVEL_FAIL_LEVEL=notice`. The accepted levels are `emergency`, `alert`, `critical`, `error`, `warning`, `notice`, `info` and `debug`. An extension without a `components` directory passes without any check.
-
-In CI, the `test` jobs run it after they provision the site. To let the step fail without failing its job, set the `CI_SDC_DEVEL_IGNORE_FAILURE` repository variable to `1`. The job log still shows every finding.
-
 ## Testing
 
 To run every test:
 
 ```bash
-ahoy test
+make test
 ```
 
-The PHPUnit tests live in the `tests/src` directory. The tooling places its `phpunit.xml` in the build to configure PHPUnit to run the tests. It uses Drupal core's bootstrap file, `web/core/tests/bootstrap.php`, to boot Drupal before the tests run. A PHPUnit configuration file that you commit to the project root replaces the tooling's copy of the same name.
-
-To run 1 test suite:
-
 ```bash
-ahoy test-unit                    # Run Unit tests
-ahoy test-kernel                  # Run Kernel tests
-ahoy test-functional              # Run Functional tests
-ahoy test-functional-javascript   # Run FunctionalJavascript tests
+ahoy test
 ```
 
-### Running FunctionalJavascript tests
-
-FunctionalJavascript tests drive a real browser through WebDriver. By default, they use the Google Chrome installed on your machine, with a matching `chromedriver` that the first run downloads.
-
-To run the FunctionalJavascript tests with Chrome:
-
-```bash
-ahoy start
-ahoy provision
-ahoy test-functional-javascript
-ahoy browser-stop
-```
-
-The `test` and `test-functional-javascript` commands start the browser before they run the tests. The browser keeps running for the next run to reuse, so stop it with `browser-stop` when you're done.
-
-The `browser-start` command reuses a browser of the selected backend that already answers on the WebDriver port. Otherwise, it replaces this project's own browser of either backend, so you can switch `WEBDRIVER_BACKEND` without running `browser-stop` first. When anything else holds the port, `browser-start` fails and names it. The `browser-stop` command stops only this project's own browser, so the browser of another project on the same port keeps running.
-
-To run the browser in a Selenium container, start Docker and set `WEBDRIVER_BACKEND=selenium`. The container can't reach the `localhost` of your host, so start the webserver on all interfaces with `WEBSERVER_HOST=0.0.0.0`. Other machines on your network can then open the site too, so the last command stops the webserver:
-
-```bash
-WEBSERVER_HOST=0.0.0.0 ahoy start
-ahoy provision
-WEBDRIVER_BACKEND=selenium ahoy test-functional-javascript
-ahoy browser-stop
-ahoy stop
-```
-
-With Chrome, the browser reaches the webserver at `localhost`. From the Selenium container, the browser uses `host.docker.internal` on macOS and `172.17.0.1` on other systems. To use another address, set `WEBDRIVER_HOST`.
-
-Each project uses its own WebDriver port with either backend, so several projects can run FunctionalJavascript tests at the same time. The first browser start claims the first free port from 4444 and stores it in `.env`. To use a specific port, set `WEBDRIVER_PORT`.
-
-The `ForceCrystalFunctionalJavascriptTestBase` base class points the WebDriver endpoint at that port, so extend it in every FunctionalJavascript test. A test that extends `WebDriverTestBase` directly uses the default endpoint from `phpunit.xml`, unless it exports its own `MINK_DRIVER_ARGS_WEBDRIVER`.
-
-### Running specific tests
-
-To run some of the tests, pass a test file path or a PHPUnit option, such as `--filter` or `--group`, to a test command. PHPUnit runs inside `build`, so a test path starts at the extension's symlink in the assembled site:
-
-```bash
-ahoy test-unit web/modules/custom/force_crystal/tests/src/Unit/MyUnitTest.php
-ahoy test-unit -- --group=wip
-ahoy test-unit -- --filter=MyUnitTest::testSomething
-```
-
-To run PHPUnit directly, run it from `build`. Functional tests request the site at `SIMPLETEST_BASE_URL`, which `phpunit.xml` sets to `http://localhost:8000`. The site can run on another host or port, so export its URL before `cd build`:
-
-```bash
-export WEBSERVER_PORT="$(vendor/bin/eddy-info webserver-port)"
-webserver_host="$(vendor/bin/eddy-info webserver-host)"
-if [ "$webserver_host" = "0.0.0.0" ]; then webserver_host=127.0.0.1; fi
-export SIMPLETEST_BASE_URL="http://${webserver_host}:${WEBSERVER_PORT}"
-export BROWSERTEST_OUTPUT_DIRECTORY="$PWD/.logs/browser_output"
-cd build
-php -d pcov.directory=.. vendor/bin/phpunit \
-  web/modules/custom/force_crystal/tests/src/Unit/MyUnitTest.php
-php -d pcov.directory=.. vendor/bin/phpunit --group=wip
-php -d pcov.directory=.. vendor/bin/phpunit --filter=MyUnitTest::testSomething
-```
-
 ## Submit a change
 
 To report a bug or suggest a feature, open an issue in the [issue queue](https://github.com/force_crystal/force_crystal/issues). Report a security vulnerability privately, as [SECURITY.md](SECURITY.md) describes.
@@ -308,14 +220,8 @@
 
 1. Fork the repository, or create a branch in it if you have write access.
 2. Make the change and add its tests.
-3. Check the coding standards with `ahoy lint`, and run the tests with `ahoy test`.
+3. Check the coding standards with `make lint` or `ahoy lint`, and run the tests with `make test` or `ahoy test`.
 4. Open a pull request against the default branch.
-   The pull request template starts the description with `Closes #`. Add the number of the issue that the change resolves.
 
 CI runs the `Test` workflow, `test.yml`, on the pull request. Its `Test` checks build the site on each Drupal major that the extension supports.
-The `Test` checks run the PHPUnit tests on that site.
-The `Test` checks run the Jest tests.
-The `Lint` checks run the coding standards tools.
 A maintainer merges the pull request after every check passes and the review is done.
-
-The `Audit` workflow, `audit.yml`, scans the code of the pull request with CodeQL and Semgrep in its `Audit code with CodeQL and Semgrep` check. It uploads OpenSSF Scorecard, CodeQL and Semgrep results to the **Security** tab. On a private repository, the uploads need GitHub Advanced Security.
