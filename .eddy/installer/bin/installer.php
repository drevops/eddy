#!/usr/bin/env php
<?php

/**
 * @file
 * Install the template as a new Drupal extension, based on user input.
 *
 * In an empty directory, it downloads the template of its own version and
 * installs it there. In the root of a copy of the template, it installs that
 * copy. In the root of an existing Eddy project, it updates the project to its
 * own version. It deletes itself unless the 'Remove this script' prompt is
 * answered 'no'.
 *
 * Environment variables:
 * - SCRIPT_RUN_SKIP: Set to '1' to skip running of the script. Useful when
 *   unit-testing or requiring this file from other files.
 * - INSTALL_*: Set environment variables to pre-fill prompts
 *   (e.g. INSTALL_NAME, INSTALL_TYPE, INSTALL_DRUPAL_VERSION).
 * - INSTALL_BRANCHES: The branches the shipped workflows run on,
 *   comma-separated, as names or patterns. Defaults to the 'push' branches of
 *   the committed '.github/workflows/test.yml', or to '[0-9]+.x' after the
 *   default branch of 'origin' and the current branch that '[0-9]+.x' doesn't
 *   match, unless the default branch is renamed.
 * - INSTALL_DEFAULT_BRANCH: The versioned branch, such as '1.x', that an
 *   unversioned default branch is renamed to. Without a terminal, nothing is
 *   renamed unless it is set.
 * - INSTALL_GITHUB_REPOSITORY: The GitHub repository the README badges name,
 *   as 'owner/name'. Defaults to the GitHub 'origin' remote of the git
 *   repository that the current directory is the root of, or to the machine
 *   name for both parts. It is also the answer to the 'GitHub repository'
 *   prompt.
 * - INSTALL_INSTALLED_VERSION: The Eddy release that an existing project was
 *   installed from or updated to. Defaults to the release that the history of
 *   the project or its 'composer.dev.json' names.
 * - EDDY_GITHUB_TOKEN: The GitHub token of the repository setup. The
 *   'Configure the GitHub repository' prompt shows only when it is set.
 * - INSTALL_GITHUB_API_URL, INSTALL_GITHUB_URL: The GitHub REST API URL and
 *   the URL git pushes to. Default to GitHub.com.
 * - INSTALL_TEMPLATE_ARCHIVE: The '.tar.gz' archive that an installer in an
 *   empty directory downloads, as a URL or a path. Defaults to the archive in
 *   'Release::TEMPLATE_ARCHIVE_URL', or to the GitHub archive of the version in
 *   'Release::TEMPLATE_VERSION'.
 * - INSTALL_TEMPLATE_ARCHIVE_SHA256: The SHA-256 checksum that the archive in
 *   'INSTALL_TEMPLATE_ARCHIVE' must match.
 *
 * Usage:
 * @code
 * php install.php
 * php install.php github
 * php install.php --help
 * php install.php --version
 * @endcode
 */

declare(strict_types=1);

use DrevOps\Eddy\Installer\Installer;
use DrevOps\Eddy\Installer\Utils\ErrorHandler;

// @codeCoverageIgnoreStart
require_once __DIR__ . '/../vendor/autoload.php';

ini_set('display_errors', 1);

if (PHP_SAPI !== 'cli' || !empty($_SERVER['REMOTE_ADDR'])) {
  die('This script can be only ran from the command line.');
}

// Allow to skip the script run.
if (getenv('SCRIPT_RUN_SKIP') != 1) {
  set_error_handler(ErrorHandler::handle(...));

  try {
    $argv = is_array($_SERVER['argv'] ?? NULL) ? array_filter($_SERVER['argv'], is_string(...)) : [];
    exit((new Installer())->run($argv));
  }
  catch (\ErrorException $exception) {
    print "\n" . 'RUNTIME ERROR: ' . $exception->getMessage() . "\n";
    exit($exception->getCode() === 0 ? 1 : $exception->getCode());
  }
  catch (\Exception $exception) {
    print "\n" . 'ERROR: ' . $exception->getMessage() . "\n";
    exit($exception->getCode() == 0 ? 1 : $exception->getCode());
  }
}
// @codeCoverageIgnoreEnd
