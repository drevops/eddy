<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Functional;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;

#[Group('p4')]
final class MakeTest extends ToolingTestCase {

  /**
   * A component definition with 1 prop, which each test template prints.
   */
  protected const string COMPONENT_DEFINITION = <<<'YAML'
    $schema: https://git.drupalcode.org/project/drupal/-/raw/HEAD/core/assets/schemas/v1/metadata.schema.json
    name: Card
    props:
      type: object
      properties:
        title:
          type: string
          title: Title

    YAML;

  public function testAssembleSkipNpmBuild(): void {
    File::dump(self::$sut . '/.skip_npm_build');

    $this->processRun('make', ['assemble'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();

    $this->assertProcessAnyOutputContains('ASSEMBLE COMPLETE');
    $this->assertDirectoryExists(self::$sut . '/build/vendor');
    $this->assertFileExists(self::$sut . '/build/composer.json');
    $this->assertFileExists(self::$sut . '/build/composer.lock');
    $this->assertDirectoryDoesNotExist(self::$sut . '/build/node_modules');
    $this->assertProcessAnyOutputNotContains('Would run build');
  }

  public function testLintTwigFollowsSymlinkedTemplates(): void {
    $this->processRun('make', ['assemble'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('ASSEMBLE COMPLETE');

    $this->processRun('make', ['lint'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();

    // The assemble command symlinks each top-level extension item into the
    // build, so a real templates/ directory becomes a symlink in the tree
    // twig-cs-fixer scans. Recreate that layout with a template carrying a
    // fixable delimiter-spacing violation, reachable from the scanned build
    // directory only by following the templates/ symlink.
    File::dump(self::$sut . '/templates/your_extension.html.twig', '{{content}}' . "\n");
    symlink(self::$sut . '/templates', self::$sut . '/build/web/modules/custom/your_extension/templates');

    $this->processRun('make', ['lint'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();
    $this->assertProcessAnyOutputContains('your_extension.html.twig');

    $this->processRun('make', ['lint-fix'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);

    $this->processRun('make', ['lint'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
  }

  public function testStartDiscoversPort(): void {
    self::webserverCreateDocroot(self::$sut);

    $this->processRun('make', ['start'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('ENVIRONMENT READY');

    $port = self::webserverDotenvPort(self::$sut);
    $this->assertNotNull($port, 'start records the port it discovered in .env.');
    $this->assertGreaterThanOrEqual(8000, (int) $port);
    $this->assertLessThanOrEqual(8099, (int) $port);
    $this->assertTrue(self::webserverPortAccepts($port), 'The webserver listens on the discovered port.');
  }

  public function testShellOverridesDotenv(): void {
    // 'info' labels a value that the wrapper exports from .env as '.env'.
    File::dump(self::$sut . '/.env', "WEBSERVER_PORT=8001\nDRUPAL_PROFILE=minimal\n");

    $this->processRun('make', ['info'], [], ['WEBSERVER_PORT' => FALSE, 'DRUPAL_PROFILE' => FALSE], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('Webserver port:     8001 (.env)');
    $this->assertProcessAnyOutputContains('Drupal profile:     minimal');

    $this->processRun('make', ['info'], [], ['WEBSERVER_PORT' => '9001', 'DRUPAL_PROFILE' => 'testing'], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('Webserver port:     9001 (env)');
    $this->assertProcessAnyOutputContains('Drupal profile:     testing');

    // Bash marks a SHELLOPTS from the environment readonly.
    $this->processRun('make', ['info'], [], ['SHELLOPTS' => 'braceexpand:hashall:interactive-comments', 'WEBSERVER_PORT' => '9001', 'DRUPAL_PROFILE' => FALSE], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('Webserver port:     9001 (env)');
    $this->assertProcessAnyOutputContains('Drupal profile:     minimal');
  }

  public function testReset(): void {
    self::webserverCreateDocroot(self::$sut);

    $this->processRun('make', ['start'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('ENVIRONMENT READY');

    $port = self::webserverPort();
    $this->assertTrue(self::webserverPortAccepts($port), 'The webserver of the project is running.');

    // $browser stands in for the WebDriver backend of the project, which runs
    // from the project root.
    $webdriver_port = self::webserverFreePort();
    $dotenv = self::$sut . '/.env';
    File::dump($dotenv, (File::exists($dotenv) ? File::read($dotenv) : '') . 'WEBDRIVER_PORT=' . $webdriver_port . "\n");
    $browser = self::webserverStartListener(self::$sut, $webdriver_port);

    // $other stands in for another PHP process of the same user, such as the
    // webserver of another project or a Composer run.
    $other = new Process(['php', '-r', 'sleep(60);']);
    $other->start();

    try {
      $this->assertTrue(self::webserverPortAccepts($webdriver_port), 'The WebDriver backend of the project is running.');
      $this->assertTrue($other->isRunning(), 'The other PHP process is running.');

      // A WEBDRIVER_PORT in the environment takes precedence over .env.
      $this->processRun('make', ['reset'], [], ['WEBDRIVER_PORT' => FALSE], $this->defaultTimeout, $this->defaultIdleTimeout);
      $this->assertProcessSuccessful();

      $this->assertFalse(self::webserverPortAccepts($port), 'reset stops the webserver of the project.');
      $this->assertFalse(self::webserverPortAccepts($webdriver_port), 'reset stops the WebDriver backend of the project.');
      $this->assertTrue($other->isRunning(), 'reset leaves other PHP processes running.');
      $this->assertDirectoryDoesNotExist(self::$sut . '/build');
      $this->assertDirectoryDoesNotExist(self::$sut . '/.logs');
      $this->assertDirectoryDoesNotExist(self::$sut . '/vendor');
    }
    finally {
      $browser->stop();
      $other->stop();
    }
  }

  public function testStopAndResetLeaveServerOfAnotherProject(): void {
    $other_root = self::$tmp . '/other_' . uniqid();

    // Another project recorded the same ports, and its webserver and its
    // WebDriver backend run on them.
    $port = self::webserverFreePort();
    $other = self::webserverStartOther($other_root, $port);
    $webdriver_port = self::webserverFreePort();
    $other_browser = self::webserverStartListener($other_root, $webdriver_port);
    File::dump(self::$sut . '/.env', sprintf("WEBSERVER_PORT=%s\nWEBDRIVER_PORT=%s\n", $port, $webdriver_port));

    // Ports in the environment take precedence over .env.
    $env = ['WEBSERVER_PORT' => FALSE, 'WEBDRIVER_PORT' => FALSE];

    try {
      $this->assertTrue(self::webserverPortAccepts($port), 'The webserver of the other project is running.');
      $this->assertTrue(self::webserverPortAccepts($webdriver_port), 'The WebDriver backend of the other project is running.');

      $this->processRun('make', ['stop'], [], $env, $this->defaultTimeout, $this->defaultIdleTimeout);
      $this->assertProcessSuccessful();
      $this->assertProcessAnyOutputContains('Port ' . $port . ' is still in use by another process, which was left running:');
      $this->assertTrue(self::webserverPortAccepts($port), 'stop leaves the webserver of another project running.');

      $this->processRun('make', ['reset'], [], $env, $this->defaultTimeout, $this->defaultIdleTimeout);
      $this->assertProcessSuccessful();
      $this->assertTrue(self::webserverPortAccepts($port), 'reset leaves the webserver of another project running.');
      // Windows exposes no working directory to tell the projects apart, so a
      // chromedriver on the port of the project counts as its own there.
      $this->assertSame(PHP_OS_FAMILY !== 'Windows', self::webserverPortAccepts($webdriver_port), 'reset leaves the WebDriver backend of another project running, except on Windows.');
      $this->assertDirectoryDoesNotExist(self::$sut . '/vendor');
    }
    finally {
      $other_browser->stop();
      $other->stop();
    }
  }

  public function testBuildLeavesEnvironmentWhenChecksFail(): void {
    self::webserverCreateDocroot(self::$sut);

    $this->processRun('make', ['start'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();

    $port = self::webserverPort();
    $this->assertTrue(self::webserverPortAccepts($port), 'The webserver of the project is running.');

    // No Drupal release that the build supports runs on PHP 7.4.
    $this->setPlatformPhp('7.4.0');

    $this->processRun('make', ['build'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();
    $this->assertProcessAnyOutputContains('resolves the build for PHP 7.4.0');
    $this->assertProcessAnyOutputNotContains('[example] pre-stop script ran.');

    $this->assertTrue(self::webserverPortAccepts($port), 'A failed check leaves the webserver running.');
    $this->assertFileExists(self::$sut . '/build/web/index.html', 'A failed check leaves the build directory as it is.');
  }

  public function testWorkflow(): void {
    $this->processRun('make', ['start'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();
    $this->assertProcessAnyOutputNotContains('ENVIRONMENT READY');

    $this->processRun('make', ['stop'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('ENVIRONMENT STOPPED');

    // 'assemble' links the top-level items of the project into the build, so
    // the 'components' directory exists before it runs.
    File::dump(self::$sut . '/components/card/card.component.yml', self::COMPONENT_DEFINITION);
    File::dump(self::$sut . '/components/card/card.twig', "<div{{ attributes }}>{{ title }}</div>\n");

    $this->processRun('make', ['assemble'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('ASSEMBLE COMPLETE');
    $this->assertProcessAnyOutputContains('[example] post-assemble script ran.');
    $this->assertDirectoryExists(self::$sut . '/build/vendor');
    $this->assertFileExists(self::$sut . '/build/composer.json');
    $this->assertFileExists(self::$sut . '/build/composer.lock');
    $this->assertDirectoryExists(self::$sut . '/build/node_modules');
    $this->assertProcessAnyOutputContains('Would run build');

    $this->processRun('make', ['start'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('ENVIRONMENT READY');
    $this->assertProcessAnyOutputContains('[example] post-start script ran.');

    $this->processRun('make', ['stop'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('ENVIRONMENT STOPPED');
    $this->assertProcessAnyOutputContains('[example] pre-stop script ran.');

    $this->processRun('make', ['start'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();

    $this->processRun('make', ['provision'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('PROVISION COMPLETE');
    $this->assertProcessAnyOutputContains('[example] post-provision script ran.');
    $this->assertProcessAnyOutputNotContains('Do you really want to drop all tables in the database');
    $this->assertProcessAnyOutputContains('Caches pre-warmed.');
    $this->assertProcessAnyOutputNotContains('does not answer');

    // Provision is idempotent, and with the server stopped it points to
    // 'start' instead of leaving a login link that refuses connections.
    $this->processRun('make', ['stop'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();

    $this->processRun('make', ['provision'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('PROVISION COMPLETE');
    $this->assertProcessAnyOutputContains('[example] post-provision script ran.');
    $this->assertProcessAnyOutputNotContains('Do you really want to drop all tables in the database');
    $this->assertProcessAnyOutputContains('Skipped pre-warming caches: the development server does not answer on http://localhost:' . self::webserverPort() . '.');
    $this->assertProcessAnyOutputContains('Run start before you open the links above.');
    $this->assertFalse(self::webserverPortAccepts(self::webserverPort()), 'Provision leaves the server stopped.');

    $this->processRun('make', ['start'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();

    $this->processRun('make', ['drush', 'status'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('Database         : Connected');
    $this->assertProcessAnyOutputContains('Drupal bootstrap : Successful');

    // A command holding ':' and an option holding '=' reach Drush.
    $this->processRun('make', ['drush', '--', 'config:get', 'system.site', 'name', '--format=json'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('"system.site:name"');

    $browser_log = self::$tmp . '/browser.log';
    $this->processRun('make', ['login'], [], self::browserStubEnv($browser_log), $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('user/reset/1/');
    $this->assertFileDoesNotExist($browser_log, 'login opened the one-time login link in a browser, so the printed link no longer works.');

    $this->processRun('make', ['info'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('ENVIRONMENT INFO');
    $this->assertProcessAnyOutputContains('Drupal version:');
    $this->assertProcessAnyOutputContains('Webserver port:');
    $this->assertProcessAnyOutputContains('Site URL:           http://');

    $this->runLintSdc();

    $this->runLint();

    $this->processRun('make', ['test'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('BROWSER READY');
    $this->assertDirectoryExists(self::$sut . '/build/web/sites/simpletest/browser_output');

    $this->runJavascriptTests();

    $this->runUnitTests();

    $this->runKernelTests();

    $this->runFunctionalTests();

    $this->runFunctionalJavascriptTests();
  }

  protected function runLintSdc(): void {
    $this->processRun('make', ['lint-sdc'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('Findings at or above "warning": 0 of 0.');

    // A Notice finding prints and passes until the level includes it.
    File::dump(self::$sut . '/components/hero/hero.component.yml', self::COMPONENT_DEFINITION);
    File::dump(self::$sut . '/components/hero/hero.twig', "<div{{ attributes }}>{{ title ? true : false }}</div>\n");

    $this->processRun('make', ['lint-sdc'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('[Notice] your_extension:hero');
    $this->assertProcessAnyOutputContains('Findings at or above "warning": 0 of 1.');

    $this->processRun('make', ['lint-sdc'], [], ['SDC_DEVEL_FAIL_LEVEL' => 'notice'], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();
    $this->assertProcessAnyOutputContains('Findings at or above "notice": 1 of 1.');

    // An Error finding fails until the level is above it.
    File::dump(self::$sut . '/components/teaser/teaser.component.yml', self::COMPONENT_DEFINITION);
    File::dump(self::$sut . '/components/teaser/teaser.twig', "<div{{ attributes }}>{{ title }}{{ undefined_variable }}</div>\n");

    $this->processRun('make', ['lint-sdc'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();
    $this->assertProcessAnyOutputContains('[Error] your_extension:teaser');
    $this->assertProcessAnyOutputContains('Findings at or above "warning": 1 of 2.');

    $this->processRun('make', ['lint-sdc'], [], ['SDC_DEVEL_FAIL_LEVEL' => 'critical'], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('Findings at or above "critical": 0 of 2.');

    File::rmdir(self::$sut . '/components/hero');
    File::rmdir(self::$sut . '/components/teaser');
  }

  protected function runLint(): void {
    $this->processRun('make', ['lint'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();

    // The lint and test wrappers chdir into build/ before running PHP tools,
    // so a relative sys_get_temp_dir() resolves against build/ and tempnam()
    // fails. The wrapper resolves TMPDIR to an absolute path first, so
    // linting still passes when TMPDIR is relative.
    File::mkdir(self::$sut . '/.logs/relative-tmp', 0755);
    $this->processRun('make', ['lint'], [], ['TMPDIR' => '.logs/relative-tmp'], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();

    // PHP: introduce a PHPCS violation.
    File::append(self::$sut . '/your_extension.module', '$a=123;echo $a;' . "\n");

    $this->processRun('make', ['lint'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();

    $this->processRun('make', ['lint-fix'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);

    $this->processRun('make', ['lint'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();

    // JS: introduce a Prettier formatting violation (fixable).
    File::append(self::$sut . '/js/your_extension.js', 'Drupal.behaviors.yourExtension.testValue =     "test"   ;' . "\n");

    $this->processRun('make', ['lint'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();

    $this->processRun('make', ['lint-fix'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);

    $this->processRun('make', ['lint'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();

    // CSS: introduce a Stylelint order violation (fixable).
    File::append(self::$sut . '/css/your_extension.css', "\n" . '.test {' . "\n" . '  z-index: 1;' . "\n" . '  color: red;' . "\n" . '}' . "\n");

    $this->processRun('make', ['lint'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();

    $this->processRun('make', ['lint-fix'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);

    $this->processRun('make', ['lint'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();

    // Spelling: introduce a CSpell violation. CSpell has no autofix; restore
    // the file manually after asserting the failure.
    File::append(self::$sut . '/README.md', "\n" . 'A wnoirly word.' . "\n");

    $this->processRun('make', ['lint'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();

    File::replaceContentInFile(self::$sut . '/README.md', "\n" . 'A wnoirly word.' . "\n", '');

    $this->processRun('make', ['lint'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
  }

  protected function runJavascriptTests(): void {
    $this->processRun('make', ['test-javascript'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();

    // The 'test-js' alias resolves to the same target.
    $this->processRun('make', ['test-js'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();

    File::replaceContentInFile(self::$sut . '/js/your_extension.test.js', 'toMatch', 'not.toMatch');

    $this->processRun('make', ['test-javascript'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();

    // `test-javascript` must succeed in projects without any JavaScript tests
    // (CSS-only modules, modules without custom JavaScript).
    File::remove(self::$sut . '/js/your_extension.test.js');

    $this->processRun('make', ['test-javascript'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
  }

  protected function runUnitTests(): void {
    $this->processRun('make', ['test-unit'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();

    $this->assertTestCoverage();

    // The filter selects 1 of the 4 data sets.
    $this->processRun('make', ['test-unit', '--', '--filter=YourExtensionServiceUnitTest::testSanitize#0'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('OK (1 test, 1 assertion)');

    File::replaceContentInFile(self::$sut . '/tests/src/Unit/YourExtensionServiceUnitTest.php', 'assertEquals', 'assertNotEquals');

    $this->processRun('make', ['test-unit'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();
  }

  protected function runKernelTests(): void {
    $this->processRun('make', ['test-kernel'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();

    File::replaceContentInFile(self::$sut . '/tests/src/Kernel/YourExtensionServiceKernelTest.php', 'assertEquals', 'assertNotEquals');

    $this->processRun('make', ['test-kernel'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();
  }

  protected function runFunctionalTests(): void {
    $this->processRun('make', ['test-functional'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertDirectoryExists(self::$sut . '/build/web/sites/simpletest/browser_output');

    File::replaceContentInFile(self::$sut . '/tests/src/Functional/YourExtensionFunctionalTest.php', 'responseContains', 'responseNotContains');

    $this->processRun('make', ['test-functional'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();
  }

  protected function runFunctionalJavascriptTests(): void {
    $this->processRun('make', ['test-functional-javascript'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();

    File::replaceContentInFile(self::$sut . '/tests/src/FunctionalJavascript/YourExtensionSmokeFunctionalJavascriptTest.php', 'assertNotEmpty', 'assertEmpty');

    $this->processRun('make', ['test-functional-javascript'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();
  }

}
