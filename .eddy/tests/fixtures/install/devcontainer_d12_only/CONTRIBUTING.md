@@ -9,6 +9,8 @@
    - Composer
    - Node.js with npm, for the JavaScript tools that the build installs
    - [Ahoy](https://github.com/ahoy-cli/ahoy)
+
+   Or skip them and open the repository in its [dev container](https://eddy.drevops.com/development/dev-container), in Codespaces, DevPod or VS Code, which has them all.
 2. Clone this repository.
 3. Build the site:
 
@@ -192,7 +194,7 @@
 ahoy test
 ```
 
-The PHPUnit tests live in the `tests/src` directory. The tooling places its `phpunit.xml` in the build to configure PHPUnit to run the tests, and `phpunit.d10.xml` replaces it in a Drupal 10 build. Both use Drupal core's bootstrap file, `web/core/tests/bootstrap.php`, to boot Drupal before the tests run. A PHPUnit configuration file that you commit to the project root replaces the tooling's copy of the same name.
+The PHPUnit tests live in the `tests/src` directory. The tooling places its `phpunit.xml` in the build to configure PHPUnit to run the tests. It uses Drupal core's bootstrap file, `web/core/tests/bootstrap.php`, to boot Drupal before the tests run. A PHPUnit configuration file that you commit to the project root replaces the tooling's copy of the same name.
 
 To run 1 test suite:
 
