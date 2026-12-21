# Contributing

This guide is for developers working on this extension. Follow it to build a local Drupal site with the extension, check the coding standards, run the tests and submit a change.

## Local development

1. Install the following tools:
   - PHP with SQLite support, in the version that your Drupal major needs. The build defaults to the newest major in this list, as [Drupal versions](#drupal-versions) describes:
<!-- #;< DRUPAL_11 -->
     - PHP 8.3 or newer for Drupal 11
<!-- #;> DRUPAL_11 -->
<!-- #;< DRUPAL_12 -->
     - PHP 8.5 or newer for Drupal 12
<!-- #;> DRUPAL_12 -->
   - Composer
<!-- #;< DEV_NPM -->
   - Node.js 22.22.2 or later with npm, for the JavaScript tools that the build installs
<!-- #;> DEV_NPM -->
<!-- #;< DEV_MAKEFILE -->
   - Make
<!-- #;> DEV_MAKEFILE -->
<!-- #;< DEV_AHOY -->
   - [Ahoy](https://github.com/ahoy-cli/ahoy), optional, as an alternative to `make`
<!-- #;> DEV_AHOY -->
<!-- #;< DEV_DEVCONTAINER -->

   Or skip them and open the repository in its [dev container](https://eddy.drevops.com/development/dev-container), in Codespaces, DevPod or VS Code, which has them all.
<!-- #;> DEV_DEVCONTAINER -->
2. Clone this repository.
3. Build the site:
<!-- #;< DEV_MAKEFILE -->

   ```bash
   make build
   ```
<!-- #;> DEV_MAKEFILE -->
<!-- #;< DEV_AHOY -->

   ```bash
   ahoy build
   ```
<!-- #;> DEV_AHOY -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->

   ```bash
   scripts/eddy-tooling          # Install the tooling
   vendor/bin/eddy-assemble      # Assemble the codebase
   vendor/bin/eddy-start         # Start the PHP server
   vendor/bin/eddy-provision     # Provision the Drupal website
   ```
<!-- #;> DEV_NO_COMMAND_WRAPPER -->

   The build ends by printing the site URL and a one-time login link.

## Building website

The build runs in 3 stages: it assembles the codebase, starts the PHP server and provisions a Drupal site with this extension enabled. The [`drevops/eddy-tooling`](https://github.com/drevops/eddy-tooling) package provides a command for each stage. `scripts/eddy-tooling` installs that package into `vendor/`. CI runs the same commands to build and test this extension.

Never modify `scripts/eddy-tooling`, by hand or with AI. It comes from Eddy. A scaffold update replaces it with the copy from the new release. To change what a tooling command does, declare a patch for the package, as [Patching dependencies](#patching-dependencies) shows.

`scripts/eddy-tooling` installs the newest release that the constraint in `scripts/.eddy-tooling-version` allows. When the file is missing, it installs the newest release and records its constraint there, such as `~1.4.0`. Commit the file, or every fresh checkout and CI run installs the newest release on its own. Each scaffold update refreshes the constraint to the newest release. To hold the extension on other releases, change the line and commit the file. The script runs Composer again only in these cases:

- The constraint changes.
- The patches declared for the package change, or a local patch file changes.
- A command of the package is missing from `vendor/bin`.

To pick up a newer release that the constraint allows, remove `vendor/` and build again.

The assembled codebase goes in the `build` directory, with the extension's files symlinked into the Drupal site. Before the assemble command replaces an earlier build, it stops the PHP server that serves that build.
<!-- #;< DEV_COMMAND_WRAPPER -->

The `build` command is a wrapper for 3 commands that each run 1 stage:
<!-- #;> DEV_COMMAND_WRAPPER -->
<!-- #;< DEV_MAKEFILE -->

```bash
make assemble     # Assemble the codebase
make start        # Start the PHP server
make provision    # Provision the Drupal website
```
<!-- #;> DEV_MAKEFILE -->
<!-- #;< DEV_AHOY -->

```bash
ahoy assemble     # Assemble the codebase
ahoy start        # Start the PHP server
ahoy provision    # Provision the Drupal website
```
<!-- #;> DEV_AHOY -->
<!-- #;< DEV_COMMAND_WRAPPER -->

To reinstall the Drupal site without assembling the codebase again, run the `provision` command on its own.

The `info` command prints a read-only summary of the environment, such as the PHP, Drupal and Drush versions, the site URL and the database path. The `login` command prints a new one-time login link.

The `reset` command stops the development server and the browser that the FunctionalJavascript tests use, and removes the `build`, `.logs` and `vendor` directories.
<!-- #;> DEV_COMMAND_WRAPPER -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->

To reinstall the Drupal site without assembling the codebase again, run `vendor/bin/eddy-provision` on its own.

`vendor/bin/eddy-info` prints a read-only summary of the environment, such as the PHP, Drupal and Drush versions, the site URL and the database path. `vendor/bin/eddy-login` prints a new one-time login link.
<!-- #;> DEV_NO_COMMAND_WRAPPER -->

### Drupal versions

The `DRUPAL_VERSION` variable sets the Drupal version that the build assembles. The build takes the first of these sources that holds a value, and an empty value counts as unset:

1. `DRUPAL_VERSION` in your shell, such as a prefix to the build command.
2. A `DRUPAL_VERSION` line in the `.env` file of the project root.
3. The newest Drupal major in the `core_version_requirement` of the `.info.yml` file that has a stable release. When none of them has one, the build takes the lowest.

To build another Drupal version for 1 run, set `DRUPAL_VERSION` when you run the build:
<!-- #;< DEV_MAKEFILE -->

```bash
# Newest stable Drupal 11 release.
DRUPAL_VERSION=11 make build

# Newest Drupal 11.4.x patch release.
DRUPAL_VERSION=11.4.0 make build

# Newest Drupal 11 beta, release candidate or stable release.
DRUPAL_VERSION=11@beta make build

# Newest stable Drupal 12 release, or newest pre-release if none.
DRUPAL_VERSION=12 make build
```
<!-- #;> DEV_MAKEFILE -->
<!-- #;< DEV_AHOY -->

```bash
# Newest stable Drupal 11 release.
DRUPAL_VERSION=11 ahoy build

# Newest Drupal 11.4.x patch release.
DRUPAL_VERSION=11.4.0 ahoy build

# Newest Drupal 11 beta, release candidate or stable release.
DRUPAL_VERSION=11@beta ahoy build

# Newest stable Drupal 12 release, or newest pre-release if none.
DRUPAL_VERSION=12 ahoy build
```
<!-- #;> DEV_AHOY -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->

```bash
# Newest stable Drupal 11 release.
DRUPAL_VERSION=11 vendor/bin/eddy-assemble

# Newest Drupal 11.4.x patch release.
DRUPAL_VERSION=11.4.0 vendor/bin/eddy-assemble

# Newest Drupal 11 beta, release candidate or stable release.
DRUPAL_VERSION=11@beta vendor/bin/eddy-assemble

# Newest stable Drupal 12 release, or newest pre-release if none.
DRUPAL_VERSION=12 vendor/bin/eddy-assemble

# After any of them, start the server and install the site.
vendor/bin/eddy-start
vendor/bin/eddy-provision
```
<!-- #;> DEV_NO_COMMAND_WRAPPER -->

To keep a version for every build, add a line such as `DRUPAL_VERSION=11` to `.env`. Use it to build an older major on a PHP version that the default major doesn't support.

The build pins Drupal core to the newest release that matches `DRUPAL_VERSION` and prints that release. A version without a stable release resolves to its newest pre-release.

The build resolves its dependencies for 1 PHP version: the `config.platform.php` of `composer.dev.json` or `composer.json` when either sets one, and the PHP that runs the build otherwise. A `config.platform.php` in your global Composer configuration doesn't apply. Before the build changes anything, it checks that PHP version and the PHP that runs the build against the requirement of the Drupal release. When either doesn't meet the requirement, the build stops and names the PHP version that the release requires.

Every other dependency installs its most stable release that supports that core and that PHP version. It installs a pre-release or a development branch only when no stable release fits. The build output lists every dependency from a development branch.

### Patching dependencies

The build installs [`cweagans/composer-patches`](https://github.com/cweagans/composer-patches) 2.x and applies the patches declared in the `patches` section of `composer.json`, or of a `composer.dev.json` in the project root. Keep local patch files in the `patches` directory and reference them by their path:

```json
"extra": {
    "patches": {
        "drupal/core": {
            "Describe what the patch fixes": "patches/core-fix.patch"
        }
    }
}
```

A patch that no longer applies fails the build. `scripts/eddy-tooling` applies the patches declared for `drevops/eddy-tooling` when it installs the tooling into `vendor/`, so those patches stay out of the build. Give each remote patch for `drevops/eddy-tooling` a `sha256` key with the checksum of the patch file, or `scripts/eddy-tooling` stops.

`composer.json` ships with the extension, so a site that installs the extension with composer-patches 2.x applies the patches declared there too. That site has no `patches/` directory, so reference each patch in `composer.json` by a public URL.

### Providing `GITHUB_TOKEN`

To avoid GitHub API rate limits, set the `GITHUB_TOKEN` environment variable to a GitHub personal access token. The build passes the token to its own Composer commands through `COMPOSER_AUTH` and leaves your global Composer configuration as it is.

When `COMPOSER_AUTH` is already set, in your shell or in `.env`, the build uses it as it is and leaves `GITHUB_TOKEN` out. If that `COMPOSER_AUTH` holds no GitHub credentials, add the token to it as `{"github-oauth": {"github.com": "<token>"}}`, or remove it from both your shell and `.env`.

### Provisioning the website

The provision command installs a Drupal site from the `standard` profile. It enables the extension and every `drupal/*` module and theme in the `suggest` section of `composer.json`. To install from another profile, set the `DRUPAL_PROFILE` environment variable.
<!-- #;< DEV_SDC -->

The provision command also enables SDC Devel, which validates the Single Directory Components.
<!-- #;> DEV_SDC -->

The start command serves the site on `localhost` and prints its URL. To serve the site on another host name, set the `WEBSERVER_HOST` environment variable.

The start command resolves the port, `WEBSERVER_PORT`, in this order:

1. **`WEBSERVER_PORT` exported in the shell** - used as is. For a one-off run, prefix a command with `WEBSERVER_PORT=9000`.
2. **A `WEBSERVER_PORT` line in the `.env` file of the project root** - used as is. The start command leaves the line unchanged, so the `start`, `stop`, `provision`, `drush` and `login` commands all use the same port.
3. **Neither** - the start command finds the first free port from 8000 to 8099 and writes it to `.env` as `WEBSERVER_PORT=NNNN`.

The stop command looks for the server on the port that this order resolves. To have the start command pick a new port in place of the one in `.env`:

1. Run the stop command while `.env` still names the old port.
2. Delete the `WEBSERVER_PORT` line from `.env`.
3. Run the start command again.

The assemble, start and stop commands stop only the webserver that serves the `build/web` directory of this project. Another process on the port keeps running, such as the server of another project that recorded the same port. In that case, the start command fails and names the process. Stop that process, or set `WEBSERVER_PORT` in `.env` to a free port.

The site's database is the SQLite file `build/site_[EXTENSION_NAME].sqlite`. To browse its tables, open the file in [DB Browser for SQLite](https://sqlitebrowser.org/).

### Step-debugging with XDebug

The development server can run with [XDebug](https://xdebug.org/docs/install) step-debugging. Install the XDebug PHP extension on your host first, so that `php -v` prints `with Xdebug`. Then restart the server with XDebug turned on or off:
<!-- #;< DEV_MAKEFILE -->

```bash
make debug      # restart with XDebug enabled
make start      # restart without XDebug
```
<!-- #;> DEV_MAKEFILE -->
<!-- #;< DEV_AHOY -->

```bash
ahoy debug      # restart with XDebug enabled
ahoy start      # restart without XDebug
```
<!-- #;> DEV_AHOY -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->

```bash
XDEBUG=1 vendor/bin/eddy-start    # restart with XDebug enabled
vendor/bin/eddy-start             # restart without XDebug
```
<!-- #;> DEV_NO_COMMAND_WRAPPER -->
<!-- #;< DEV_COMMAND_WRAPPER -->

The `debug` command has the aliases `debug-on`, `xdebug` and `xdebug-on`. The `start` command has the aliases `debug-off` and `xdebug-off`.

When the command line of the running server already holds `xdebug.mode=debug`, the `debug` command skips the restart.
<!-- #;> DEV_COMMAND_WRAPPER -->

The XDebug settings apply only to the development server, so the tests still collect code coverage with [pcov](https://github.com/krakjoe/pcov).

With XDebug on, every request starts a debug session, so a browser extension that sets the XDebug trigger has no effect. To skip debugging, stop listening in your IDE.

## Coding standards

<!-- #;< DEV_LINT -->
The following tools check the codebase. The `drevops/eddy-tooling` package supplies the configuration file of each tool and copies it into the build. A file in the project root replaces the tooling's copy as a whole:
<!-- #;> DEV_LINT -->
<!-- #;< DEV_PHPCS -->
- PHPCS checks PHP code against the `Drupal`, `DrupalPractice`, `DrevOps` and `PHPCompatibility` standards.
<!-- #;> DEV_PHPCS -->
<!-- #;< DEV_PHPSTAN -->
- PHPStan analyzes PHP code statically.
<!-- #;> DEV_PHPSTAN -->
<!-- #;< DEV_RECTOR -->
- Drupal Rector finds deprecated PHP code and fixes it.
<!-- #;> DEV_RECTOR -->
<!-- #;< DEV_TWIGCS -->
- Twig CS Fixer checks Twig templates.
<!-- #;> DEV_TWIGCS -->
<!-- #;< DEV_ESLINT -->
- ESLint checks JavaScript code.
<!-- #;> DEV_ESLINT -->
<!-- #;< DEV_STYLELINT -->
- Stylelint checks CSS code.
<!-- #;> DEV_STYLELINT -->
<!-- #;< DEV_CSPELL -->
- CSpell checks the spelling.
<!-- #;> DEV_CSPELL -->
<!-- #;< DEV_LINT -->

To change a configuration file, copy the tooling's version into the project root, edit the copy, then run the build again:
<!-- #;< DEV_MAKEFILE -->

```bash
make eject phpcs.xml    # Copy the tooling's phpcs.xml into the project root
make info               # List the committed files and the generated files
```
<!-- #;> DEV_MAKEFILE -->
<!-- #;< DEV_AHOY -->

```bash
ahoy eject phpcs.xml    # Copy the tooling's phpcs.xml into the project root
ahoy info               # List the committed files and the generated files
```
<!-- #;> DEV_AHOY -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->

```bash
vendor/bin/eddy-eject phpcs.xml    # Copy the tooling's phpcs.xml into the project root
vendor/bin/eddy-info               # List the committed files and the generated files
```
<!-- #;> DEV_NO_COMMAND_WRAPPER -->
<!-- #;> DEV_LINT -->

To run every check:
<!-- #;< DEV_MAKEFILE -->

```bash
make lint
```
<!-- #;> DEV_MAKEFILE -->
<!-- #;< DEV_AHOY -->

```bash
ahoy lint
```
<!-- #;> DEV_AHOY -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->

```bash
cd build
#;< DEV_PHPCS
vendor/bin/phpcs
#;> DEV_PHPCS
#;< DEV_PHPSTAN
vendor/bin/phpstan
#;> DEV_PHPSTAN
#;< DEV_RECTOR
vendor/bin/rector --clear-cache --dry-run
#;> DEV_RECTOR
#;< DEV_TWIGCS
vendor/bin/twig-cs-fixer
#;> DEV_TWIGCS
#;< DEV_ESLINT
npm run lint-js
#;> DEV_ESLINT
#;< DEV_STYLELINT
npm run lint-css
#;> DEV_STYLELINT
#;< DEV_CSPELL
cd ..
vendor/bin/eddy-lint-spell
#;> DEV_CSPELL
```
<!-- #;> DEV_NO_COMMAND_WRAPPER -->

### Fixing coding standards issues

To fix the issues that have an automatic fix, run the fixers:
<!-- #;< DEV_MAKEFILE -->

```bash
make lint-fix
```
<!-- #;> DEV_MAKEFILE -->
<!-- #;< DEV_AHOY -->

```bash
ahoy lint-fix
```
<!-- #;> DEV_AHOY -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->

```bash
cd build
#;< DEV_RECTOR
vendor/bin/rector --clear-cache
#;> DEV_RECTOR
#;< DEV_PHPCS
vendor/bin/phpcbf
#;> DEV_PHPCS
#;< DEV_TWIGCS
vendor/bin/twig-cs-fixer --no-cache --fix
#;> DEV_TWIGCS
#;< DEV_ESLINT
npm run lint-fix-js
#;> DEV_ESLINT
#;< DEV_STYLELINT
npm run lint-fix-css
#;> DEV_STYLELINT
cd ..
```
<!-- #;> DEV_NO_COMMAND_WRAPPER -->
<!-- #;< DEV_PHPSTAN -->

### PHPStan baseline

`phpstan-baseline.neon` in the project root lists the errors that PHPStan ignores. `phpstan.neon` includes it, and Drupal.org GitLab CI reads the same file, so both ignore the same errors.

To write every error that PHPStan reports into the baseline, assemble the codebase, then run:
<!-- #;< DEV_MAKEFILE -->

```bash
make phpstan-baseline
```
<!-- #;> DEV_MAKEFILE -->
<!-- #;< DEV_AHOY -->

```bash
ahoy phpstan-baseline
```
<!-- #;> DEV_AHOY -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->

```bash
vendor/bin/eddy-phpstan-baseline
```
<!-- #;> DEV_NO_COMMAND_WRAPPER -->

Run the command again after you fix an error, so the baseline drops it. Commit `phpstan-baseline.neon`.
<!-- #;> DEV_PHPSTAN -->
<!-- #;< DEV_SDC -->

### Validating Single Directory Components

[SDC Devel](https://www.drupal.org/project/sdc_devel) validates the `*.component.yml` definitions and Twig templates in `components/`. It runs on the provisioned site, so `lint` leaves it out. After you add a `components` directory, assemble, start and provision the site again, so the build links the directory and Drupal finds the components. Assembling stops the PHP server, and starting it brings the site back.

To validate the components:
<!-- #;< DEV_MAKEFILE -->

```bash
make lint-sdc
```
<!-- #;> DEV_MAKEFILE -->
<!-- #;< DEV_AHOY -->

```bash
ahoy lint-sdc
```
<!-- #;> DEV_AHOY -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->

```bash
vendor/bin/eddy-lint-sdc
```
<!-- #;> DEV_NO_COMMAND_WRAPPER -->

The command prints every finding and fails on a Warning or a more severe finding. Notice, Info and Debug findings only print. To fail on Notice findings too, set `SDC_DEVEL_FAIL_LEVEL=notice`. The accepted levels are `emergency`, `alert`, `critical`, `error`, `warning`, `notice`, `info` and `debug`. An extension without a `components` directory passes without any check.

In CI, the `test` jobs run it after they provision the site. To let the step fail without failing its job, set the `CI_SDC_DEVEL_IGNORE_FAILURE` repository variable to `1`. The job log still shows every finding.
<!-- #;> DEV_SDC -->

## Testing

To run every test:
<!-- #;< DEV_MAKEFILE -->

```bash
make test
```
<!-- #;> DEV_MAKEFILE -->
<!-- #;< DEV_AHOY -->

```bash
ahoy test
```
<!-- #;> DEV_AHOY -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->

```bash
#;< DEV_FUNCTIONAL_JAVASCRIPT
vendor/bin/eddy-browser-start
export WEBDRIVER_PORT="$(vendor/bin/eddy-info webdriver-port)"
export WEBDRIVER_BACKEND="$(vendor/bin/eddy-info webdriver-backend)"
export WEBDRIVER_HOST="$(vendor/bin/eddy-info webdriver-host)"
#;> DEV_FUNCTIONAL_JAVASCRIPT
#;< DEV_PHPUNIT
export WEBSERVER_PORT="$(vendor/bin/eddy-info webserver-port)"
webserver_host="$(vendor/bin/eddy-info webserver-host)"
if [ "$webserver_host" = "0.0.0.0" ]; then webserver_host=127.0.0.1; fi
export SIMPLETEST_BASE_URL="http://${webserver_host}:${WEBSERVER_PORT}"
export BROWSERTEST_OUTPUT_DIRECTORY="$PWD/.logs/browser_output"
#;> DEV_PHPUNIT
cd build
#;< DEV_PHPUNIT
php -d pcov.directory=.. vendor/bin/phpunit
#;> DEV_PHPUNIT
#;< DEV_JEST
npm test
#;> DEV_JEST
cd ..
```
<!-- #;> DEV_NO_COMMAND_WRAPPER -->
<!-- #;< DEV_PHPUNIT -->

The PHPUnit tests live in the `tests/src` directory. The tooling places its `phpunit.xml` in the build to configure PHPUnit to run the tests. It uses Drupal core's bootstrap file, `web/core/tests/bootstrap.php`, to boot Drupal before the tests run. A PHPUnit configuration file that you commit to the project root replaces the tooling's copy of the same name.

To run 1 test suite:
<!-- #;< DEV_MAKEFILE -->

```bash
make test-unit                    # Run Unit tests
make test-kernel                  # Run Kernel tests
make test-functional              # Run Functional tests
#;< DEV_FUNCTIONAL_JAVASCRIPT
make test-functional-javascript   # Run FunctionalJavascript tests
#;> DEV_FUNCTIONAL_JAVASCRIPT
```
<!-- #;> DEV_MAKEFILE -->
<!-- #;< DEV_AHOY -->

```bash
ahoy test-unit                    # Run Unit tests
ahoy test-kernel                  # Run Kernel tests
ahoy test-functional              # Run Functional tests
#;< DEV_FUNCTIONAL_JAVASCRIPT
ahoy test-functional-javascript   # Run FunctionalJavascript tests
#;> DEV_FUNCTIONAL_JAVASCRIPT
```
<!-- #;> DEV_AHOY -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->

```bash
export WEBSERVER_PORT="$(vendor/bin/eddy-info webserver-port)"
webserver_host="$(vendor/bin/eddy-info webserver-host)"
if [ "$webserver_host" = "0.0.0.0" ]; then webserver_host=127.0.0.1; fi
export SIMPLETEST_BASE_URL="http://${webserver_host}:${WEBSERVER_PORT}"
export BROWSERTEST_OUTPUT_DIRECTORY="$PWD/.logs/browser_output"
cd build
php -d pcov.directory=.. vendor/bin/phpunit --testsuite unit
php -d pcov.directory=.. vendor/bin/phpunit --testsuite kernel
php -d pcov.directory=.. vendor/bin/phpunit --testsuite functional
```
<!-- #;> DEV_NO_COMMAND_WRAPPER -->

<!-- #;> DEV_PHPUNIT -->
<!-- #;< DEV_FUNCTIONAL_JAVASCRIPT -->
### Running FunctionalJavascript tests

FunctionalJavascript tests drive a real browser through WebDriver. By default, they use the Google Chrome installed on your machine, with a matching `chromedriver` that the first run downloads.

To run the FunctionalJavascript tests with Chrome:
<!-- #;< DEV_MAKEFILE -->

```bash
make start
make provision
make test-functional-javascript
make browser-stop
```
<!-- #;> DEV_MAKEFILE -->
<!-- #;< DEV_AHOY -->

```bash
ahoy start
ahoy provision
ahoy test-functional-javascript
ahoy browser-stop
```
<!-- #;> DEV_AHOY -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->

```bash
vendor/bin/eddy-start
vendor/bin/eddy-provision
vendor/bin/eddy-browser-start
export WEBDRIVER_PORT="$(vendor/bin/eddy-info webdriver-port)"
export WEBDRIVER_BACKEND="$(vendor/bin/eddy-info webdriver-backend)"
export WEBDRIVER_HOST="$(vendor/bin/eddy-info webdriver-host)"
export WEBSERVER_PORT="$(vendor/bin/eddy-info webserver-port)"
webserver_host="$(vendor/bin/eddy-info webserver-host)"
if [ "$webserver_host" = "0.0.0.0" ]; then webserver_host=127.0.0.1; fi
export SIMPLETEST_BASE_URL="http://${webserver_host}:${WEBSERVER_PORT}"
export BROWSERTEST_OUTPUT_DIRECTORY="$PWD/.logs/browser_output"
cd build
php -d pcov.directory=.. vendor/bin/phpunit --testsuite functional-javascript
cd ..
vendor/bin/eddy-browser-stop
```
<!-- #;> DEV_NO_COMMAND_WRAPPER -->
<!-- #;< DEV_COMMAND_WRAPPER -->

The `test` and `test-functional-javascript` commands start the browser before they run the tests. The browser keeps running for the next run to reuse, so stop it with `browser-stop` when you're done.

The `browser-start` command reuses a browser of the selected backend that already answers on the WebDriver port. Otherwise, it replaces this project's own browser of either backend, so you can switch `WEBDRIVER_BACKEND` without running `browser-stop` first. When anything else holds the port, `browser-start` fails and names it. The `browser-stop` command stops only this project's own browser, so the browser of another project on the same port keeps running.
<!-- #;> DEV_COMMAND_WRAPPER -->

To run the browser in a Selenium container, start Docker and set `WEBDRIVER_BACKEND=selenium`. The container can't reach the `localhost` of your host, so start the webserver on all interfaces with `WEBSERVER_HOST=0.0.0.0`. Other machines on your network can then open the site too, so the last command stops the webserver:
<!-- #;< DEV_MAKEFILE -->

```bash
WEBSERVER_HOST=0.0.0.0 make start
make provision
WEBDRIVER_BACKEND=selenium make test-functional-javascript
make browser-stop
make stop
```
<!-- #;> DEV_MAKEFILE -->
<!-- #;< DEV_AHOY -->

```bash
WEBSERVER_HOST=0.0.0.0 ahoy start
ahoy provision
WEBDRIVER_BACKEND=selenium ahoy test-functional-javascript
ahoy browser-stop
ahoy stop
```
<!-- #;> DEV_AHOY -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->

```bash
WEBSERVER_HOST=0.0.0.0 vendor/bin/eddy-start
vendor/bin/eddy-provision
WEBDRIVER_BACKEND=selenium vendor/bin/eddy-browser-start
export WEBDRIVER_PORT="$(vendor/bin/eddy-info webdriver-port)"
export WEBDRIVER_HOST="$(vendor/bin/eddy-info webdriver-host)"
export WEBSERVER_PORT="$(vendor/bin/eddy-info webserver-port)"
webserver_host="$(vendor/bin/eddy-info webserver-host)"
if [ "$webserver_host" = "0.0.0.0" ]; then webserver_host=127.0.0.1; fi
export SIMPLETEST_BASE_URL="http://${webserver_host}:${WEBSERVER_PORT}"
export BROWSERTEST_OUTPUT_DIRECTORY="$PWD/.logs/browser_output"
cd build
WEBDRIVER_BACKEND=selenium php -d pcov.directory=.. vendor/bin/phpunit \
  --testsuite functional-javascript
cd ..
vendor/bin/eddy-browser-stop
vendor/bin/eddy-stop
```
<!-- #;> DEV_NO_COMMAND_WRAPPER -->

With Chrome, the browser reaches the webserver at `localhost`. From the Selenium container, the browser uses `host.docker.internal` on macOS and `172.17.0.1` on other systems. To use another address, set `WEBDRIVER_HOST`.

Each project uses its own WebDriver port with either backend, so several projects can run FunctionalJavascript tests at the same time. The first browser start claims the first free port from 4444 and stores it in `.env`. To use a specific port, set `WEBDRIVER_PORT`.

The `YourExtensionFunctionalJavascriptTestBase` base class points the WebDriver endpoint at that port, so extend it in every FunctionalJavascript test. A test that extends `WebDriverTestBase` directly uses the default endpoint from `phpunit.xml`, unless it exports its own `MINK_DRIVER_ARGS_WEBDRIVER`.
<!-- #;< DEV_NO_COMMAND_WRAPPER -->

The commands in this section export the backend, host and port that `eddy-info` reads from your shell and `.env`, so `.env` values reach the tests.
<!-- #;> DEV_NO_COMMAND_WRAPPER -->

<!-- #;> DEV_FUNCTIONAL_JAVASCRIPT -->
<!-- #;< DEV_PHPUNIT -->
### Running specific tests

To run some of the tests, pass a test file path or a PHPUnit option, such as `--filter` or `--group`, to a test command. PHPUnit runs inside `build`, so a test path starts at the extension's symlink in the assembled site (`web/themes/custom/` for a theme):
<!-- #;< DEV_MAKEFILE -->

```bash
make test-unit web/modules/custom/your_extension/tests/src/Unit/MyUnitTest.php
make test-unit -- --group=wip
make test-unit -- --filter=MyUnitTest::testSomething
```

With `make`, put `--` before arguments that include an option, because `make` reads an option on its command line as its own. An argument can hold a space or name a `make` target, such as `test`, only as an option value joined with `=`: `--filter='my test'` or `--filter=test`. `make` keeps 1 value per option joined with `=`, so to repeat an option, separate it from each value with a space: `--group wip --group slow`.
<!-- #;> DEV_MAKEFILE -->
<!-- #;< DEV_AHOY -->

```bash
ahoy test-unit web/modules/custom/your_extension/tests/src/Unit/MyUnitTest.php
ahoy test-unit -- --group=wip
ahoy test-unit -- --filter=MyUnitTest::testSomething
```
<!-- #;> DEV_AHOY -->
<!-- #;< DEV_COMMAND_WRAPPER -->

To run PHPUnit directly, run it from `build`. Functional tests request the site at `SIMPLETEST_BASE_URL`, which `phpunit.xml` sets to `http://localhost:8000`. The site can run on another host or port, so export its URL before `cd build`:
<!-- #;> DEV_COMMAND_WRAPPER -->

```bash
export WEBSERVER_PORT="$(vendor/bin/eddy-info webserver-port)"
webserver_host="$(vendor/bin/eddy-info webserver-host)"
if [ "$webserver_host" = "0.0.0.0" ]; then webserver_host=127.0.0.1; fi
export SIMPLETEST_BASE_URL="http://${webserver_host}:${WEBSERVER_PORT}"
export BROWSERTEST_OUTPUT_DIRECTORY="$PWD/.logs/browser_output"
cd build
php -d pcov.directory=.. vendor/bin/phpunit \
  web/modules/custom/your_extension/tests/src/Unit/MyUnitTest.php
php -d pcov.directory=.. vendor/bin/phpunit --group=wip
php -d pcov.directory=.. vendor/bin/phpunit --filter=MyUnitTest::testSomething
```
<!-- #;> DEV_PHPUNIT -->

## Submit a change

To report a bug or suggest a feature, open an issue in the [issue queue](https://github.com/YourNamespace/your_extension/issues). Report a security vulnerability privately, as [SECURITY.md](SECURITY.md) describes.

Every change comes with tests. A new feature adds tests that cover it, and a bug fix adds a test that fails without the fix.

To submit a change:

1. Fork the repository, or create a branch in it if you have write access.
2. Make the change and add its tests.
<!-- #;< DEV_COMMAND_WRAPPER -->
3. Check the coding standards with `make lint` or `ahoy lint`, and run the tests with `make test` or `ahoy test`.
<!-- #;> DEV_COMMAND_WRAPPER -->
<!-- #;< DEV_NO_COMMAND_WRAPPER -->
3. Check the coding standards and run the tests with the commands in [Coding standards](#coding-standards) and [Testing](#testing).
<!-- #;> DEV_NO_COMMAND_WRAPPER -->
4. Open a pull request against the default branch.
<!-- #;< DEV_PR_TEMPLATE -->
   The pull request template starts the description with `Closes #`. Add the number of the issue that the change resolves.
<!-- #;> DEV_PR_TEMPLATE -->

CI runs the `Test` workflow, `test.yml`, on the pull request. Its `Test` checks build the site on each Drupal major that the extension supports.
<!-- #;< DEV_PHPUNIT -->
The `Test` checks run the PHPUnit tests on that site.
<!-- #;> DEV_PHPUNIT -->
<!-- #;< DEV_JEST -->
The `Test` checks run the Jest tests.
<!-- #;> DEV_JEST -->
<!-- #;< DEV_LINT -->
The `Lint` checks run the coding standards tools.
<!-- #;> DEV_LINT -->
A maintainer merges the pull request after every check passes and the review is done.
<!-- #;< DEV_AUDIT -->

The `Audit` workflow, `audit.yml`, scans the code of the pull request with CodeQL and Semgrep in its `Audit code with CodeQL and Semgrep` check.
<!-- #;> DEV_AUDIT -->

## Repository settings

Maintainers turn on these settings in the repository's **Settings**, so the workflows and the release flow in [RELEASING.md](RELEASING.md) run with the least access they need:

| Setting | Value |
|---|---|
| Immutable releases | On |
| Secret scanning | On |
| Push protection | On |
| Dependabot alerts | On |
| Private vulnerability reporting | On |
| Default workflow token | Read-only |
| Default branch ruleset | Required checks, with no deletion and no force push, on the default branch and the major branches, such as `2.x` |
| `tags` ruleset | Only the maintain and admin roles create, move or delete a tag |
| `release` environment | Required reviewers approve each version tag before it deploys |

Each workflow grants its jobs the access they need, so the read-only token breaks none of them. Reporters use private vulnerability reporting, as [SECURITY.md](SECURITY.md) describes.

To apply these settings, the `release` environment and the labels, export a GitHub token as `EDDY_GITHUB_TOKEN` and run this command from the repository root:

```bash
curl -fsSL https://eddy.drevops.com/install > eddy-install.php && php eddy-install.php github && rm eddy-install.php
```

[Configure the GitHub repository](https://eddy.drevops.com/installation#configure-the-github-repository) lists the permissions the token needs.
<!-- #;< DEV_AUDIT -->

The `Audit` workflow, `audit.yml`, uploads OpenSSF Scorecard, CodeQL and Semgrep results to the **Security** tab. On a private repository, the uploads need GitHub Advanced Security.
<!-- #;> DEV_AUDIT -->
