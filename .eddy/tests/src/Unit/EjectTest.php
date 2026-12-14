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
    $this->assertMatchesRegularExpression('/\[INFO\] Files of the tooling: .*composer\.dev\.json.*phpcs\.xml.*, \.claude\/skills\/create-drupalorg-project-page, \.claude\/skills\/update-consumer-eddy\./', $output);
  }

  /**
   * @param array<string, string> $files
   *   Files of the project's copy before the eject, keyed by path in the skill.
   * @param array<string, string> $expected_files
   *   The expected content of files of the copy, keyed by path in the skill.
   */
  #[DataProvider('dataProviderEjectSkill')]
  public function testEjectSkill(string $argument, array $files, array $expected_files): void {
    $this->createProject('module');
    $skill = '.claude/skills/create-drupalorg-project-page';

    foreach ($files as $path => $content) {
      File::dump($this->dir . '/' . $skill . '/' . $path, $content);
    }

    $output = $this->runCommand('eddy-eject', NULL, ['eddy-eject', $argument]);

    $this->assertSame(implode("\n", [
      '[TASK] Ejecting ' . $skill . '.',
      '[ OK ] Ejected ' . $skill . '. The tooling no longer replaces the copies.',
    ]) . "\n", $output);

    $this->assertFileDoesNotExist($this->dir . '/' . $skill . '/.gitignore', 'The copy holds no record of the tooling.');

    foreach ($expected_files as $path => $content) {
      $this->assertSame($content, File::read($this->dir . '/' . $skill . '/' . $path), $path);
    }
  }

  public static function dataProviderEjectSkill(): \Iterator {
    $tooling = self::toolingDir() . '/skills/create-drupalorg-project-page';
    $record = "# drevops/eddy-tooling installed this skill and replaces it on every install.\n# sha256:" . str_repeat('a', 64) . "\n*\n";

    yield 'no copy' => ['.claude/skills/create-drupalorg-project-page', [], [
      'SKILL.md' => File::read($tooling . '/SKILL.md'),
      'references/template-project.html' => File::read($tooling . '/references/template-project.html'),
    ]];
    yield 'trailing slash' => ['.claude/skills/create-drupalorg-project-page/', [], ['SKILL.md' => File::read($tooling . '/SKILL.md')]];
    yield 'tooling copy' => ['.claude/skills/create-drupalorg-project-page', ['SKILL.md' => "copy\n", '.gitignore' => $record], ['SKILL.md' => "copy\n"]];
  }

  public function testEjectSkillWithFile(): void {
    $this->createProject('module');

    $output = $this->runCommand('eddy-eject', NULL, ['eddy-eject', 'phpcs.xml', '.claude/skills/update-consumer-eddy']);

    $this->assertStringContainsString('[ OK ] Ejected phpcs.xml, .claude/skills/update-consumer-eddy. Commit the files, then run assemble to use them in the build.', $output);
    $this->assertFileExists($this->dir . '/phpcs.xml');
    $this->assertFileExists($this->dir . '/.claude/skills/update-consumer-eddy/SKILL.md');
  }

  /**
   * @param array<string, string> $files
   *   Files of the project's copy, keyed by path in the skill.
   */
  #[DataProvider('dataProviderEjectSkillFailsForProjectCopy')]
  public function testEjectSkillFailsForProjectCopy(array $files): void {
    $this->createProject('module');
    $skill = '.claude/skills/update-consumer-eddy';

    foreach ($files as $path => $content) {
      File::dump($this->dir . '/' . $skill . '/' . $path, $content);
    }

    $this->mockQuit(1);

    $output = $this->runCommand('eddy-eject', 1, ['eddy-eject', $skill]);

    $this->assertStringContainsString('[FAIL] The project already has ' . $skill . '. Remove it to eject the tooling copy.', $output);
    $this->assertSame("mine\n", File::read($this->dir . '/' . $skill . '/SKILL.md'));
  }

  public static function dataProviderEjectSkillFailsForProjectCopy(): \Iterator {
    yield 'no record' => [['SKILL.md' => "mine\n"]];
    yield 'record without checksum' => [['SKILL.md' => "mine\n", '.gitignore' => "*\n"]];
  }

  public function testEjectSkillRecordRemovalFailure(): void {
    $this->createProject('module');
    $skill = '.claude/skills/update-consumer-eddy';
    File::dump($this->dir . '/' . $skill . '/SKILL.md', "copy\n");
    File::dump($this->dir . '/' . $skill . '/.gitignore', '# sha256:' . str_repeat('b', 64) . "\n*\n");

    $this->mockFunction('unlink', static fn(string $path): bool => FALSE);
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-eject', 1, ['eddy-eject', $skill]);

    $this->assertStringContainsString('[FAIL] Unable to remove ' . $skill . '/.gitignore.', $output);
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
