<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Tests\Functional;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\PhpunitHelpers\Traits\ProcessTrait;
use AlexSkrypnyk\PhpunitHelpers\Traits\TuiTrait;
use DrevOps\Eddy\Installer\Tests\Unit\UnitTestCase;

abstract class FunctionalTestCase extends UnitTestCase {

  use ProcessTrait;
  use TuiTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    chdir(self::$sut);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->processTearDown();

    parent::tearDown();
  }

  /**
   * {@inheritdoc}
   */
  public static function locationsFixturesDir(): string {
    return 'tests/Fixtures';
  }

  /**
   * The installer that Box builds, which a release ships.
   *
   * The CI jobs that run it build it with 'composer build' first.
   */
  protected static function builtInstallerPath(): string {
    $dir = self::installerDir();
    $path = $dir . '/build/install.php';

    if (!File::exists($path)) {
      throw new \RuntimeException(sprintf('%s is missing. Build it with "composer --working-dir=.eddy/installer build".', $path));
    }

    $sources = [$dir . '/bin/installer.php', $dir . '/box.json', $dir . '/composer.json', $dir . '/composer.lock', ...(glob($dir . '/src/*.php') ?: [])];
    $newest = max(array_map(static fn(string $source): int => (int) filemtime($source), $sources));

    if ((int) filemtime($path) < $newest) {
      throw new \RuntimeException(sprintf('%s is older than its source. Build it again with "composer --working-dir=.eddy/installer build".', $path));
    }

    return $path;
  }

}
