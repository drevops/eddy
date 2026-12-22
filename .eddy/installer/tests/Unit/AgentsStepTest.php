<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Installer\InstallSettings;
use DrevOps\Eddy\Installer\Step\AgentsStep;

/**
 * Tests the step that keeps or removes the agent files.
 */
final class AgentsStepTest extends UnitTestCase {

  protected const array FILES = ['AGENTS.md', 'CLAUDE.md', '.claude/settings.json'];

  protected function setUp(): void {
    parent::setUp();

    foreach (self::FILES as $file) {
      File::copy(self::rootDir() . '/' . $file, self::$sut . '/' . $file);
    }

    chdir(self::$sut);
  }

  public function testKeep(): void {
    $this->assertSame('Kept the agent files', (new AgentsStep())->run(self::settings(FALSE)));

    foreach (self::FILES as $file) {
      $this->assertFileExists(self::$sut . '/' . $file);
    }
  }

  public function testRemove(): void {
    $this->assertSame('No agent files', (new AgentsStep())->run(self::settings(TRUE)));

    foreach ([...self::FILES, '.claude'] as $file) {
      $this->assertFalse(File::exists(self::$sut . '/' . $file), $file . ' must go.');
    }
  }

  public function testRemoveKeepsProjectClaudeFiles(): void {
    File::dump(self::$sut . '/.claude/settings.local.json', '{}');
    File::dump(self::$sut . '/.claude/skills/project-skill/SKILL.md', 'skill');

    $this->assertSame('No agent files', (new AgentsStep())->run(self::settings(TRUE)));

    $this->assertFileDoesNotExist(self::$sut . '/.claude/settings.json');
    $this->assertFileExists(self::$sut . '/.claude/settings.local.json');
    $this->assertFileExists(self::$sut . '/.claude/skills/project-skill/SKILL.md');
  }

  protected static function settings(bool $remove): InstallSettings {
    return new InstallSettings('My Extension', 'my_extension', 'module', ['11'], [], [], FALSE, FALSE, removeAgents: $remove);
  }

}
