@@ -10,12 +10,12 @@
      - PHP 8.5 or newer for Drupal 12
    - Composer
    - Node.js __VERSION__ or later with npm, for the JavaScript tools that the build installs
-   - [Ahoy](https://github.com/ahoy-cli/ahoy)
+   - Make
 2. Clone this repository.
 3. Build the site:
 
    ```bash
-   ahoy build
+   make build
    ```
 
    The build ends by printing the site URL and a one-time login link.
@@ -39,9 +39,9 @@
 The `build` command is a wrapper for 3 commands that each run 1 stage:
 
 ```bash
-ahoy assemble     # Assemble the codebase
-ahoy start        # Start the PHP server
-ahoy provision    # Provision the Drupal website
+make assemble     # Assemble the codebase
+make start        # Start the PHP server
+make provision    # Provision the Drupal website
 ```
 
 To reinstall the Drupal site without assembling the codebase again, run the `provision` command on its own.
@@ -62,16 +62,16 @@
 
 ```bash
 # Newest stable Drupal 11 release.
-DRUPAL_VERSION=11 ahoy build
+DRUPAL_VERSION=11 make build
 
 # Newest Drupal 11.4.x patch release.
-DRUPAL_VERSION=__VERSION__ ahoy build
+DRUPAL_VERSION=__VERSION__ make build
 
 # Newest Drupal 11 beta, release candidate or stable release.
-DRUPAL_VERSION=11@beta ahoy build
+DRUPAL_VERSION=11@beta make build
 
 # Newest stable Drupal 12 release, or newest pre-release if none.
-DRUPAL_VERSION=12 ahoy build
+DRUPAL_VERSION=12 make build
 ```
 
 To keep a version for every build, add a line such as `DRUPAL_VERSION=11` to `.env`. Use it to build an older major on a PHP version that the default major doesn't support.
@@ -135,8 +135,8 @@
 The development server can run with [XDebug](https://xdebug.org/docs/install) step-debugging. Install the XDebug PHP extension on your host first, so that `php -v` prints `with Xdebug`. Then restart the server with XDebug turned on or off:
 
 ```bash
-ahoy debug      # restart with XDebug enabled
-ahoy start      # restart without XDebug
+make debug      # restart with XDebug enabled
+make start      # restart without XDebug
 ```
 
 The `debug` command has the aliases `debug-on`, `xdebug` and `xdebug-on`. The `start` command has the aliases `debug-off` and `xdebug-off`.
@@ -163,14 +163,14 @@
 To change a configuration file, copy the tooling's version into the project root, edit the copy, then run the build again:
 
 ```bash
-ahoy eject phpcs.xml    # Copy the tooling's phpcs.xml into the project root
-ahoy info               # List the committed files and the generated files
+make eject phpcs.xml    # Copy the tooling's phpcs.xml into the project root
+make info               # List the committed files and the generated files
 ```
 
 To run every check:
 
 ```bash
-ahoy lint
+make lint
 ```
 
 ### Fixing coding standards issues
@@ -178,7 +178,7 @@
 To fix the issues that have an automatic fix, run the fixers:
 
 ```bash
-ahoy lint-fix
+make lint-fix
 ```
 
 ### PHPStan baseline
@@ -188,7 +188,7 @@
 To write every error that PHPStan reports into the baseline, assemble the codebase, then run:
 
 ```bash
-ahoy phpstan-baseline
+make phpstan-baseline
 ```
 
 Run the command again after you fix an error, so the baseline drops it. Commit `phpstan-baseline.neon`.
@@ -214,7 +214,7 @@
 To validate the components:
 
 ```bash
-ahoy lint-sdc
+make lint-sdc
 ```
 
 The command prints every finding and fails on a Warning or a more severe finding. Notice, Info and Debug findings only print. To fail on Notice findings too, set `SDC_DEVEL_FAIL_LEVEL=notice`. The accepted levels are `emergency`, `alert`, `critical`, `error`, `warning`, `notice`, `info` and `debug`. An extension without a `components` directory passes without any check.
@@ -226,7 +226,7 @@
 To run every test:
 
 ```bash
-ahoy test
+make test
 ```
 
 The PHPUnit tests live in the `tests/src` directory. The tooling places its `phpunit.xml` in the build to configure PHPUnit to run the tests. It uses Drupal core's bootstrap file, `web/core/tests/bootstrap.php`, to boot Drupal before the tests run. A PHPUnit configuration file that you commit to the project root replaces the tooling's copy of the same name.
@@ -234,10 +234,10 @@
 To run 1 test suite:
 
 ```bash
-ahoy test-unit                    # Run Unit tests
-ahoy test-kernel                  # Run Kernel tests
-ahoy test-functional              # Run Functional tests
-ahoy test-functional-javascript   # Run FunctionalJavascript tests
+make test-unit                    # Run Unit tests
+make test-kernel                  # Run Kernel tests
+make test-functional              # Run Functional tests
+make test-functional-javascript   # Run FunctionalJavascript tests
 ```
 
 ### Running FunctionalJavascript tests
@@ -247,10 +247,10 @@
 To run the FunctionalJavascript tests with Chrome:
 
 ```bash
-ahoy start
-ahoy provision
-ahoy test-functional-javascript
-ahoy browser-stop
+make start
+make provision
+make test-functional-javascript
+make browser-stop
 ```
 
 The `test` and `test-functional-javascript` commands start the browser before they run the tests. The browser keeps running for the next run to reuse, so stop it with `browser-stop` when you're done.
@@ -260,11 +260,11 @@
 To run the browser in a Selenium container, start Docker and set `WEBDRIVER_BACKEND=selenium`. The container can't reach the `localhost` of your host, so start the webserver on all interfaces with `WEBSERVER_HOST=0.0.0.0`. Other machines on your network can then open the site too, so the last command stops the webserver:
 
 ```bash
-WEBSERVER_HOST=0.0.0.0 ahoy start
-ahoy provision
-WEBDRIVER_BACKEND=selenium ahoy test-functional-javascript
-ahoy browser-stop
-ahoy stop
+WEBSERVER_HOST=0.0.0.0 make start
+make provision
+WEBDRIVER_BACKEND=selenium make test-functional-javascript
+make browser-stop
+make stop
 ```
 
 With Chrome, the browser reaches the webserver at `localhost`. From the Selenium container, the browser uses `host.docker.internal` on macOS and `172.17.0.1` on other systems. To use another address, set `WEBDRIVER_HOST`.
@@ -278,11 +278,13 @@
 To run some of the tests, pass a test file path or a PHPUnit option, such as `--filter` or `--group`, to a test command. PHPUnit runs inside `build`, so a test path starts at the extension's symlink in the assembled site:
 
 ```bash
-ahoy test-unit web/modules/custom/force_crystal/tests/src/Unit/MyUnitTest.php
-ahoy test-unit -- --group=wip
-ahoy test-unit -- --filter=MyUnitTest::testSomething
+make test-unit web/modules/custom/force_crystal/tests/src/Unit/MyUnitTest.php
+make test-unit -- --group=wip
+make test-unit -- --filter=MyUnitTest::testSomething
 ```
 
+With `make`, put `--` before arguments that include an option, because `make` reads an option on its command line as its own. An argument can hold a space or name a `make` target, such as `test`, only as an option value joined with `=`: `--filter='my test'` or `--filter=test`. `make` keeps 1 value per option joined with `=`, so to repeat an option, separate it from each value with a space: `--group wip --group slow`.
+
 To run PHPUnit directly, run it from `build`. Functional tests request the site at `SIMPLETEST_BASE_URL`, which `phpunit.xml` sets to `http://localhost:8000`. The site can run on another host or port, so export its URL before `cd build`:
 
 ```bash
@@ -308,7 +310,7 @@
 
 1. Fork the repository, or create a branch in it if you have write access.
 2. Make the change and add its tests.
-3. Check the coding standards with `ahoy lint`, and run the tests with `ahoy test`.
+3. Check the coding standards with `make lint`, and run the tests with `make test`.
 4. Open a pull request against the default branch.
    The pull request template starts the description with `Closes #`. Add the number of the issue that the change resolves.
 
