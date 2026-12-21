@@ -294,7 +294,6 @@
 2. Make the change and add its tests.
 3. Check the coding standards with `ahoy lint`, and run the tests with `ahoy test`.
 4. Open a pull request against the default branch.
-   The pull request template starts the description with `Closes #`. Add the number of the issue that the change resolves.
 
 CI runs the `Test` workflow, `test.yml`, on the pull request. Its `Lint` checks run the coding standards tools, and its `Test` checks run the tests on each Drupal major that the extension supports. A maintainer merges the pull request after every check passes and the review is done.
 
