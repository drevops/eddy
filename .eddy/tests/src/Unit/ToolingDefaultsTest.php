<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use function DrevOps\Eddy\Tooling\asset_files;
use function tooling_default_files as install_tooling_default_files;
use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the files that the tooling ships against the template.
 *
 * The tooling's assets are the only copy of each tool's configuration, apart
 * from the npm manifest and its lock file, which the template keeps for its
 * own build.
 */
#[CoversNothing]
#[Group('p0')]
final class ToolingDefaultsTest extends UnitTestCase {

  /**
   * The files that both the template and the tooling ship.
   */
  protected const array SHARED_FILES = ['package-lock.json', 'package.json'];

  public static function setUpBeforeClass(): void {
    self::envSet('SCRIPT_RUN_SKIP', '1');
    require_once self::rootDir() . '/install.php';
    parent::setUpBeforeClass();
  }

  public function testTemplateHoldsNoToolingFile(): void {
    $in_template = array_values(array_filter(asset_files(self::toolingDir() . '/assets'), static fn(string $file): bool => File::exists(self::rootDir() . '/' . $file)));

    $this->assertSame(self::SHARED_FILES, $in_template, 'The template holds a file that the tooling ships. Keep it in .eddy/tooling/assets/ only.');
  }

  public function testInstallerRemovesSharedFiles(): void {
    $this->assertSame(self::SHARED_FILES, install_tooling_default_files(), 'The installer removes other files than the template shares with the tooling.');
  }

  #[DataProvider('dataProviderSharedFileMatchesTemplate')]
  public function testSharedFileMatchesTemplate(string $file): void {
    $this->assertSame(File::read(self::rootDir() . '/' . $file), File::read(self::toolingDir() . '/assets/' . $file), sprintf('The tooling copy of %s differs from the template copy.', $file));
  }

  public static function dataProviderSharedFileMatchesTemplate(): \Iterator {
    foreach (self::SHARED_FILES as $file) {
      yield $file => [$file];
    }
  }

  public function testAssetsUseExtensionTokensOnly(): void {
    foreach (asset_files(self::toolingDir() . '/assets') as $file) {
      $content = File::read(self::toolingDir() . '/assets/' . $file);
      preg_match_all('/#;([<>]) ([A-Z0-9_]+)/', $content, $matches, PREG_SET_ORDER);
      $open = [];

      foreach ($matches as [, $direction, $token]) {
        $this->assertContains($token, ['EXTENSION_MODULE', 'EXTENSION_THEME'], sprintf('%s holds a %s block, which render_tool_config() never strips.', $file, $token));

        if ($direction === '<') {
          $this->assertArrayNotHasKey($token, $open, sprintf('%s opens a %s block inside another.', $file, $token));
          $open[$token] = TRUE;

          continue;
        }

        $this->assertArrayHasKey($token, $open, sprintf('%s closes a %s block that is not open.', $file, $token));
        unset($open[$token]);
      }

      $this->assertSame([], $open, sprintf('%s leaves a block open.', $file));
    }
  }

}
