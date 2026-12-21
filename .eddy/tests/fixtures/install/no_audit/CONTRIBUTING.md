@@ -298,8 +298,6 @@
 
 CI runs the `Test` workflow, `test.yml`, on the pull request. Its `Lint` checks run the coding standards tools, and its `Test` checks run the tests on each Drupal major that the extension supports. A maintainer merges the pull request after every check passes and the review is done.
 
-The `Audit` workflow, `audit.yml`, scans the code of the pull request with CodeQL and Semgrep in its `Audit code with CodeQL and Semgrep` check.
-
 ## Repository settings
 
 Maintainers turn on these settings in the repository's **Settings**, so the workflows and the release flow in [RELEASING.md](RELEASING.md) run with the least access they need:
@@ -325,5 +323,3 @@
 ```
 
 [Configure the GitHub repository](https://eddy.drevops.com/installation#configure-the-github-repository) lists the permissions the token needs.
-
-The `Audit` workflow, `audit.yml`, uploads OpenSSF Scorecard, CodeQL and Semgrep results to the **Security** tab. On a private repository, the uploads need GitHub Advanced Security.
