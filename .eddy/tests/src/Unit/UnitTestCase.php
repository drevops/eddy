<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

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
    // The package autoloads nothing, as its commands load the helpers.
    require_once self::toolingDir() . '/src/helpers.php';
  }

  protected function tearDown(): void {
    chdir($this->originalCwd);
    self::envReset();
    parent::tearDown();
  }

  protected static function rootDir(): string {
    return dirname(__DIR__, 4);
  }

  /**
   * The 'drevops/eddy-tooling' package that Composer installs for the tests.
   */
  protected static function toolingDir(): string {
    return dirname(__DIR__, 2) . '/vendor/drevops/eddy-tooling';
  }

  protected static function fixturesDir(): string {
    return dirname(__DIR__, 2) . '/fixtures';
  }

  /**
   * Read the constraint that the template requires the tooling package with.
   *
   * @return string
   *   The constraint in '.eddy/tooling-version'.
   */
  protected static function toolingConstraint(): string {
    $constraint = trim(File::read(self::rootDir() . '/.eddy/tooling-version'));

    self::assertNotSame('', $constraint, '.eddy/tooling-version holds no constraint.');

    return $constraint;
  }

}
