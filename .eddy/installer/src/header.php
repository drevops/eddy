#!/usr/bin/env php
<?php

/**
 * @file
 * Install the template as a new Drupal extension, based on user input.
 *
 * It runs once per fresh copy of the template and deletes itself unless the
 * 'Remove this script' prompt is answered 'no'. In an empty directory, it
 * downloads the template of its own version first and runs the installer of
 * that template.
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
 *   match.
 * - INSTALL_GITHUB_REPOSITORY: The GitHub repository the README badges name,
 *   as 'owner/name'. Defaults to the GitHub 'origin' remote of the git
 *   repository that the current directory is the root of, or to the machine
 *   name for both parts. It is also the answer to the 'GitHub repository'
 *   prompt.
 * - EDDY_GITHUB_TOKEN: The GitHub token of the repository setup. The
 *   'Configure the GitHub repository' prompt shows only when it is set.
 * - INSTALL_GITHUB_API_URL, INSTALL_GITHUB_URL: The GitHub REST API URL and
 *   the URL git pushes to. Default to GitHub.com.
 * - INSTALL_TEMPLATE_ARCHIVE: The '.tar.gz' archive that an installer in an
 *   empty directory downloads, as a URL or a path. Defaults to the archive in
 *   'TEMPLATE_ARCHIVE_URL', or to the GitHub archive of the version in
 *   'TEMPLATE_VERSION'.
 * - INSTALL_TEMPLATE_ARCHIVE_SHA256: The SHA-256 checksum that the archive in
 *   'INSTALL_TEMPLATE_ARCHIVE' must match.
 * - INSTALL_DOWNLOADED: Set to '1' by an installer that downloaded the
 *   template, for the installer of the template, which then draws no intro.
 * - INSTALL_BOOTSTRAP: Set by an installer that downloaded the template to its
 *   own path in the template directory, which a first commit leaves out.
 *
 * Usage, from the root of a copy of the template:
 * @code
 * php .eddy/installer/install.php
 * php .eddy/installer/install.php github
 * php .eddy/installer/install.php --help
 * php .eddy/installer/install.php --version
 * @endcode
 */

declare(strict_types=1);

/**
 * The template version, as 'git describe' output.
 *
 * '.gitattributes' marks this file 'export-subst', so 'git archive' expands
 * the placeholder to the tag of the archived commit, or to a commit after a
 * tag, such as '5.0.0-3-g1a2b3c4'. A copy that no archive produced keeps the
 * placeholder. Git expands every placeholder up to the next dollar sign, so
 * no other text in this file may start one.
 */
const TEMPLATE_VERSION = '$Format:%(describe:tags=true)$';

/**
 * The URL of the template archive of a release.
 *
 * The installer release workflow replaces the placeholder with the archive
 * that it publishes. A copy that no release stamped keeps it.
 */
const TEMPLATE_ARCHIVE_URL = '__EDDY_TEMPLATE_ARCHIVE_URL__';

/**
 * The SHA-256 checksum of the archive in 'TEMPLATE_ARCHIVE_URL'.
 *
 * The installer release workflow stamps it with the URL.
 */
const TEMPLATE_ARCHIVE_SHA256 = '__EDDY_TEMPLATE_ARCHIVE_SHA256__';

/**
 * The checksum files that a release publishes to verify the installer.
 *
 * The GPG verification downloads them next to the installer, so they do not
 * count against an empty directory.
 */
const RELEASE_CHECKSUM_FILES = ['SHA256SUMS', 'SHA256SUMS.asc'];

/**
 * The path of the installer in a copy of the template, from its root.
 */
const TEMPLATE_INSTALLER = '.eddy/installer/install.php';

/**
 * The name that the dev container holds between 2 install steps.
 *
 * 'install_devcontainer()' writes it in place of the template name, and
 * 'install_extension()' replaces it after the generic replacements.
 */
const DEVCONTAINER_NAME_TOKEN = '__EDDY_DEVCONTAINER_NAME__';

/**
 * The image that the dev container names, with its tag and any digest.
 */
const DEVCONTAINER_IMAGE_PATTERN = '#ghcr\.io/drevops/eddy-devcontainer-php[\d.]+:(?<tag>[^"@\s]+)(?:@sha256:[0-9a-f]{64})?#';

/**
 * The variable that holds the token of the GitHub repository setup.
 */
const GITHUB_TOKEN_VARIABLE = 'EDDY_GITHUB_TOKEN';

/**
 * The ID of the GitHub Actions app, which reports the checks of a workflow.
 */
const GITHUB_ACTIONS_APP_ID = 15368;

/**
 * The IDs of the maintain and admin repository roles in a bypass list.
 */
const GITHUB_ROLE_MAINTAIN = 2;
const GITHUB_ROLE_ADMIN = 5;

/**
 * The exception code of a GitHub setting that is skipped rather than failed.
 */
const GITHUB_SKIPPED = 4030;

/**
 * The exception code of a request that the token isn't allowed to send.
 *
 * The setup skips the setting, as for 'GITHUB_SKIPPED', and a dry run reports
 * it as unreadable.
 */
const GITHUB_FORBIDDEN = 4031;

/**
 * The status that a dry run answers a write with, in place of sending it.
 */
const GITHUB_DRY_RUN = -1;

/**
 * The workflows whose pull request jobs the default branch ruleset requires.
 */
const GITHUB_REQUIRED_CHECK_WORKFLOWS = ['.github/workflows/test.yml', '.github/workflows/audit.yml'];

/**
 * The branch filter that matches every major branch, such as '1.x' or '10.x'.
 *
 * GitHub reads '+' as 1 or more of the character before it, so the filter
 * matches only digits before '.x'.
 */
const WORKFLOW_MAJOR_BRANCHES = '[0-9]+.x';

/**
 * The environment that gates the deployment of a version tag.
 */
const GITHUB_RELEASE_ENVIRONMENT = 'release';

/**
 * The environment of the default branch and '.x' branch deployments.
 */
const GITHUB_CANARY_ENVIRONMENT = 'canary';

/**
 * The GitHub patterns that match the major branches, such as '2.x'.
 *
 * Environment policies and rulesets use 'fnmatch' patterns, which have no
 * '+', and '*' there also matches letters, so each pattern names a count of
 * digits, up to 999.
 */
const GITHUB_MAJOR_BRANCH_PATTERNS = ['[0-9].x', '[0-9][0-9].x', '[0-9][0-9][0-9].x'];

/**
 * The branch policy of an environment that allows only the branches it names.
 */
const GITHUB_CUSTOM_BRANCH_POLICY = ['protected_branches' => FALSE, 'custom_branch_policies' => TRUE];

/**
 * The secrets that 'deploy.yml' reads from the deployment environments.
 */
const GITHUB_DEPLOY_SECRETS = ['DEPLOY_SSH_KEY', 'DEPLOY_REMOTE', 'DEPLOY_USER_NAME', 'DEPLOY_USER_EMAIL'];

/**
 * The deploy switch that 'deploy.yml' reads from a repository variable.
 */
const GITHUB_PROCEED_SECRET = 'DEPLOY_PROCEED';

/**
 * The line that ends the report of a failed GitHub setup.
 */
const GITHUB_RETRY = 'To retry, run the github command of the installer: https://eddy.drevops.com/installation#configure-an-existing-project';
