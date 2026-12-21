@@ -10,11 +10,16 @@
      - PHP 8.5 or newer for Drupal 12
    - Composer
    - Node.js __VERSION__ or later with npm, for the JavaScript tools that the build installs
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
 
@@ -39,6 +44,12 @@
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
@@ -62,6 +73,20 @@
 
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
@@ -135,6 +160,11 @@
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
@@ -161,6 +191,11 @@
 To change a configuration file, copy the tooling's version into the project root, edit the copy, then run the build again:
 
 ```bash
+make eject phpcs.xml    # Copy the tooling's phpcs.xml into the project root
+make info               # List the committed files and the generated files
+```
+
+```bash
 ahoy eject phpcs.xml    # Copy the tooling's phpcs.xml into the project root
 ahoy info               # List the committed files and the generated files
 ```
@@ -168,6 +203,10 @@
 To run every check:
 
 ```bash
+make lint
+```
+
+```bash
 ahoy lint
 ```
 
@@ -176,6 +215,10 @@
 To fix the issues that have an automatic fix, run the fixers:
 
 ```bash
+make lint-fix
+```
+
+```bash
 ahoy lint-fix
 ```
 
@@ -186,6 +229,10 @@
 To write every error that PHPStan reports into the baseline, assemble the codebase, then run:
 
 ```bash
+make phpstan-baseline
+```
+
+```bash
 ahoy phpstan-baseline
 ```
 
@@ -198,6 +245,10 @@
 To validate the components:
 
 ```bash
+make lint-sdc
+```
+
+```bash
 ahoy lint-sdc
 ```
 
@@ -210,6 +261,10 @@
 To run every test:
 
 ```bash
+make test
+```
+
+```bash
 ahoy test
 ```
 
@@ -218,6 +273,13 @@
 To run 1 test suite:
 
 ```bash
+make test-unit                    # Run Unit tests
+make test-kernel                  # Run Kernel tests
+make test-functional              # Run Functional tests
+make test-functional-javascript   # Run FunctionalJavascript tests
+```
+
+```bash
 ahoy test-unit                    # Run Unit tests
 ahoy test-kernel                  # Run Kernel tests
 ahoy test-functional              # Run Functional tests
@@ -231,6 +293,13 @@
 To run the FunctionalJavascript tests with Chrome:
 
 ```bash
+make start
+make provision
+make test-functional-javascript
+make browser-stop
+```
+
+```bash
 ahoy start
 ahoy provision
 ahoy test-functional-javascript
@@ -244,6 +313,14 @@
 To run the browser in a Selenium container, start Docker and set `WEBDRIVER_BACKEND=selenium`. The container can't reach the `localhost` of your host, so start the webserver on all interfaces with `WEBSERVER_HOST=0.0.0.0`. Other machines on your network can then open the site too, so the last command stops the webserver:
 
 ```bash
+WEBSERVER_HOST=0.0.0.0 make start
+make provision
+WEBDRIVER_BACKEND=selenium make test-functional-javascript
+make browser-stop
+make stop
+```
+
+```bash
 WEBSERVER_HOST=0.0.0.0 ahoy start
 ahoy provision
 WEBDRIVER_BACKEND=selenium ahoy test-functional-javascript
@@ -262,6 +339,14 @@
 To run some of the tests, pass a test file path or a PHPUnit option, such as `--filter` or `--group`, to a test command. PHPUnit runs inside `build`, so a test path starts at the extension's symlink in the assembled site:
 
 ```bash
+make test-unit web/modules/custom/force_crystal/tests/src/Unit/MyUnitTest.php
+make test-unit -- --group=wip
+make test-unit -- --filter=MyUnitTest::testSomething
+```
+
+With `make`, put `--` before arguments that include an option, because `make` reads an option on its command line as its own. An argument can hold a space or name a `make` target, such as `test`, only as an option value joined with `=`: `--filter='my test'` or `--filter=test`. `make` keeps 1 value per option joined with `=`, so to repeat an option, separate it from each value with a space: `--group wip --group slow`.
+
+```bash
 ahoy test-unit web/modules/custom/force_crystal/tests/src/Unit/MyUnitTest.php
 ahoy test-unit -- --group=wip
 ahoy test-unit -- --filter=MyUnitTest::testSomething
@@ -292,7 +377,7 @@
 
 1. Fork the repository, or create a branch in it if you have write access.
 2. Make the change and add its tests.
-3. Check the coding standards with `ahoy lint`, and run the tests with `ahoy test`.
+3. Check the coding standards with `make lint` or `ahoy lint`, and run the tests with `make test` or `ahoy test`.
 4. Open a pull request against the default branch.
    The pull request template starts the description with `Closes #`. Add the number of the issue that the change resolves.
 
