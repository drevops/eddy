<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Functional;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Tests\Traits\WebserverTrait;

abstract class ToolingTestCase extends FunctionalTestCase {

  use WebserverTrait;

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

  /**
   * The message of a test class that failBeforeSiteInstall() changed.
   */
  protected const string FAILURE_MESSAGE = 'The test fails before the site install.';

  protected int $longTimeout = 600;

  protected int $defaultTimeout = 300;

  protected int $defaultIdleTimeout = 120;

  /**
   * The 'DRUPAL_VERSION' of the process and of '$_ENV' before the test.
   *
   * @var array{process: string|false, env: mixed}
   */
  protected array $drupalVersionBefore = ['process' => FALSE, 'env' => NULL];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    $this->drupalVersionBefore = ['process' => getenv('DRUPAL_VERSION'), 'env' => $_ENV['DRUPAL_VERSION'] ?? NULL];

    parent::setUp();

    // The tooling hides the Composer output, and Composer runs longer on
    // Windows than the idle timeout allows between 2 lines.
    if (PHP_OS_FAMILY === 'Windows') {
      $this->defaultIdleTimeout = $this->defaultTimeout;
    }

    $this->assertDirectoryContainsString(self::$sut, 'scaffold');

    // Drupal 12 requires PHP 8.5, so the project builds Drupal 11, which
    // runs on every PHP version that the tests support. Symfony Process passes
    // '$_ENV' to the commands it runs, and drops a variable that 'putenv()'
    // alone sets.
    self::envSet('DRUPAL_VERSION', '11');
    $_ENV['DRUPAL_VERSION'] = '11';
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    self::webserverStop(self::$sut, self::webserverPort());
    sleep(1);

    // Give enough permission to clean the build dir.
    if (File::exists('build')) {
      @exec('chmod -Rf 777 build');
    }

    parent::tearDown();

    // The parent unsets the variable instead of restoring a value it had.
    if ($this->drupalVersionBefore['process'] !== FALSE) {
      putenv('DRUPAL_VERSION=' . $this->drupalVersionBefore['process']);
    }

    if ($this->drupalVersionBefore['env'] === NULL) {
      unset($_ENV['DRUPAL_VERSION']);
    }
    else {
      $_ENV['DRUPAL_VERSION'] = $this->drupalVersionBefore['env'];
    }
  }

  /**
   * Resolve the webserver port of the project under test.
   *
   * The environment comes first, then the project '.env', then the default,
   * in the order the tooling resolves it.
   */
  protected static function webserverPort(): string {
    $port = self::envGet('WEBSERVER_PORT');

    if (is_string($port) && $port !== '') {
      return $port;
    }

    $dotenv = self::$sut . '/.env';
    $env = File::exists($dotenv) ? parse_ini_string(File::read($dotenv)) : FALSE;
    $value = is_array($env) ? ($env['WEBSERVER_PORT'] ?? NULL) : NULL;

    return is_scalar($value) ? (string) $value : '8000';
  }

  /**
   * Build an environment whose browser commands are stubs.
   *
   * Drush opens a link with 'xdg-open' or 'open', and needs DISPLAY for it on
   * Linux. Each stub appends its arguments to a log instead of opening a
   * browser.
   *
   * @param string $log
   *   The file that the stubs append to.
   *
   * @return array<string, string>
   *   The environment variables to run a command with.
   */
  protected static function browserStubEnv(string $log): array {
    $dir = self::$tmp . '/browser_stubs';

    foreach (['open', 'xdg-open'] as $command) {
      File::dump($dir . '/' . $command, sprintf("#!/bin/sh\necho \"\$@\" >> %s\n", escapeshellarg($log)));
      chmod($dir . '/' . $command, 0755);
    }

    $path = self::envGet('PATH');

    return ['DISPLAY' => ':0', 'PATH' => $dir . (is_string($path) && $path !== '' ? PATH_SEPARATOR . $path : '')];
  }

  /**
   * Set 'config.platform.php' in the 'composer.dev.json' of the project.
   *
   * @param string $version
   *   The PHP version that Composer resolves the build for, such as '8.4.0'.
   */
  protected function setPlatformPhp(string $version): void {
    $this->setDevManifestValue('config.platform.php', $version);
  }

  /**
   * Set a value in the 'composer.dev.json' of the project.
   *
   * The project has the file only when it overrides the tooling's manifest, so
   * a missing file starts empty.
   *
   * @param string $path
   *   The keys to the value, joined with dots, such as 'config.platform.php'.
   * @param string $value
   *   The value.
   */
  protected function setDevManifestValue(string $path, string $value): void {
    $manifest = self::$sut . '/composer.dev.json';
    $config = File::exists($manifest) ? json_decode(File::read($manifest), TRUE) : [];
    $this->assertIsArray($config);

    $target = &$config;
    foreach (explode('.', $path) as $key) {
      if (!isset($target[$key]) || !is_array($target[$key])) {
        $target[$key] = [];
      }

      $target = &$target[$key];
    }

    $target = $value;
    unset($target);

    File::dump($manifest, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
  }

  /**
   * Make a browser test of the project fail before it installs a site.
   *
   * @param string $file
   *   The file of the test class, relative to the project root.
   */
  protected static function failBeforeSiteInstall(string $file): void {
    $path = self::$sut . '/' . $file;
    $set_up = sprintf("\n\n  protected function setUp(): void {\n    \$this->fail('%s');\n  }\n", self::FAILURE_MESSAGE);
    File::dump($path, (string) preg_replace('/^class \w+ extends \w+ \{$/m', '$0' . addcslashes($set_up, '\\$'), File::read($path)));
  }

  protected function assertTestCoverage(?string $dir = NULL): void {
    $dir ??= self::$sut;
    $this->assertFileExists($dir . '/.logs/coverage/phpunit/cobertura.xml');
    $this->assertFileNotContainsString($dir . '/.logs/coverage/phpunit/cobertura.xml', 'coverage line-rate="0"');
    $this->assertFileExists($dir . '/.logs/coverage/phpunit/.coverage-html/index.html');
    $this->assertFileContainsString($dir . '/.logs/coverage/phpunit/coverage.txt', ' Summary:');
    // A change in the coverage value usually means that PHPUnit discovered a
    // different number of source files.
    $this->assertFileContainsString($dir . '/.logs/coverage/phpunit/.coverage-html/index.html', '28.57% covered');
  }

}
