<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Assets\Tests\Unit;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\File\Testing\DirectoryAssertionsTrait;
use AlexSkrypnyk\File\Testing\FileAssertionsTrait;
use AlexSkrypnyk\PhpunitHelpers\Traits\EnvTrait;
use AlexSkrypnyk\PhpunitHelpers\UnitTestCase as UpstreamUnitTestCase;
use phpmock\MockBuilder;
use phpmock\phpunit\PHPMock;

abstract class UnitTestCase extends UpstreamUnitTestCase {

  use DirectoryAssertionsTrait;
  use EnvTrait;
  use FileAssertionsTrait;
  use PHPMock;

  /**
   * The namespaces whose code quotes shell arguments that tests assert on.
   */
  protected const array QUOTING_NAMESPACES = [__NAMESPACE__, 'DrevOps\\Eddy\\Assets', 'DrevOps\\Eddy\\Assets\\Claude'];

  /**
   * The function mocks, keyed by namespace and function name.
   *
   * @var array<string, \phpmock\Mock>
   */
  protected array $mocks = [];

  /**
   * The working directory that tearDown() restores.
   */
  protected string $originalCwd;

  protected function setUp(): void {
    parent::setUp();
    $this->originalCwd = File::cwd();

    // The generators quote for the host, so the tests assert the POSIX
    // commands on every host.
    foreach (self::QUOTING_NAMESPACES as $namespace) {
      $this->mockFunction('escapeshellarg', self::shellQuote(...), $namespace);
    }
  }

  protected function tearDown(): void {
    chdir($this->originalCwd);
    self::envReset();

    foreach ($this->mocks as $mock) {
      $mock->disable();
    }

    $this->mocks = [];
    parent::tearDown();
  }

  /**
   * Replace a function in a namespace until the test ends.
   *
   * @param string $function_name
   *   The function name.
   * @param callable $callback
   *   The callback that runs in place of the function.
   * @param string $namespace
   *   The namespace whose calls the mock answers.
   */
  protected function mockFunction(string $function_name, callable $callback, string $namespace): void {
    $key = $namespace . '\\' . $function_name;

    // php-mock enables 1 mock per function, so a new mock replaces the old.
    if (isset($this->mocks[$key])) {
      $this->mocks[$key]->disable();
    }

    $mock = (new MockBuilder())->setNamespace($namespace)->setName($function_name)->setFunction($callback)->build();
    $mock->enable();
    $this->mocks[$key] = $mock;
  }

  /**
   * Run a callback and return the output it prints.
   *
   * @param callable(): mixed $callback
   *   The code to run.
   *
   * @return string
   *   The captured output.
   */
  protected function capture(callable $callback): string {
    ob_start();

    try {
      $callback();
    }
    finally {
      $output = (string) ob_get_clean();
    }

    return $output;
  }

  /**
   * Quote a shell argument the way escapeshellarg() does on POSIX systems.
   */
  protected static function shellQuote(string $argument): string {
    return "'" . str_replace("'", "'\\''", $argument) . "'";
  }

  protected static function assetsDir(): string {
    return dirname(__DIR__, 2);
  }

  protected static function fixturesDir(): string {
    return __DIR__ . '/../Fixtures';
  }

}
