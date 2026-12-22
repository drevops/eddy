@@ -295,7 +295,6 @@
 2. Make the change and add its tests.
 3. Check the coding standards with `ahoy lint`, and run the tests with `ahoy test`.
 4. Open a pull request against the default branch.
-   The pull request template starts the description with `Closes #`. Add the number of the issue that the change resolves.
 
 CI runs the `Test` workflow, `test.yml`, on the pull request. Its `Test` checks build the site on each Drupal major that the extension supports.
 The `Test` checks run the PHPUnit tests on that site.
