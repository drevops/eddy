@@ -10,12 +10,14 @@
      - PHP 8.5 or newer for Drupal 12
    - Composer
    - Node.js __VERSION__ or later with npm, for the JavaScript tools that the build installs
-   - [Ahoy](https://github.com/ahoy-cli/ahoy)
 2. Clone this repository.
 3. Build the site:
 
    ```bash
-   ahoy build
+   scripts/eddy-tooling          # Install the tooling
+   vendor/bin/eddy-assemble      # Assemble the codebase
+   vendor/bin/eddy-start         # Start the PHP server
+   vendor/bin/eddy-provision     # Provision the Drupal website
    ```
 
    The build ends by printing the site URL and a one-time login link.
@@ -36,20 +38,10 @@
 
 The assembled codebase goes in the `build` directory, with the extension's files symlinked into the Drupal site. Before the assemble command replaces an earlier build, it stops the PHP server that serves that build.
 
-The `build` command is a wrapper for 3 commands that each run 1 stage:
+To reinstall the Drupal site without assembling the codebase again, run `vendor/bin/eddy-provision` on its own.
 
-```bash
-ahoy assemble     # Assemble the codebase
-ahoy start        # Start the PHP server
-ahoy provision    # Provision the Drupal website
-```
+`vendor/bin/eddy-info` prints a read-only summary of the environment, such as the PHP, Drupal and Drush versions, the site URL and the database path. `vendor/bin/eddy-login` prints a new one-time login link.
 
-To reinstall the Drupal site without assembling the codebase again, run the `provision` command on its own.
-
-The `info` command prints a read-only summary of the environment, such as the PHP, Drupal and Drush versions, the site URL and the database path. The `login` command prints a new one-time login link.
-
-The `reset` command stops the development server and the browser that the FunctionalJavascript tests use, and removes the `build`, `.logs` and `vendor` directories.
-
 ### Drupal versions
 
 The `DRUPAL_VERSION` variable sets the Drupal version that the build assembles. The build takes the first of these sources that holds a value, and an empty value counts as unset:
@@ -62,16 +54,20 @@
 
 ```bash
 # Newest stable Drupal 11 release.
-DRUPAL_VERSION=11 ahoy build
+DRUPAL_VERSION=11 vendor/bin/eddy-assemble
 
 # Newest Drupal 11.4.x patch release.
-DRUPAL_VERSION=__VERSION__ ahoy build
+DRUPAL_VERSION=__VERSION__ vendor/bin/eddy-assemble
 
 # Newest Drupal 11 beta, release candidate or stable release.
-DRUPAL_VERSION=11@beta ahoy build
+DRUPAL_VERSION=11@beta vendor/bin/eddy-assemble
 
 # Newest stable Drupal 12 release, or newest pre-release if none.
-DRUPAL_VERSION=12 ahoy build
+DRUPAL_VERSION=12 vendor/bin/eddy-assemble
+
+# After any of them, start the server and install the site.
+vendor/bin/eddy-start
+vendor/bin/eddy-provision
 ```
 
 To keep a version for every build, add a line such as `DRUPAL_VERSION=11` to `.env`. Use it to build an older major on a PHP version that the default major doesn't support.
@@ -135,14 +131,10 @@
 The development server can run with [XDebug](https://xdebug.org/docs/install) step-debugging. Install the XDebug PHP extension on your host first, so that `php -v` prints `with Xdebug`. Then restart the server with XDebug turned on or off:
 
 ```bash
-ahoy debug      # restart with XDebug enabled
-ahoy start      # restart without XDebug
+XDEBUG=1 vendor/bin/eddy-start    # restart with XDebug enabled
+vendor/bin/eddy-start             # restart without XDebug
 ```
 
-The `debug` command has the aliases `debug-on`, `xdebug` and `xdebug-on`. The `start` command has the aliases `debug-off` and `xdebug-off`.
-
-When the command line of the running server already holds `xdebug.mode=debug`, the `debug` command skips the restart.
-
 The XDebug settings apply only to the development server, so the tests still collect code coverage with [pcov](https://github.com/krakjoe/pcov).
 
 With XDebug on, every request starts a debug session, so a browser extension that sets the XDebug trigger has no effect. To skip debugging, stop listening in your IDE.
@@ -163,14 +155,24 @@
 To change a configuration file, copy the tooling's version into the project root, edit the copy, then run the build again:
 
 ```bash
-ahoy eject phpcs.xml    # Copy the tooling's phpcs.xml into the project root
-ahoy info               # List the committed files and the generated files
+vendor/bin/eddy-eject phpcs.xml    # Copy the tooling's phpcs.xml into the project root
+vendor/bin/eddy-info               # List the committed files and the generated files
 ```
 
 To run every check:
 
 ```bash
-ahoy lint
+cd build
+vendor/bin/phpcs
+vendor/bin/phpstan
+vendor/bin/rector --clear-cache --dry-run
+vendor/bin/twig-cs-fixer
+vendor/bin/twigstan
+composer normalize --dry-run ../composer.json
+npm run lint-js
+npm run lint-css
+cd ..
+vendor/bin/eddy-lint-spell
 ```
 
 ### Fixing coding standards issues
@@ -178,7 +180,14 @@
 To fix the issues that have an automatic fix, run the fixers:
 
 ```bash
-ahoy lint-fix
+cd build
+vendor/bin/rector --clear-cache
+vendor/bin/phpcbf
+vendor/bin/twig-cs-fixer --no-cache --fix
+composer normalize ../composer.json
+npm run lint-fix-js
+npm run lint-fix-css
+cd ..
 ```
 
 ### PHPStan baseline
@@ -188,7 +197,7 @@
 To write every error that PHPStan reports into the baseline, assemble the codebase, then run:
 
 ```bash
-ahoy phpstan-baseline
+vendor/bin/eddy-phpstan-baseline
 ```
 
 Run the command again after you fix an error, so the baseline drops it. Commit `phpstan-baseline.neon`.
@@ -214,7 +223,7 @@
 To validate the components:
 
 ```bash
-ahoy lint-sdc
+vendor/bin/eddy-lint-sdc
 ```
 
 The command prints every finding and fails on a Warning or a more severe finding. Notice, Info and Debug findings only print. To fail on Notice findings too, set `SDC_DEVEL_FAIL_LEVEL=notice`. The accepted levels are `emergency`, `alert`, `critical`, `error`, `warning`, `notice`, `info` and `debug`. An extension without a `components` directory passes without any check.
@@ -226,7 +235,19 @@
 To run every test:
 
 ```bash
-ahoy test
+vendor/bin/eddy-browser-start
+export WEBDRIVER_PORT="$(vendor/bin/eddy-info webdriver-port)"
+export WEBDRIVER_BACKEND="$(vendor/bin/eddy-info webdriver-backend)"
+export WEBDRIVER_HOST="$(vendor/bin/eddy-info webdriver-host)"
+export WEBSERVER_PORT="$(vendor/bin/eddy-info webserver-port)"
+webserver_host="$(vendor/bin/eddy-info webserver-host)"
+if [ "$webserver_host" = "0.0.0.0" ]; then webserver_host=127.0.0.1; fi
+export SIMPLETEST_BASE_URL="http://${webserver_host}:${WEBSERVER_PORT}"
+export BROWSERTEST_OUTPUT_DIRECTORY="$PWD/.logs/browser_output"
+cd build
+php -d pcov.directory=.. vendor/bin/phpunit
+npm test
+cd ..
 ```
 
 The PHPUnit tests live in the `tests/src` directory. The tooling places its `phpunit.xml` in the build to configure PHPUnit to run the tests. It uses Drupal core's bootstrap file, `web/core/tests/bootstrap.php`, to boot Drupal before the tests run. A PHPUnit configuration file that you commit to the project root replaces the tooling's copy of the same name.
@@ -234,10 +255,15 @@
 To run 1 test suite:
 
 ```bash
-ahoy test-unit                    # Run Unit tests
-ahoy test-kernel                  # Run Kernel tests
-ahoy test-functional              # Run Functional tests
-ahoy test-functional-javascript   # Run FunctionalJavascript tests
+export WEBSERVER_PORT="$(vendor/bin/eddy-info webserver-port)"
+webserver_host="$(vendor/bin/eddy-info webserver-host)"
+if [ "$webserver_host" = "0.0.0.0" ]; then webserver_host=127.0.0.1; fi
+export SIMPLETEST_BASE_URL="http://${webserver_host}:${WEBSERVER_PORT}"
+export BROWSERTEST_OUTPUT_DIRECTORY="$PWD/.logs/browser_output"
+cd build
+php -d pcov.directory=.. vendor/bin/phpunit --testsuite unit
+php -d pcov.directory=.. vendor/bin/phpunit --testsuite kernel
+php -d pcov.directory=.. vendor/bin/phpunit --testsuite functional
 ```
 
 ### Running FunctionalJavascript tests
@@ -247,24 +273,42 @@
 To run the FunctionalJavascript tests with Chrome:
 
 ```bash
-ahoy start
-ahoy provision
-ahoy test-functional-javascript
-ahoy browser-stop
+vendor/bin/eddy-start
+vendor/bin/eddy-provision
+vendor/bin/eddy-browser-start
+export WEBDRIVER_PORT="$(vendor/bin/eddy-info webdriver-port)"
+export WEBDRIVER_BACKEND="$(vendor/bin/eddy-info webdriver-backend)"
+export WEBDRIVER_HOST="$(vendor/bin/eddy-info webdriver-host)"
+export WEBSERVER_PORT="$(vendor/bin/eddy-info webserver-port)"
+webserver_host="$(vendor/bin/eddy-info webserver-host)"
+if [ "$webserver_host" = "0.0.0.0" ]; then webserver_host=127.0.0.1; fi
+export SIMPLETEST_BASE_URL="http://${webserver_host}:${WEBSERVER_PORT}"
+export BROWSERTEST_OUTPUT_DIRECTORY="$PWD/.logs/browser_output"
+cd build
+php -d pcov.directory=.. vendor/bin/phpunit --testsuite functional-javascript
+cd ..
+vendor/bin/eddy-browser-stop
 ```
 
-The `test` and `test-functional-javascript` commands start the browser before they run the tests. The browser keeps running for the next run to reuse, so stop it with `browser-stop` when you're done.
-
-The `browser-start` command reuses a browser of the selected backend that already answers on the WebDriver port. Otherwise, it replaces this project's own browser of either backend, so you can switch `WEBDRIVER_BACKEND` without running `browser-stop` first. When anything else holds the port, `browser-start` fails and names it. The `browser-stop` command stops only this project's own browser, so the browser of another project on the same port keeps running.
-
 To run the browser in a Selenium container, start Docker and set `WEBDRIVER_BACKEND=selenium`. The container can't reach the `localhost` of your host, so start the webserver on all interfaces with `WEBSERVER_HOST=0.0.0.0`. Other machines on your network can then open the site too, so the last command stops the webserver:
 
 ```bash
-WEBSERVER_HOST=0.0.0.0 ahoy start
-ahoy provision
-WEBDRIVER_BACKEND=selenium ahoy test-functional-javascript
-ahoy browser-stop
-ahoy stop
+WEBSERVER_HOST=0.0.0.0 vendor/bin/eddy-start
+vendor/bin/eddy-provision
+WEBDRIVER_BACKEND=selenium vendor/bin/eddy-browser-start
+export WEBDRIVER_PORT="$(vendor/bin/eddy-info webdriver-port)"
+export WEBDRIVER_HOST="$(vendor/bin/eddy-info webdriver-host)"
+export WEBSERVER_PORT="$(vendor/bin/eddy-info webserver-port)"
+webserver_host="$(vendor/bin/eddy-info webserver-host)"
+if [ "$webserver_host" = "0.0.0.0" ]; then webserver_host=127.0.0.1; fi
+export SIMPLETEST_BASE_URL="http://${webserver_host}:${WEBSERVER_PORT}"
+export BROWSERTEST_OUTPUT_DIRECTORY="$PWD/.logs/browser_output"
+cd build
+WEBDRIVER_BACKEND=selenium php -d pcov.directory=.. vendor/bin/phpunit \
+  --testsuite functional-javascript
+cd ..
+vendor/bin/eddy-browser-stop
+vendor/bin/eddy-stop
 ```
 
 With Chrome, the browser reaches the webserver at `localhost`. From the Selenium container, the browser uses `host.docker.internal` on macOS and `172.17.0.1` on other systems. To use another address, set `WEBDRIVER_HOST`.
@@ -273,19 +317,13 @@
 
 The `ForceCrystalFunctionalJavascriptTestBase` base class points the WebDriver endpoint at that port, so extend it in every FunctionalJavascript test. A test that extends `WebDriverTestBase` directly uses the default endpoint from `phpunit.xml`, unless it exports its own `MINK_DRIVER_ARGS_WEBDRIVER`.
 
+The commands in this section export the backend, host and port that `eddy-info` reads from your shell and `.env`, so `.env` values reach the tests.
+
 ### Running specific tests
 
 To run some of the tests, pass a test file path or a PHPUnit option, such as `--filter` or `--group`, to a test command. PHPUnit runs inside `build`, so a test path starts at the extension's symlink in the assembled site:
 
 ```bash
-ahoy test-unit web/modules/custom/force_crystal/tests/src/Unit/MyUnitTest.php
-ahoy test-unit -- --group=wip
-ahoy test-unit -- --filter=MyUnitTest::testSomething
-```
-
-To run PHPUnit directly, run it from `build`. Functional tests request the site at `SIMPLETEST_BASE_URL`, which `phpunit.xml` sets to `http://localhost:8000`. The site can run on another host or port, so export its URL before `cd build`:
-
-```bash
 export WEBSERVER_PORT="$(vendor/bin/eddy-info webserver-port)"
 webserver_host="$(vendor/bin/eddy-info webserver-host)"
 if [ "$webserver_host" = "0.0.0.0" ]; then webserver_host=127.0.0.1; fi
@@ -308,7 +346,7 @@
 
 1. Fork the repository, or create a branch in it if you have write access.
 2. Make the change and add its tests.
-3. Check the coding standards with `ahoy lint`, and run the tests with `ahoy test`.
+3. Check the coding standards and run the tests with the commands in [Coding standards](#coding-standards) and [Testing](#testing).
 4. Open a pull request against the default branch.
    The pull request template starts the description with `Closes #`. Add the number of the issue that the change resolves.
 
