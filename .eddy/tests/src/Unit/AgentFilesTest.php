<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function install_agents;
use function process;

/**
 * Tests the "Keep AI agent files" answer of 'install.php'.
 *
 * 'remove_self' is always passed as FALSE, as in 'InstallProcessTest'.
 */
#[Group('p0')]
final class AgentFilesTest extends UnitTestCase {

  protected const array FILES = ['AGENTS.md', 'CLAUDE.md', '.claude/settings.json'];

  protected const array GITATTRIBUTES_LINES = ["\nAGENTS.md          export-ignore\n", "\nCLAUDE.md          export-ignore\n", "\n.claude            export-ignore\n"];

  public static function setUpBeforeClass(): void {
    self::envSet('SCRIPT_RUN_SKIP', '1');
    require_once self::rootDir() . '/install.php';
    parent::setUpBeforeClass();
  }

  protected function setUp(): void {
    parent::setUp();
    self::locationsCopy(self::rootDir(), self::$sut, [], [
      '.idea',
      '.logs',
      '.phpunit.cache',
      '.artifacts',
      'build',
      '.eddy',
      '.claude',
    ]);
    File::copy(self::rootDir() . '/.claude/settings.json', self::$sut . '/.claude/settings.json');
    chdir(self::$sut);
  }

  /**
   * @param array<int, string> $command_wrapper
   *   The command wrappers.
   */
  #[DataProvider('dataProviderOptOut')]
  public function testOptOut(bool $remove, array $command_wrapper): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], $command_wrapper, [], FALSE, FALSE, remove_agents: $remove);

    foreach (self::FILES as $file) {
      $this->assertSame(!$remove, File::exists(self::$sut . '/' . $file), $file . ' presence mismatch.');
    }

    $this->assertSame(!$remove, File::exists(self::$sut . '/.claude'), 'The .claude directory presence mismatch.');

    $gitattributes = File::read(self::$sut . '/.gitattributes');

    foreach (self::GITATTRIBUTES_LINES as $line) {
      $this->assertSame(!$remove, str_contains($gitattributes, $line), 'Drupal.org packages leave the agent files out: ' . trim($line));
    }

    $this->assertStringNotContainsString('#;', $gitattributes, '.gitattributes keeps a marker line.');
    $this->assertStringNotContainsString("\n\n\n", $gitattributes, '.gitattributes holds a double blank line.');
    $this->assertStringStartsNotWith("\n", $gitattributes, '.gitattributes starts with a blank line.');

    $releasing = File::read(self::$sut . '/RELEASING.md');
    $this->assertSame(!$remove, str_contains($releasing, 'update the Drupal.org project page'), 'The release step that refreshes the project page through the agent presence mismatch.');
    $this->assertStringNotContainsString('#;', $releasing, 'RELEASING.md keeps a marker line.');

    if (!$remove) {
      $agents = File::read(self::$sut . '/AGENTS.md');
      $this->assertStringContainsString('My Extension (`my_extension`) is a Drupal module.', $agents, 'AGENTS.md is rendered for the extension.');
      $this->assertStringNotContainsString('#;', $agents, 'AGENTS.md keeps a marker line.');
    }
  }

  public static function dataProviderOptOut(): \Iterator {
    yield 'kept, Ahoy' => [FALSE, ['ahoy']];
    yield 'kept, no wrapper' => [FALSE, []];
    yield 'removed, Ahoy' => [TRUE, ['ahoy']];
    yield 'removed, both wrappers' => [TRUE, ['ahoy', 'makefile']];
    yield 'removed, no wrapper' => [TRUE, []];
  }

  public function testOptOutKeepsProjectClaudeFiles(): void {
    File::dump(self::$sut . '/.claude/settings.local.json', '{}');
    File::dump(self::$sut . '/.claude/skills/project-skill/SKILL.md', 'skill');

    $this->assertSame('No agent files', install_agents(['remove_agents' => TRUE]));

    $this->assertFileDoesNotExist(self::$sut . '/.claude/settings.json');
    $this->assertFileExists(self::$sut . '/.claude/settings.local.json');
    $this->assertFileExists(self::$sut . '/.claude/skills/project-skill/SKILL.md');
  }

  public function testKeep(): void {
    $this->assertSame('Kept the agent files', install_agents(['remove_agents' => FALSE]));

    foreach (self::FILES as $file) {
      $this->assertFileExists(self::$sut . '/' . $file);
    }
  }

}
