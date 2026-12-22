<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use function DrevOps\Eddy\Tooling\asset_files;
use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Tests\Traits\InstallerTrait;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks what the tooling ships against the template and its projects.
 *
 * The tooling's assets are the only copy of each tool's configuration, the
 * dev dependencies and the npm manifest with its lock file.
 */
#[CoversNothing]
#[Group('p0')]
final class ToolingDefaultsTest extends UnitTestCase {

  use InstallerTrait;

  public function testTemplateHoldsNoToolingFile(): void {
    $in_template = array_values(array_filter(asset_files(self::toolingDir() . '/assets'), static fn(string $file): bool => File::exists(self::rootDir() . '/' . $file)));

    $this->assertSame([], $in_template, 'The template holds a file that the tooling ships. Keep it in .eddy/tooling/assets/ only.');
  }

  /**
   * The tooling builds the highest major that the installer selects.
   *
   * The tooling caps the default build at its newest stable major, so a
   * project installed with the default answers builds the major it targets.
   */
  public function testProjectTargetsStableMajor(): void {
    $this->installProject();

    preg_match('/^core_version_requirement: (.+)$/m', File::read(self::$sut . '/my_extension.info.yml'), $matches);
    preg_match_all('/\^(\d+)/', $matches[1] ?? '', $majors);

    $this->assertNotSame([], $majors[1], 'The project targets no Drupal major.');
    $this->assertSame(max(0, ...array_map(intval(...), $majors[1])), constant('DrevOps\Eddy\Tooling\DRUPAL_STABLE_MAJOR'));
  }

  /**
   * A project keeps every file that it ejects from the tooling out of releases.
   */
  public function testProjectExcludesEjectedFiles(): void {
    $this->installProject();

    $note = "# Files that a new project doesn't have, such as a tool configuration that\n";
    $gitattributes = File::read(self::$sut . '/.gitattributes');
    $this->assertStringContainsString($note, $gitattributes);

    preg_match_all('/^(\S+) +export-ignore$/m', explode($note, $gitattributes)[1] ?? '', $matches);
    $actual = $matches[1];
    $assets = array_map(basename(...), File::scandir(self::toolingDir() . '/assets'));
    $expected = [...$assets, '.skip_npm_build', 'THREAT-MODEL.md', 'patches', 'phpstan-baseline.neon'];
    sort($expected);
    sort($actual);

    $this->assertSame($expected, $actual, 'The entries under the note cover every file of the tooling and the files a project adds.');
  }

  /**
   * Install a project with the default answers into the SUT.
   */
  protected function installProject(): void {
    self::locationsCopy(self::rootDir(), self::$sut, [], ['.idea', '.logs', '.phpunit.cache', '.artifacts', 'build', '.eddy']);
    $this->installerRun(['INSTALL_NAME' => 'My Extension']);
    $this->assertProcessSuccessful();
  }

}
