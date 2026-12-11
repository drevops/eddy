<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
#[Group('p0')]
final class PhpstanBaselineTest extends UnitTestCase {

  protected const string BASELINE = "parameters:\n\tignoreErrors:\n\t\t-\n\t\t\tmessage: '#^Error\\.$#'\n\t\t\tcount: 1\n\t\t\tpath: src/Example.php\n";

  protected const string PREVIOUS_BASELINE = "parameters:\n\tignoreErrors: []\n";

  /**
   * The project directory of the current test.
   */
  protected string $dir;

  #[DataProvider('dataProviderPhpstanBaseline')]
  public function testPhpstanBaseline(string $type, bool $linked, bool $windows): void {
    $extension_path = sprintf('web/%s/custom/my_extension', $type === 'theme' ? 'themes' : 'modules');
    $this->createProject($type, $extension_path, $linked);
    $this->mockWindows($windows);
    $this->mockPassthru(['cmd' => self::phpstanCommand($windows, $extension_path), 'output' => " [OK] Baseline generated with 1 error.\n"]);

    // The mocked passthru() runs no PHPStan, so the baseline it would write
    // exists beforehand: at the root through the link, or in the build.
    File::dump($linked ? $this->dir . '/phpstan-baseline.neon' : $this->dir . '/build/' . $extension_path . '/phpstan-baseline.neon', self::BASELINE);

    $output = $this->runCommand('eddy-phpstan-baseline');

    $this->assertSame(implode("\n", [
      '[TASK] Generating the PHPStan baseline of my_extension.',
      ' [OK] Baseline generated with 1 error.',
      '[ OK ] PHPStan baseline written to phpstan-baseline.neon.',
    ]) . "\n", $output);

    $build_baseline = $this->dir . '/build/' . $extension_path . '/phpstan-baseline.neon';
    $this->assertSame(self::BASELINE, File::read($this->dir . '/phpstan-baseline.neon'), 'The project root holds the generated baseline.');
    $this->assertTrue(is_link($build_baseline), 'The build links the baseline of the project root.');
    $this->assertSame(self::slashPath($this->dir . '/phpstan-baseline.neon'), self::slashPath((string) readlink($build_baseline)));
    $this->assertSame(sprintf("includes:\n  - %s/phpstan-baseline.neon\n", $extension_path), File::read($this->dir . '/build/phpstan-baseline.neon'), 'The build configuration includes the baseline.');
  }

  public static function dataProviderPhpstanBaseline(): \Iterator {
    yield 'module, first baseline' => ['module', FALSE, FALSE];
    yield 'module, linked baseline' => ['module', TRUE, FALSE];
    yield 'theme, first baseline' => ['theme', FALSE, FALSE];
    yield 'theme, linked baseline' => ['theme', TRUE, FALSE];
    yield 'module, first baseline on Windows' => ['module', FALSE, TRUE];
  }

  #[DataProvider('dataProviderPhpstanBaselineFailsWithoutBuild')]
  public function testPhpstanBaselineFailsWithoutBuild(bool $binary, bool $config, string $expected): void {
    $this->createProject('module', 'web/modules/custom/my_extension', FALSE, $binary, $config);
    $this->mockPassthruNever();
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-phpstan-baseline', 1);

    $this->assertSame('[TASK] Generating the PHPStan baseline of my_extension.' . "\n" . $expected . "\n", $output);
    $this->assertFileDoesNotExist($this->dir . '/phpstan-baseline.neon');
  }

  public static function dataProviderPhpstanBaselineFailsWithoutBuild(): \Iterator {
    $no_binary = '[FAIL] The build does not install PHPStan. Run assemble, then run this command again.';
    $no_config = '[FAIL] The build has no phpstan.neon. Add phpstan.neon to the project, run assemble, then run this command again.';

    yield 'no PHPStan' => [FALSE, TRUE, $no_binary];
    yield 'no PHPStan and no phpstan.neon' => [FALSE, FALSE, $no_binary];
    yield 'no phpstan.neon' => [TRUE, FALSE, $no_config];
  }

  public function testPhpstanBaselineFailsWhenPhpstanFails(): void {
    $extension_path = 'web/modules/custom/my_extension';
    $this->createProject('module', $extension_path, TRUE);
    $this->mockPassthru(['cmd' => self::phpstanCommand(FALSE, $extension_path), 'output' => "Invalid configuration.\n", 'result_code' => 1]);
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-phpstan-baseline', 1);

    $this->assertStringEndsWith("Invalid configuration.\n[FAIL] PHPStan could not generate the baseline.\n", $output);
    $this->assertSame(self::PREVIOUS_BASELINE, File::read($this->dir . '/phpstan-baseline.neon'), 'The previous baseline stays.');
    $this->assertSame('', File::read($this->dir . '/build/phpstan-baseline.neon'), 'The build configuration stays as assemble wrote it.');
  }

  /**
   * Create a project with an assembled build and change into it.
   *
   * @param string $type
   *   The extension type that the '.info.yml' file declares.
   * @param string $extension_path
   *   The extension's directory, relative to the build directory.
   * @param bool $linked
   *   Whether the project has a baseline that the build links.
   * @param bool $binary
   *   Whether the build installs PHPStan.
   * @param bool $config
   *   Whether the build has 'phpstan.neon'.
   */
  protected function createProject(string $type, string $extension_path, bool $linked, bool $binary = TRUE, bool $config = TRUE): void {
    $this->dir = self::$tmp . '/phpstan_baseline_' . uniqid();
    File::dump($this->dir . '/my_extension.info.yml', sprintf("name: My Extension\ntype: %s\n", $type));
    File::mkdir($this->dir . '/build/' . $extension_path);

    if ($binary) {
      File::dump($this->dir . '/build/vendor/bin/phpstan', '');
    }

    if ($config) {
      File::dump($this->dir . '/build/phpstan.neon', "includes:\n  - phpstan-baseline.neon\n");
    }

    // Assemble leaves an empty include when the project has no baseline.
    File::dump($this->dir . '/build/phpstan-baseline.neon', '');

    if ($linked) {
      File::dump($this->dir . '/phpstan-baseline.neon', self::PREVIOUS_BASELINE);
      symlink($this->dir . '/phpstan-baseline.neon', $this->dir . '/build/' . $extension_path . '/phpstan-baseline.neon');
    }

    chdir($this->dir);
  }

  /**
   * Build the PHPStan command that generates the baseline.
   */
  protected static function phpstanCommand(bool $windows, string $extension_path): string {
    $quote = $windows ? static fn(string $argument): string => '"' . $argument . '"' : self::shellQuote(...);

    return sprintf('cd %s && %s analyse --no-progress --generate-baseline=%s --allow-empty-baseline', $quote('build'), $windows ? 'vendor\bin\phpstan' : 'vendor/bin/phpstan', $quote($extension_path . '/phpstan-baseline.neon'));
  }

}
