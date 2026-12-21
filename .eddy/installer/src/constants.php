<?php

/**
 * @file
 * The constants of the installer.
 */

declare(strict_types=1);

/**
 * The template version, which the build of the installer sets.
 *
 * 'box.json' replaces the placeholder with 'development', and a release build
 * with the version of its tag, such as '5.0.0'. Code that runs from 'src/'
 * keeps the placeholder.
 */
const TEMPLATE_VERSION = '@eddy-version@';

/**
 * The URL of the template archive of a release.
 *
 * A release build replaces the placeholder with the archive that the release
 * publishes, and any other build with an empty string.
 */
const TEMPLATE_ARCHIVE_URL = '@eddy-template-archive-url@';

/**
 * The SHA-256 checksum of the archive in 'TEMPLATE_ARCHIVE_URL'.
 *
 * A release build replaces the placeholder with the checksum of the archive.
 */
const TEMPLATE_ARCHIVE_SHA256 = '@eddy-template-archive-sha256@';

/**
 * The checksum files that a release publishes to verify the installer.
 *
 * The GPG verification downloads them next to the installer, so they do not
 * count against an empty directory.
 */
const RELEASE_CHECKSUM_FILES = ['SHA256SUMS', 'SHA256SUMS.asc'];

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
