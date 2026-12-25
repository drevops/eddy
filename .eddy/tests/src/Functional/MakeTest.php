<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Functional;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;

/**
 * Tests the Makefile wrapper.
 *
 * The test commands need a WebDriver backend, so they run in a different CI
 * group from the other methods.
 */
final class MakeTest extends ToolingTestCase {

  /**
   * {@inheritdoc}
   */
  protected function sutPrepare(): void {
    // The extension directory in the build holds symlinks that resolve outside
    // it, so 'phpunit/php-file-iterator' checks their whole absolute path for
    // hidden directories unless the build patches it. The test commands run
    // below a hidden directory, so their coverage shows that the patch works.
    if ($this->name() === 'testTestCommands') {
      self::$sut = self::locationsMkdir(self::$workspace . '/.hidden/sut');
    }

    parent::sutPrepare();
  }

  /**
   * Tests the environment commands on a docroot without an assembled site.
   */
  #[Group('p1')]
  public function testEnvironment(): void {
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

    File::remove(self::$sut . '/.env');

    self::webserverCreateDocroot(self::$sut);

    $this->processRun('make', ['start'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('ENVIRONMENT READY');

    $port = self::webserverDotenvPort(self::$sut);
    $this->assertNotNull($port, 'start records the port it discovered in .env.');
    $this->assertGreaterThanOrEqual(8000, (int) $port);
    $this->assertLessThanOrEqual(8099, (int) $port);
    $this->assertTrue(self::webserverPortAccepts($port), 'The webserver listens on the discovered port.');

    // No Drupal release that the build supports runs on PHP 7.4.
    $this->setPlatformPhp('7.4.0');

    $this->processRun('make', ['build'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();
    $this->assertProcessAnyOutputContains('resolves the build for PHP 7.4.0');
    $this->assertProcessAnyOutputNotContains('[example] pre-stop script ran.');

    $this->assertTrue(self::webserverPortAccepts($port), 'A failed check leaves the webserver running.');
    $this->assertFileExists(self::$sut . '/build/web/index.html', 'A failed check leaves the build directory as it is.');

    // The scaffold has no 'composer.dev.json' of its own.
    File::remove(self::$sut . '/composer.dev.json');

    $this->assertResetStopsProject($port);

    $this->assertStopAndResetLeaveAnotherProject();
  }

  /**
   * Tests building, provisioning and logging into the site, then linting it.
   */
  #[Group('p6')]
  public function testLifecycle(): void {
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
    $this->assertProcessAnyOutputContains('Skipped pre-warming caches: the development server does not answer on http://');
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
    $this->assertProcessAnyOutputContains('Generated files:    .cspell-project-words.txt, ');

    $this->processRun('make', ['eject'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('Usage: vendor/bin/eddy-eject <file> [<file> ...]');

    $this->runLintSdc();

    $this->runLint();
  }

  /**
   * Tests the test commands on a built and provisioned site.
   */
  #[Group('p4')]
  public function testTestCommands(): void {
    $this->processRun('make', ['assemble'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('ASSEMBLE COMPLETE');
    $this->assertProcessAnyOutputContains('to phpunit/php-file-iterator');

    $this->processRun('make', ['start'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();

    $this->processRun('make', ['provision'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('PROVISION COMPLETE');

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

  /**
   * Assert that 'reset' stops the running project and removes its artifacts.
   *
   * @param string $port
   *   The port of the running webserver of the project.
   */
  protected function assertResetStopsProject(string $port): void {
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

  /**
   * Assert that 'stop' and 'reset' leave the servers of another project.
   */
  protected function assertStopAndResetLeaveAnotherProject(): void {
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
    // The lint and test wrappers chdir into build/ before running PHP tools,
    // so a relative sys_get_temp_dir() resolves against build/ and tempnam()
    // fails. The wrapper resolves TMPDIR to an absolute path first, so
    // linting still passes when TMPDIR is relative.
    File::mkdir(self::$sut . '/.logs/relative-tmp', 0755);
    $this->processRun('make', ['lint'], [], ['TMPDIR' => '.logs/relative-tmp'], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();

    // 'lint' stops at the first tool that fails, so each violation below goes
    // to a tool that runs before the tool of the previous one. The output then
    // names the newest violation and not the previous one.
    //
    // Spelling: CSpell runs last.
    File::append(self::$sut . '/README.md', "\n" . 'A wnoirly word.' . "\n");

    $this->processRun('make', ['lint'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();
    $this->assertProcessAnyOutputContains('wnoirly');

    // CSS: a fixable Stylelint order violation.
    File::append(self::$sut . '/css/your_extension.css', "\n" . '.test {' . "\n" . '  z-index: 1;' . "\n" . '  color: red;' . "\n" . '}' . "\n");

    $this->processRun('make', ['lint'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();
    $this->assertProcessAnyOutputContains('your_extension.css');
    $this->assertProcessAnyOutputNotContains('wnoirly');

    // JS: a fixable Prettier formatting violation.
    File::append(self::$sut . '/js/your_extension.js', 'Drupal.behaviors.yourExtension.testValue =     "test"   ;' . "\n");

    $this->processRun('make', ['lint'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();
    $this->assertProcessAnyOutputContains('your_extension.js');
    $this->assertProcessAnyOutputNotContains('your_extension.css');

    // Composer: a fixable key order violation in composer.json.
    File::replaceContentInFile(self::$sut . '/composer.json', '"license": "GPL-2.0-or-later",' . "\n" . '    "type": "drupal-module",', '"type": "drupal-module",' . "\n" . '    "license": "GPL-2.0-or-later",');

    $this->processRun('make', ['lint'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();
    $this->assertProcessAnyOutputContains('composer.json is not normalized');
    $this->assertProcessAnyOutputNotContains('your_extension.js');

    // Twig: the assemble command symlinks each top-level extension item into
    // the build, so a real templates/ directory becomes a symlink in the tree
    // that the Twig tools scan. Recreate that layout, so the templates are
    // reachable from the scanned build directory only by following the
    // templates/ symlink.
    $types = "{% extends '@block/block.html.twig' %}\n{% types {attributes: 'string', title_prefix: 'string', title_attributes: 'string', title_suffix: 'string', label: 'string', content: 'string'} %}\n";
    File::dump(self::$sut . '/templates/your_extension.html.twig', $types . '{% block content %}{{ contnet }}{% endblock %}' . "\n");
    symlink(self::$sut . '/templates', self::$sut . '/build/web/modules/custom/your_extension/templates');

    // TwigStan: a mistyped variable in a template that declares its variables
    // and extends a template of core.
    $this->processRun('make', ['lint'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();
    $this->assertProcessAnyOutputContains("Variable 'contnet' does not exist.");
    $this->assertProcessAnyOutputContains('templates/your_extension.html.twig:3');
    $this->assertProcessAnyOutputNotContains('composer.json is not normalized');

    // Twig CS Fixer: a fixable delimiter-spacing violation.
    File::dump(self::$sut . '/templates/your_extension.html.twig', $types . '{% block content %}{{content}}{% endblock %}' . "\n");

    $this->processRun('make', ['lint'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();
    $this->assertProcessAnyOutputContains('your_extension.html.twig');
    $this->assertProcessAnyOutputNotContains('contnet');

    // PHP: a fixable PHPCS violation. PHPCS runs first.
    File::append(self::$sut . '/your_extension.module', '$a=123;echo $a;' . "\n");

    $this->processRun('make', ['lint'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();
    $this->assertProcessAnyOutputContains('your_extension.module');
    $this->assertProcessAnyOutputNotContains('your_extension.html.twig');

    $this->processRun('make', ['lint-fix'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);

    // CSpell has no autofix, so the word is removed by hand.
    File::replaceContentInFile(self::$sut . '/README.md', "\n" . 'A wnoirly word.' . "\n", '');

    $this->processRun('make', ['lint'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
  }

  protected function runJavascriptTests(): void {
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
    $this->assertProcessAnyOutputNotContains('Configured filter does not match any files');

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

    $this->processRun('make', ['test-kernel', '--', '--filter=YourExtensionServiceKernelTest'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();
  }

  protected function runFunctionalTests(): void {
    $this->processRun('make', ['test-functional'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertDirectoryExists(self::$sut . '/build/web/sites/simpletest/browser_output');

    self::failBeforeSiteInstall('tests/src/Functional/YourExtensionFunctionalTest.php');

    $this->processRun('make', ['test-functional'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();
    $this->assertProcessAnyOutputContains(self::FAILURE_MESSAGE);
  }

  protected function runFunctionalJavascriptTests(): void {
    $this->processRun('make', ['test-functional-javascript'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();

    self::failBeforeSiteInstall('tests/src/FunctionalJavascript/YourExtensionSmokeFunctionalJavascriptTest.php');

    $this->processRun('make', ['test-functional-javascript'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();
    $this->assertProcessAnyOutputContains(self::FAILURE_MESSAGE);
  }

}
