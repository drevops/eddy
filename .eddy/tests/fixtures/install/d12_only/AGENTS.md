@@ -124,8 +124,7 @@
 
 - **GitHub Actions**: `.github/workflows/test.yml` and deployment
 - **Matrix testing**:
-  - Drupal 10 on PHP 8.3-8.4
-  - Drupal 11 on PHP 8.3-8.5
+  - Drupal 12 on PHP 8.5
 - **Automated deployment**: Mirror to Drupal.org after CI passes, for branches and for version tags on the default branch. Version tags deploy through the `release` environment, with required reviewers, and the default branch and the `.x` branches through `canary`. Both environments hold the `DEPLOY_*` secrets and allow only the default branch, so pull request jobs can't read them
 - **Code scanning**: `.github/workflows/audit.yml` uploads OpenSSF Scorecard, CodeQL and Semgrep results to code scanning
 - **Release notes**: `.github/workflows/draft-release-notes.yml` keeps a draft release with the merged pull requests, through Release Drafter (config at `.github/release-drafter.yml`)
