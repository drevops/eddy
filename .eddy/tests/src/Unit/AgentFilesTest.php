<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function install_agents;
use function process;

/**
 * Tests the "Keep AI agent files" and "Commit agent skills" answers.
 *
 * 'remove_self' is always passed as FALSE, as in 'InstallProcessTest'.
 */
#[Group('p0')]
final class AgentFilesTest extends UnitTestCase {

  protected const array FILES = ['AGENTS.md', 'CLAUDE.md', '.claude/settings.json'];

  protected const array GITATTRIBUTES_LINES = ["\nAGENTS.md          export-ignore\n", "\nCLAUDE.md          export-ignore\n", "\n.claude            export-ignore\n"];

  public static function setUpBeforeClass(): void {
    self::envSet('SCRIPT_RUN_SKIP', '1');
    require_once self::installerPath();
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

  /**
   * Each rule allows 1 command of a wrapper with no arguments, so a prompt
   * injection cannot run an arbitrary Composer, Make or Drush command, or pass
   * an option such as 'make --eval', without a prompt.
   */
  public function testClaudeSettingsAllowOnlyWrapperCommands(): void {
    $settings = json_decode(File::read(self::rootDir() . '/.claude/settings.json'), TRUE);
    $this->assertIsArray($settings);
    $permissions = $settings['permissions'] ?? NULL;
    $this->assertIsArray($permissions);
    $allow = $permissions['allow'] ?? NULL;
    $this->assertIsArray($allow);
    $this->assertNotSame([], $allow);

    preg_match_all('/^  ([a-z][a-z-]*):$/m', File::read(self::rootDir() . '/.ahoy.yml'), $ahoy);
    preg_match_all('/^([a-z][a-z-]*):/m', File::read(self::rootDir() . '/Makefile'), $make);
    $commands = ['ahoy' => $ahoy[1], 'make' => $make[1]];

    foreach ($allow as $rule) {
      $this->assertIsString($rule);

      if (preg_match('/^Bash\((ahoy|make) ([a-z][a-z-]*)\)$/', $rule, $matches) !== 1) {
        $this->fail(sprintf('%s must allow exactly 1 command of a wrapper, with no wildcard for arguments.', $rule));
      }

      $this->assertContains($matches[2], $commands[$matches[1]], sprintf('%s must name a command of the wrapper.', $rule));
      $this->assertNotSame('drush', $matches[2], 'Drush runs any PHP through php:eval, so it must prompt.');
    }
  }

  /**
   * The tooling's skill copies hold their own '.gitignore', so only the
   * project's own skills reach git when the rule is kept.
   */
  #[DataProvider('dataProviderCommitSkills')]
  public function testCommitSkills(bool $remove_agents, bool $commit_skills, bool $expected): void {
    process('My Extension', 'my_extension', 'module', ['11'], ['ahoy'], [], FALSE, FALSE, remove_agents: $remove_agents, commit_skills: $commit_skills);

    $gitignore = File::read(self::$sut . '/.gitignore');

    $this->assertSame($expected, str_contains($gitignore, "\n!.claude/skills/\n"), 'The rule that lets git track .claude/skills presence mismatch.');
    $this->assertStringContainsString("\n.claude/*\n!.claude/settings.json\n", $gitignore, 'The rules that keep local Claude Code files out of git stay.');
    $this->assertStringNotContainsString('#;', $gitignore, '.gitignore keeps a marker line.');
    $this->assertStringNotContainsString("\n\n\n", $gitignore, '.gitignore holds a double blank line.');
    $this->assertStringEndsWith("\n", $gitignore);
    $this->assertStringEndsNotWith("\n\n", $gitignore, '.gitignore ends with a blank line.');
  }

  public static function dataProviderCommitSkills(): \Iterator {
    yield 'ignored' => [FALSE, FALSE, FALSE];
    yield 'committed' => [FALSE, TRUE, TRUE];
    yield 'committed, without agent files' => [TRUE, TRUE, FALSE];
    yield 'ignored, without agent files' => [TRUE, FALSE, FALSE];
  }

  public function testKeep(): void {
    $this->assertSame('Kept the agent files', install_agents(['remove_agents' => FALSE]));

    foreach (self::FILES as $file) {
      $this->assertFileExists(self::$sut . '/' . $file);
    }
  }

}
