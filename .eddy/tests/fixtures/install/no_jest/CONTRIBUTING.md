@@ -299,7 +299,6 @@
 
 CI runs the `Test` workflow, `test.yml`, on the pull request. Its `Test` checks build the site on each Drupal major that the extension supports.
 The `Test` checks run the PHPUnit tests on that site.
-The `Test` checks run the Jest tests.
 The `Lint` checks run the coding standards tools.
 A maintainer merges the pull request after every check passes and the review is done.
 
