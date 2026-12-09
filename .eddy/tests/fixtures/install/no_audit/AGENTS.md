@@ -122,7 +122,6 @@
   - Drupal 10 on PHP 8.3-8.4
   - Drupal 11 on PHP 8.3-8.5
 - **Automated deployment**: Mirror to Drupal.org after CI passes, for branches and for version tags on the default branch
-- **Code scanning**: `.github/workflows/audit.yml` uploads OpenSSF Scorecard, CodeQL and Semgrep results to code scanning
 - **Workflow permissions**: Every workflow starts from `permissions: {}` and grants each job only what it needs
 - **Releases**: `RELEASING.md` describes the release flow and `SECURITY.md` the security policy
 
