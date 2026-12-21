# Release Your Extension

Follow this page to release a new version of Your Extension. It's for maintainers who push tags and publish releases on GitHub.

## How a release works

A release starts from a version tag that a maintainer pushes from the default branch or a major branch, such as `2.x`. These workflows take part:

| Workflow | File | Runs on | Does |
|---|---|---|---|
<!-- #;< DEV_RELEASE_DRAFTER -->
| `Draft release notes` | `draft-release-notes.yml` | Every push to the default branch, which its `push` filter must include | Keeps a draft release with notes for the merged pull requests |
<!-- #;> DEV_RELEASE_DRAFTER -->
| `Test` | `test.yml` | The pushed tag | Lints and tests the tagged commit |
| `Deploy` | `deploy.yml` | `Test` passing on the tag | Waits for a reviewer of the `release` environment to approve it, and reads the deploy secrets from that environment. Then checks that the tag is a version on the default branch or a major branch and pushes the tag to the `DEPLOY_REMOTE` repository, such as Drupal.org |

A version tag is 3 numbers with an optional suffix, such as `1.2.3` or `1.2.3-rc.1`, with no `v`. A release attaches no files. With immutable releases on, a published release and its tag can't change, so a fix ships as a new version.

## Before you begin

Make sure you have the following:

- The maintain or admin role on the repository. The `tags` ruleset lets only those roles create a version tag.
- The repository settings that [Configure the GitHub repository](https://eddy.drevops.com/installation#configure-the-github-repository) applies.
- Deployment set up, as [Deployment secrets and variables](#deployment-secrets-and-variables) describes. Without the `DEPLOY_REMOTE` secret, the `Deploy` run skips the push.
<!-- #;< DEV_AGENTS -->
- A README that describes the release. If the extension changed since the last release, ask Claude Code to "update the README" and merge the result before you tag, so the project page in step 7 copies the README of the tag.
<!-- #;> DEV_AGENTS -->

## Release a version

1. On an up-to-date default branch, or the major branch of the release, such as `1.x` for `1.2.3`, tag the commit and push the tag:

   ```bash
   git tag 1.2.3
   git push origin 1.2.3
   ```

2. On the **Actions** tab, confirm that the `Test` run for the tag passes. When its `Deploy` run shows **Waiting**, open it, click **Review deployments**, select `release` and click **Approve and deploy**. The run waits only when the `release` environment has required reviewers, which a private repository gets only on a GitHub plan that offers them.
3. Confirm that the `Deploy` run passes. The `Deploy to Remote` step shows "Tag pushed to" after the tag reaches the destination.
<!-- #;< DEV_RELEASE_DRAFTER -->
4. On the **Releases** page, click **Edit** on the draft release. Select the tag you pushed, set the title to the version and edit the notes. For a tag with a suffix, select **Set as a pre-release**.

   The draft holds the changes of the default branch, so keep it for that branch. For a release from another major branch, click **Draft a new release** instead. Select the tag, set the title, click **Generate release notes** and edit the notes. Then publish the release in step 5 without clicking **Save draft**. On each push to the default branch, Release Drafter updates the newest draft and replaces its tag, title and notes.
<!-- #;> DEV_RELEASE_DRAFTER -->
<!-- #;< DEV_NO_RELEASE_DRAFTER -->
4. On the **Releases** page, click **Draft a new release**. Select the tag you pushed, set the title to the version, click **Generate release notes** and edit the notes. For a tag with a suffix, select **Set as a pre-release**.
<!-- #;> DEV_NO_RELEASE_DRAFTER -->
5. Click **Publish release**.
6. On Drupal.org, open the project's page and add a release for the tag.
<!-- #;< DEV_AGENTS -->
7. If `README.md` changed since the last release, check out the tag and ask Claude Code to "update the Drupal.org project page", so the page copies the README of the release. A README fix that the skill makes goes into the next release. Then replace the description of the project page with the content of `.artifacts/drupalorg-project-page.html`, as [Update the Drupal.org project page](https://eddy.drevops.com/installation#update-the-drupalorg-project-page) shows.
<!-- #;> DEV_AGENTS -->

Push 1 version tag at a time, and push the tag before you publish the release. Publishing a release whose tag doesn't exist yet creates the tag from the default branch's tip, which `Test` never ran on.

## Deployment secrets and variables

A version tag deploys through the `release` environment, and the default branch and the `.x` branches deploy through `canary`. Keep the 4 secrets in both environments, under **Settings > Environments**. Both environments allow only the default branch and the major branches, such as `2.x`, so a pull request job can't read the secrets in them.

`deploy.yml` reads these secrets and variables:

| Name | Kind | Required | Value |
|---|---|---|---|
| `DEPLOY_SSH_KEY` | Secret of `release` and `canary` | Yes | The private SSH key that can push to the destination repository |
| `DEPLOY_REMOTE` | Secret of `release` and `canary` | Yes | The destination repository, such as `git@git.drupal.org:project/your_extension.git` |
| `DEPLOY_USER_NAME` | Secret of `release` and `canary` | Yes | The git user name on the CI runner |
| `DEPLOY_USER_EMAIL` | Secret of `release` and `canary` | Yes | The git email address on the CI runner |
| `DEPLOY_PROCEED` | Repository variable | Yes | `1` turns the push on. Any other value stops the run before the push |
| `DEPLOY_BRANCH` | Repository variable | No | The destination branch of the default branch. Every other branch pushes to its own name, and tags deploy as tags. A name that another branch of the repository has fails the deployment |
| `DEPLOY_SSH_KNOWN_HOSTS` | Repository variable | No | The SSH host keys of a destination other than `git.drupal.org` and `github.com` |

To move the secrets from the repository into both environments, follow [Move the deploy secrets into environments](https://eddy.drevops.com/deployment#move-the-deploy-secrets-into-environments). It checks `deploy.yml` and the branch policy of both environments before the repository copies go. A job reads the repository secret when its environment has none. So a project that keeps the secrets in the repository still deploys, but every pull request job can read them. A private repository without a GitHub plan that offers environments keeps them in the repository.

When the `DEPLOY_PROCEED` variable isn't set, `deploy.yml` reads a `DEPLOY_PROCEED` secret and the `Deploy` run shows a warning. Eddy 5.7.0 stops reading the secret. Create the variable with the secret's value, then delete the secret, as [Move `DEPLOY_PROCEED` to a variable](https://eddy.drevops.com/deployment#move-deploy_proceed-to-a-variable) shows. GitHub masks a secret's value in the log of every job that reads it, so a secret of `1` turns every `1` in the `Deploy` log into `***`.

[Set up deployment](https://eddy.drevops.com/deployment/setup) shows how to create the SSH key and test the deployment before you turn it on.
