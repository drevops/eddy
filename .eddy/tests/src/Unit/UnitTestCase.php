<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Tooling\Tests\Unit\UnitTestCase as ToolingUnitTestCase;

abstract class UnitTestCase extends ToolingUnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected const array QUOTING_NAMESPACES = [...parent::QUOTING_NAMESPACES, 'DrevOps\\Eddy\\Tests\\Unit', 'DrevOps\\Eddy\\Assets', 'DrevOps\\Eddy\\Assets\\Claude'];

  protected static function rootDir(): string {
    return dirname(__DIR__, 4);
  }

  /**
   * {@inheritdoc}
   *
   * Starts with rootDir(), so on Windows both build the same path string for
   * a tooling file.
   */
  protected static function toolingDir(): string {
    return self::rootDir() . '/.eddy/tooling';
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
