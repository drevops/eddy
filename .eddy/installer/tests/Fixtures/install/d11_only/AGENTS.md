@@ -127,7 +127,6 @@
 - **GitHub Actions**: `.github/workflows/test.yml` and deployment
 - **Matrix testing**:
   - Drupal 11 on PHP 8.3-8.5
-  - Drupal 12 on PHP 8.5
 - **Coverage comment**: The `comment-coverage` job of `test.yml` posts the PHPUnit coverage of every test job as 1 comment on each pull request from the repository. Set the `CI_CODE_COVERAGE_PR_COMMENT_SKIP` repository variable to `1` to turn it off
 - **Automated deployment**: Mirror to Drupal.org after CI passes, for branches and for version tags on the default branch and the major branches. Version tags deploy through the `release` environment, with required reviewers, and the default branch and the `.x` branches through `canary`. Both environments hold the `DEPLOY_*` secrets and allow only the default branch and the major branches, so pull request jobs can't read them
 - **Audit**: `.github/workflows/audit.yml` uploads OpenSSF Scorecard, CodeQL and Semgrep results to code scanning
