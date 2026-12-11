<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use function DrevOps\Eddy\Tooling\phpstan_baseline_include;
use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[CoversFunction('DrevOps\Eddy\Tooling\phpstan_baseline_include')]
#[RunTestsInSeparateProcesses]
#[Group('p0')]
final class HelpersPhpstanBaselineTest extends UnitTestCase {

  #[DataProvider('dataProviderPhpstanBaselineInclude')]
  public function testPhpstanBaselineInclude(bool $project_baseline, ?string $previous, string $extension_path, string $expected): void {
    $dir = self::$tmp . '/phpstan_baseline_' . uniqid();
    File::mkdir($dir . '/build');

    if ($project_baseline) {
      File::dump($dir . '/phpstan-baseline.neon', "parameters:\n\tignoreErrors: []\n");
    }

    if ($previous !== NULL) {
      File::dump($dir . '/build/phpstan-baseline.neon', $previous);
    }

    chdir($dir);

    phpstan_baseline_include('build', $extension_path);

    $this->assertSame($expected, File::read($dir . '/build/phpstan-baseline.neon'));
  }

  public static function dataProviderPhpstanBaselineInclude(): \Iterator {
    yield 'module with a baseline' => [TRUE, NULL, 'web/modules/custom/my_module', "includes:\n  - web/modules/custom/my_module/phpstan-baseline.neon\n"];
    yield 'theme with a baseline' => [TRUE, NULL, 'web/themes/custom/my_theme', "includes:\n  - web/themes/custom/my_theme/phpstan-baseline.neon\n"];
    yield 'without a baseline' => [FALSE, NULL, 'web/modules/custom/my_module', ''];
    yield 'baseline removed after a previous include' => [FALSE, "includes:\n  - web/modules/custom/my_module/phpstan-baseline.neon\n", 'web/modules/custom/my_module', ''];
    yield 'baseline added after an empty include' => [TRUE, '', 'web/modules/custom/my_module', "includes:\n  - web/modules/custom/my_module/phpstan-baseline.neon\n"];
  }

  public function testPhpstanBaselineIncludeUnwritable(): void {
    $dir = self::$tmp . '/phpstan_baseline_unwritable_' . uniqid();
    File::mkdir($dir);
    chdir($dir);
    $this->mockFunction('file_put_contents', fn(): false => FALSE);
    $this->mockQuit(1);

    $output = $this->capture(fn() => phpstan_baseline_include('build', 'web/modules/custom/my_module'), 1);

    $this->assertStringContainsString('[FAIL] Unable to write build/phpstan-baseline.neon.', $output);
  }

}
