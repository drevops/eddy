<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Tests\Unit;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\File\Testing\DirectoryAssertionsTrait;
use AlexSkrypnyk\File\Testing\FileAssertionsTrait;
use AlexSkrypnyk\PhpunitHelpers\Traits\EnvTrait;
use AlexSkrypnyk\PhpunitHelpers\Traits\SerializableClosureTrait;
use AlexSkrypnyk\PhpunitHelpers\UnitTestCase as UpstreamUnitTestCase;

abstract class UnitTestCase extends UpstreamUnitTestCase {

  use DirectoryAssertionsTrait;
  use EnvTrait;
  use FileAssertionsTrait;
  use SerializableClosureTrait;

  /**
   * The working directory that tearDown() restores.
   */
  protected string $originalCwd;

  protected function setUp(): void {
    parent::setUp();
    $this->originalCwd = File::cwd();
  }

  protected function tearDown(): void {
    chdir($this->originalCwd);
    self::envReset();
    parent::tearDown();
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
   * The root of the repository, which holds the template.
   */
  protected static function rootDir(): string {
    return dirname(__DIR__, 4);
  }

  protected static function installerDir(): string {
    return dirname(__DIR__, 2);
  }

  /**
   * The entry script of the installer source, which loads 'src/'.
   */
  protected static function installerPath(): string {
    return self::installerDir() . '/installer.php';
  }

  protected static function fixturesDir(): string {
    return dirname(__DIR__) . '/Fixtures';
  }

}
