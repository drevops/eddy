<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
#[Group('p0')]
final class LintSpellTest extends UnitTestCase {

  /**
   * The project directory of the current test.
   */
  protected string $dir;

  #[DataProvider('dataProviderLintSpell')]
  public function testLintSpell(bool $windows): void {
    $this->createProject();
    $this->mockWindows($windows);
    $this->mockPassthru(['cmd' => self::cspellCommand($windows, FALSE), 'output' => "CSpell: Files checked: 12, Issues found: 0 in 0 files.\n"]);

    $output = $this->runCommand('eddy-lint-spell');

    $this->assertSame(implode("\n", [
      '[TASK] Checking spelling.',
      'CSpell: Files checked: 12, Issues found: 0 in 0 files.',
      '[ OK ] Spelling checked.',
    ]) . "\n", $output);
    $this->assertFileDoesNotExist($this->dir . '/build/.cspell.json', 'The project configuration needs no copy in the build.');
  }

  public static function dataProviderLintSpell(): \Iterator {
    yield 'POSIX' => [FALSE];
    yield 'Windows' => [TRUE];
  }

  #[DataProvider('dataProviderLintSpellWithToolingConfig')]
  public function testLintSpellWithToolingConfig(?string $words, array $expected_words): void {
    $this->createProject(FALSE);

    if ($words !== NULL) {
      File::dump($this->dir . '/.cspell-project-words.txt', $words);
    }

    $this->mockPassthru(['cmd' => self::cspellCommand(FALSE, TRUE), 'output' => "CSpell: Files checked: 12, Issues found: 0 in 0 files.\n"]);

    $output = $this->runCommand('eddy-lint-spell');

    $this->assertSame(implode("\n", [
      '[TASK] Checking spelling.',
      '       Used the tooling copy of .cspell.json.',
      'CSpell: Files checked: 12, Issues found: 0 in 0 files.',
      '[ OK ] Spelling checked.',
    ]) . "\n", $output);

    $config = json_decode(File::read($this->dir . '/build/.cspell.json'), TRUE);
    $this->assertIsArray($config);
    $this->assertSame($expected_words, $config['words'] ?? [], 'The configuration holds the words of the words file.');
    $this->assertArrayNotHasKey('dictionaryDefinitions', $config, 'The configuration reads no dictionary file.');
    $this->assertNotContains('project-words', (array) ($config['dictionaries'] ?? []));
  }

  public static function dataProviderLintSpellWithToolingConfig(): \Iterator {
    yield 'no words file' => [NULL, []];
    yield 'words file' => ["# Words of the extension.\nforcecrystal\n\nkyber\n", ['forcecrystal', 'kyber']];
  }

  public function testLintSpellFailsOnIssues(): void {
    $this->createProject();
    $this->mockPassthru(['cmd' => self::cspellCommand(FALSE, FALSE), 'output' => "README.md:3:5 - Unknown word (qwzzxk)\n", 'result_code' => 1]);
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-lint-spell', 1);

    $this->assertStringEndsWith("README.md:3:5 - Unknown word (qwzzxk)\n[FAIL] CSpell found spelling issues.\n", $output);
  }

  #[DataProvider('dataProviderLintSpellFailsWithoutCspell')]
  public function testLintSpellFailsWithoutCspell(bool $config): void {
    $this->createProject($config, FALSE);
    $this->mockPassthruNever();
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-lint-spell', 1);

    $this->assertSame(implode("\n", [
      '[TASK] Checking spelling.',
      '[FAIL] The build does not install CSpell. Add "cspell" to "extra.eddy.tools" in composer.dev.json when it lists the tools, then run assemble again.',
    ]) . "\n", $output);
  }

  public static function dataProviderLintSpellFailsWithoutCspell(): \Iterator {
    yield 'project configuration' => [TRUE];
    yield 'tooling configuration' => [FALSE];
  }

  public function testLintSpellSkipsWithSkipNpmBuild(): void {
    $this->createProject(TRUE, FALSE);
    File::dump($this->dir . '/.skip_npm_build', '');
    $this->mockPassthruNever();
    $this->mockQuit(0);

    $output = $this->runCommand('eddy-lint-spell', 0);

    $this->assertSame(implode("\n", [
      '[TASK] Checking spelling.',
      '[ OK ] Skipped, as .skip_npm_build skips the npm install that CSpell comes from.',
    ]) . "\n", $output);
  }

  /**
   * Create a project with an assembled build and change into it.
   *
   * @param bool $config
   *   Whether the project has '.cspell.json'.
   * @param bool $cspell
   *   Whether the build installs CSpell.
   */
  protected function createProject(bool $config = TRUE, bool $cspell = TRUE): void {
    $this->dir = self::$tmp . '/lint_spell_' . uniqid();
    File::mkdir($this->dir . '/build');

    if ($config) {
      File::dump($this->dir . '/.cspell.json', '{"files": ["**"]}');
    }

    if ($cspell) {
      File::dump($this->dir . '/build/node_modules/cspell/bin.mjs', '');
    }

    chdir($this->dir);
  }

  /**
   * Build the CSpell command.
   *
   * @param bool $windows
   *   Whether the command runs on Windows.
   * @param bool $tooling_config
   *   Whether the command uses the tooling's configuration.
   */
  protected static function cspellCommand(bool $windows, bool $tooling_config): string {
    $quote = $windows ? static fn(string $argument): string => '"' . $argument . '"' : self::shellQuote(...);
    $command = 'node ' . $quote('build/node_modules/cspell/bin.mjs') . ' --no-progress';

    return $tooling_config ? $command . ' --config ' . $quote('build/.cspell.json') . ' --root .' : $command;
  }

}
