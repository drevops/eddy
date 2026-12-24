<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Installer\Options\DrupalVersions;
use DrevOps\Eddy\Installer\Step\DevcontainerStep;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests the image that the dev container of a project names.
 */
final class DevcontainerStepTest extends UnitTestCase {

  protected function setUp(): void {
    parent::setUp();
    chdir(self::$sut);
  }

  public function testImagePatternMatchesTemplate(): void {
    $this->assertMatchesRegularExpression(DevcontainerStep::IMAGE_PATTERN, File::read(self::rootDir() . '/.devcontainer/devcontainer.json'));
  }

  /**
   * @param array<int, string> $majors
   */
  #[DataProvider('dataProviderReplaceImage')]
  public function testReplaceImage(string $template, array $majors, string $expected): void {
    $file = self::$sut . '/.devcontainer/devcontainer.json';
    File::dump($file, '{' . "\n" . '  "image": "' . $template . '"' . "\n" . '}' . "\n");

    DevcontainerStep::replaceImage($majors);

    $this->assertSame('{' . "\n" . '  "image": "' . $expected . '"' . "\n" . '}' . "\n", File::read($file));
  }

  public static function dataProviderReplaceImage(): \Iterator {
    $digest = '@sha256:' . str_repeat('a1', 32);

    yield 'Drupal 11 and 12' => ['ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0', ['11', '12'], 'ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0'];
    yield 'Drupal 12' => ['ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0', ['12'], 'ghcr.io/drevops/eddy-devcontainer-php8.5:5.3.0'];
    yield 'pre-release' => ['ghcr.io/drevops/eddy-devcontainer-php8.3:5.4.0-rc.1', ['11', '12'], 'ghcr.io/drevops/eddy-devcontainer-php8.3:5.4.0-rc.1'];
    yield 'pinned digest' => ['ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0' . $digest, ['12'], 'ghcr.io/drevops/eddy-devcontainer-php8.5:5.3.0'];
    yield 'pinned digest, Drupal 11' => ['ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0' . $digest, ['11'], 'ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0' . $digest];
  }

  public function testReplaceImageWithoutDevcontainer(): void {
    DevcontainerStep::replaceImage(['11']);

    $this->assertFileDoesNotExist(self::$sut . '/.devcontainer/devcontainer.json');
  }

  /**
   * @param array<int, string> $majors
   */
  #[DataProvider('dataProviderImageName')]
  public function testImageName(array $majors, string $tag, string $expected): void {
    $this->assertSame($expected, DrupalVersions::devcontainerImage($majors, $tag));
  }

  public static function dataProviderImageName(): \Iterator {
    yield 'Drupal 11 and 12' => [['11', '12'], '5.3.0', 'ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0'];
    yield 'Drupal 12' => [['12'], '5.3.0-rc.1', 'ghcr.io/drevops/eddy-devcontainer-php8.5:5.3.0-rc.1'];
    yield 'majors in any order' => [['12', '11'], '5.3.0', 'ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0'];
  }

}
