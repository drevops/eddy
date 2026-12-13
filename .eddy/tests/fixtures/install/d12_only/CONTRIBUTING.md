@@ -192,7 +192,7 @@
 ahoy test
 ```
 
-The PHPUnit tests live in the `tests/src` directory. The tooling places its `phpunit.xml` in the build to configure PHPUnit to run the tests, and `phpunit.d10.xml` replaces it in a Drupal 10 build. Both use Drupal core's bootstrap file, `web/core/tests/bootstrap.php`, to boot Drupal before the tests run. A PHPUnit configuration file that you commit to the project root replaces the tooling's copy of the same name.
+The PHPUnit tests live in the `tests/src` directory. The tooling places its `phpunit.xml` in the build to configure PHPUnit to run the tests. It uses Drupal core's bootstrap file, `web/core/tests/bootstrap.php`, to boot Drupal before the tests run. A PHPUnit configuration file that you commit to the project root replaces the tooling's copy of the same name.
 
 To run 1 test suite:
 
