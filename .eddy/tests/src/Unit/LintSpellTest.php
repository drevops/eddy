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

  /**
   * @param array<int, string> $expected_words
   *   Words that the written configuration holds.
   */
  #[DataProvider('dataProviderLintSpellWithToolingConfig')]
  public function testLintSpellWithToolingConfig(bool $config, ?string $words, string $expected_note, array $expected_words, array $expected_files): void {
    $this->createProject($config, TRUE, FALSE);

    if ($words !== NULL) {
      File::dump($this->dir . '/.cspell-project-words.txt', $words);
    }

    $this->mockPassthru(['cmd' => self::cspellCommand(FALSE, TRUE), 'output' => "CSpell: Files checked: 12, Issues found: 0 in 0 files.\n"]);

    $output = $this->runCommand('eddy-lint-spell');

    $this->assertSame(implode("\n", [
      '[TASK] Checking spelling.',
      '       ' . $expected_note,
      'CSpell: Files checked: 12, Issues found: 0 in 0 files.',
      '[ OK ] Spelling checked.',
    ]) . "\n", $output);

    $written = json_decode(File::read($this->dir . '/build/.cspell.json'), TRUE);
    $this->assertIsArray($written);
    $this->assertSame($expected_files, $written['files'] ?? NULL, 'The configuration comes from the project when it has one.');

    foreach ($expected_words as $word) {
      $this->assertContains($word, (array) ($written['words'] ?? []), 'The configuration holds the words of the words file.');
    }

    $this->assertNotContains('project-words', (array) ($written['dictionaries'] ?? []));
  }

  public static function dataProviderLintSpellWithToolingConfig(): \Iterator {
    $project_words = "# Words of the extension.\nforcecrystal\n\nkyber\n";
    $tooling_files = ['**'];

    yield 'project words file' => [FALSE, $project_words, 'Used the tooling copy of .cspell.json.', ['forcecrystal', 'kyber'], $tooling_files];
    yield 'no project file' => [FALSE, NULL, 'Used the tooling copy of .cspell.json, .cspell-project-words.txt.', ['ahoy', 'alexskrypnyk'], $tooling_files];
    yield 'project configuration' => [TRUE, NULL, 'Used the tooling copy of .cspell-project-words.txt.', ['ahoy', 'alexskrypnyk'], ['src/**']];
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
      '[FAIL] The build does not install CSpell. Run assemble again.',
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
   * @param bool $words
   *   Whether the project has '.cspell-project-words.txt'.
   */
  protected function createProject(bool $config = TRUE, bool $cspell = TRUE, bool $words = TRUE): void {
    $this->dir = self::$tmp . '/lint_spell_' . uniqid();
    File::mkdir($this->dir . '/build');

    if ($config) {
      File::dump($this->dir . '/.cspell.json', '{"files": ["src/**"]}');
    }

    if ($words) {
      File::dump($this->dir . '/.cspell-project-words.txt', "forcecrystal\n");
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
