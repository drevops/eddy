@@ -129,7 +129,6 @@
 - **Automated deployment**: Mirror to Drupal.org after CI passes, for branches and for version tags on the default branch and the major branches. Version tags deploy through the `release` environment, with required reviewers, and the default branch and the `.x` branches through `canary`. Both environments hold the `DEPLOY_*` secrets and allow only the default branch and the major branches, so pull request jobs can't read them
 - **Audit**: `.github/workflows/audit.yml` uploads OpenSSF Scorecard, CodeQL and Semgrep results to code scanning
 - **Release notes**: `.github/workflows/draft-release-notes.yml` keeps a draft release with the merged pull requests, through Release Drafter (config at `.github/release-drafter.yml`)
-- **Pull request assignment**: `.github/workflows/assign-author.yml` assigns each pull request without an assignee to its author
 - **Pull request template**: `.github/PULL_REQUEST_TEMPLATE.md` prefills the description of a new pull request
 - **Workflow permissions**: Every workflow starts from `permissions: {}` and grants each job only what it needs
 - **Releases**: `RELEASING.md` describes the release flow and `SECURITY.md` the security policy
