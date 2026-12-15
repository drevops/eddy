<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use function DrevOps\Eddy\Tooling\default_drupal_version;
use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[CoversFunction('DrevOps\Eddy\Tooling\default_drupal_version')]
#[CoversFunction('DrevOps\Eddy\Tooling\drupal_majors_allowed')]
#[Group('p0')]
final class HelpersDefaultDrupalVersionTest extends UnitTestCase {

  #[DataProvider('dataProviderDefaultDrupalVersion')]
  public function testDefaultDrupalVersion(?string $requirement, string $expected): void {
    $file = self::$tmp . '/my_module.info.yml';

    if ($requirement !== NULL) {
      File::dump($file, "name: My module\ntype: module\n" . $requirement . "\n");
    }

    $this->assertSame($expected, default_drupal_version($file));
  }

  public static function dataProviderDefaultDrupalVersion(): \Iterator {
    yield 'missing file' => [NULL, '12'];
    yield 'no requirement' => ['', '12'];
    yield 'requirement without a major' => ['core_version_requirement: "*"', '12'];
    yield 'single major' => ['core_version_requirement: ^11', '11'];
    yield 'highest major' => ['core_version_requirement: ^10 || ^11', '11'];
    yield 'minor' => ['core_version_requirement: ^10.3 || ^11.1', '11'];
    yield 'tilde' => ['core_version_requirement: ~11.2', '11'];
    yield 'newest stable major' => ['core_version_requirement: ^11 || ^12', '12'];
    yield 'major without a stable release' => ['core_version_requirement: ^11 || ^12 || ^13', '12'];
    yield 'only majors without a stable release' => ['core_version_requirement: ^14 || ^13', '13'];
    yield 'comment after the value' => ['core_version_requirement: ^11 # Support ^12 next.', '11'];
    yield 'quoted value' => ["core_version_requirement: '^10 || ^11'", '11'];
    yield 'comparison range' => ['core_version_requirement: >=11 <12', '11'];
    yield 'open comparison' => ['core_version_requirement: >=10.3', '12'];
    yield 'upper bound inside a major' => ['core_version_requirement: <11.5', '11'];
    yield 'tilde with a patch' => ['core_version_requirement: ~10.3.1', '10'];
    yield 'bare tilde major' => ['core_version_requirement: ~11', '11'];
    yield 'open comparison above the stable major' => ['core_version_requirement: >=13', '13'];
  }

  public function testDefaultDrupalVersionFindsInfoFile(): void {
    File::dump(self::$sut . '/my_theme.info.yml', "name: My theme\ntype: theme\ncore_version_requirement: ^11.4\n");
    chdir(self::$sut);

    $this->assertSame('11', default_drupal_version());
  }

  public function testDefaultDrupalVersionWithoutInfoFile(): void {
    chdir(self::$sut);

    $this->assertSame('12', default_drupal_version());
  }

}
