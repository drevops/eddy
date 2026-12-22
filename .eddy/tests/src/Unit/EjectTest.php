<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
#[Group('p0')]
final class EjectTest extends UnitTestCase {

  /**
   * The project directory of the current test.
   */
  protected string $dir;

  public function testEjectListsFiles(): void {
    $this->createProject('module');
    $this->mockQuit(0);

    $output = $this->runCommand('eddy-eject', 0, ['eddy-eject']);

    $this->assertStringContainsString('[INFO] Usage: vendor/bin/eddy-eject <file> [<file> ...]', $output);
    $this->assertMatchesRegularExpression('/\[INFO\] Files of the tooling: .*composer\.dev\.json.*phpcs\.xml.*\./', $output);
  }

  #[DataProvider('dataProviderEject')]
  public function testEject(string $type, string $file, string $expected_line, string $unexpected_line): void {
    $this->createProject($type);

    $output = $this->runCommand('eddy-eject', NULL, ['eddy-eject', $file]);

    $this->assertSame(implode("\n", [
      '[TASK] Ejecting ' . $file . '.',
      '[ OK ] Ejected ' . $file . '. Commit the files, then run assemble to use them in the build.',
    ]) . "\n", $output);

    $content = File::read($this->dir . '/' . $file);
    $this->assertStringContainsString($expected_line, $content);
    $this->assertStringNotContainsString($unexpected_line, $content);
    $this->assertStringNotContainsString('#;', $content, 'The copy holds no marker lines.');
  }

  public static function dataProviderEject(): \Iterator {
    yield 'module' => ['module', 'phpcs.xml', '<file>web/modules/custom</file>', '<file>web/themes/custom</file>'];
    yield 'theme' => ['theme', 'phpcs.xml', '<file>web/themes/custom</file>', '<file>web/modules/custom</file>'];
    yield 'machine name' => ['module', 'phpunit.xml', '<file>web/modules/custom/force_crystal/rector.php</file>', 'your_extension'];
    yield 'npm manifest' => ['theme', 'package.json', '"name": "@drupal/force_crystal"', 'web/modules/custom'];
    yield 'dev manifest' => ['module', 'composer.dev.json', '"drupal/coder"', 'drevops/eddy-tooling'];
  }

  #[DataProvider('dataProviderEjectPhpVersion')]
  public function testEjectPhpVersion(?string $php_requirement, string $expected_test_version, string $expected_php_set): void {
    $this->createProject('module');

    if ($php_requirement !== NULL) {
      File::dump($this->dir . '/composer.json', json_encode(['name' => 'drupal/force_crystal', 'require' => ['php' => $php_requirement]], JSON_THROW_ON_ERROR));
    }

    $this->runCommand('eddy-eject', NULL, ['eddy-eject', 'phpcs.xml', 'rector.php']);

    $this->assertStringContainsString('<config name="testVersion" value="' . $expected_test_version . '"/>', File::read($this->dir . '/phpcs.xml'));
    $this->assertStringContainsString('->withPhpSets(' . $expected_php_set . ': TRUE)', File::read($this->dir . '/rector.php'));
  }

  public static function dataProviderEjectPhpVersion(): \Iterator {
    yield 'no composer.json' => [NULL, '8.3', 'php83'];
    yield 'PHP 8.4 requirement' => ['>=8.4', '8.4', 'php84'];
  }

  public function testEjectSeveralFiles(): void {
    $this->createProject('module');

    $output = $this->runCommand('eddy-eject', NULL, ['eddy-eject', 'phpcs.xml', 'rector.php', 'phpcs.xml']);

    $this->assertStringContainsString('[ OK ] Ejected phpcs.xml, rector.php.', $output);
    $this->assertFileExists($this->dir . '/phpcs.xml');
    $this->assertFileExists($this->dir . '/rector.php');
  }

  public function testEjectFailsForUnknownFile(): void {
    $this->createProject('module');
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-eject', 1, ['eddy-eject', 'phpcs.xml', 'phpcs.xmll']);

    $this->assertMatchesRegularExpression('/\[FAIL\] The tooling does not ship phpcs\.xmll\. Files of the tooling: .*\./', $output);
    $this->assertFileDoesNotExist($this->dir . '/phpcs.xml', 'A failed eject writes no file.');
  }

  public function testEjectFailsForExistingFile(): void {
    $this->createProject('module');
    File::dump($this->dir . '/rector.php', 'custom');
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-eject', 1, ['eddy-eject', 'phpcs.xml', 'rector.php']);

    $this->assertStringContainsString('[FAIL] The project already has rector.php. Remove it to eject the tooling copy.', $output);
    $this->assertSame('custom', File::read($this->dir . '/rector.php'));
    $this->assertFileDoesNotExist($this->dir . '/phpcs.xml', 'A failed eject writes no file.');
  }

  /**
   * Create a project with an extension of a type and change into it.
   */
  protected function createProject(string $type): void {
    $this->dir = self::$tmp . '/eject_' . uniqid();
    File::dump($this->dir . '/force_crystal.info.yml', "name: Force Crystal\ntype: " . $type . "\ncore_version_requirement: ^11\n");

    chdir($this->dir);
  }

}
