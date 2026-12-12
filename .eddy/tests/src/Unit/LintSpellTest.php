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

  #[DataProvider('dataProviderLintSpell')]
  public function testLintSpell(bool $windows): void {
    $this->createProject();
    $this->mockWindows($windows);
    $this->mockPassthru(['cmd' => self::cspellCommand($windows), 'output' => "CSpell: Files checked: 12, Issues found: 0 in 0 files.\n"]);

    $output = $this->runCommand('eddy-lint-spell');

    $this->assertSame(implode("\n", [
      '[TASK] Checking spelling.',
      'CSpell: Files checked: 12, Issues found: 0 in 0 files.',
      '[ OK ] Spelling checked.',
    ]) . "\n", $output);
  }

  public static function dataProviderLintSpell(): \Iterator {
    yield 'POSIX' => [FALSE];
    yield 'Windows' => [TRUE];
  }

  public function testLintSpellFailsOnIssues(): void {
    $this->createProject();
    $this->mockPassthru(['cmd' => self::cspellCommand(FALSE), 'output' => "README.md:3:5 - Unknown word (qwzzxk)\n", 'result_code' => 1]);
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-lint-spell', 1);

    $this->assertStringEndsWith("README.md:3:5 - Unknown word (qwzzxk)\n[FAIL] CSpell found spelling issues.\n", $output);
  }

  #[DataProvider('dataProviderLintSpellFailsBeforeCspell')]
  public function testLintSpellFailsBeforeCspell(bool $config, bool $cspell, string $expected): void {
    $this->createProject($config, $cspell);
    $this->mockPassthruNever();
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-lint-spell', 1);

    $this->assertSame('[TASK] Checking spelling.' . "\n" . $expected . "\n", $output);
  }

  public static function dataProviderLintSpellFailsBeforeCspell(): \Iterator {
    $no_config = '[FAIL] The project has no .cspell.json. Add it to the project root, then run this command again.';
    $no_cspell = '[FAIL] The build does not install CSpell. Add "cspell" to "extra.eddy.tools" in composer.dev.json when it lists the tools, remove .skip_npm_build when the project has it, then run assemble again.';

    yield 'no .cspell.json' => [FALSE, TRUE, $no_config];
    yield 'no .cspell.json and no CSpell' => [FALSE, FALSE, $no_config];
    yield 'no CSpell' => [TRUE, FALSE, $no_cspell];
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
    $dir = self::$tmp . '/lint_spell_' . uniqid();
    File::mkdir($dir . '/build');

    if ($config) {
      File::dump($dir . '/.cspell.json', '{"files": ["**"]}');
    }

    if ($cspell) {
      File::dump($dir . '/build/node_modules/cspell/bin.mjs', '');
    }

    chdir($dir);
  }

  /**
   * Build the CSpell command.
   */
  protected static function cspellCommand(bool $windows): string {
    $quote = $windows ? static fn(string $argument): string => '"' . $argument . '"' : self::shellQuote(...);

    return 'node ' . $quote('build/node_modules/cspell/bin.mjs') . ' --no-progress';
  }

}
