@@ -9,6 +9,8 @@
    - Composer
    - Node.js with npm, for the packages in `package.json`
    - [Ahoy](https://github.com/ahoy-cli/ahoy)
+
+   Or skip them and open the repository in its [dev container](https://eddy.drevops.com/development/dev-container), in Codespaces, DevPod or VS Code, which has them all.
 2. Clone this repository.
 3. Build the site:
 
@@ -180,7 +182,7 @@
 ahoy test
 ```
 
-The PHPUnit tests live in the `tests/src` directory. The `phpunit.xml` file configures PHPUnit to run the tests, and `phpunit.d10.xml` replaces it in a Drupal 10 build. Both use Drupal core's bootstrap file, `web/core/tests/bootstrap.php`, to boot Drupal before the tests run.
+The PHPUnit tests live in the `tests/src` directory. The `phpunit.xml` file configures PHPUnit to run the tests. It uses Drupal core's bootstrap file, `web/core/tests/bootstrap.php`, to boot Drupal before the tests run.
 
 To run 1 test suite:
 
