<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use function DrevOps\Eddy\Tooling\extension_items;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[CoversFunction('DrevOps\Eddy\Tooling\extension_items')]
#[RunTestsInSeparateProcesses]
#[Group('p0')]
final class HelpersExtensionItemsTest extends UnitTestCase {

  /**
   * @param array<int, string> $files
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderExtensionItems')]
  public function testExtensionItems(array $files, string $build_dir, array $expected): void {
    $root = self::$tmp . '/project';
    File::mkdir($root);

    foreach ($files as $file) {
      File::dump($root . '/' . $file);
    }

    $this->assertSame($expected, extension_items($root, $build_dir));
  }

  public static function dataProviderExtensionItems(): \Iterator {
    yield 'empty project' => [[], 'build', []];
    yield 'files and directories in name order' => [['js/a.js', 'my.info.yml', 'css/a.css'], 'build', ['css', 'js', 'my.info.yml']];
    yield 'build and vendor left out' => [['build/web/index.php', 'vendor/bin/eddy-assemble', 'src/A.php'], 'build', ['src']];
    yield 'dot entries left out' => [['.github/workflows/test.yml', '.editorconfig', 'README.md'], 'build', ['README.md']];
    yield 'another build directory' => [['out/index.php', 'build/notes.md'], 'out', ['build']];
  }

}
