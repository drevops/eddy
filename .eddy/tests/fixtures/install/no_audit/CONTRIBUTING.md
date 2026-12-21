@@ -301,5 +301,3 @@
 The `Test` checks run the Jest tests.
 The `Lint` checks run the coding standards tools.
 A maintainer merges the pull request after every check passes and the review is done.
-
-The `Audit` workflow, `audit.yml`, scans the code of the pull request with CodeQL and Semgrep in its `Audit code with CodeQL and Semgrep` check. It uploads OpenSSF Scorecard, CodeQL and Semgrep results to the **Security** tab. On a private repository, the uploads need GitHub Advanced Security.
