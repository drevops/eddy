<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use function DrevOps\Eddy\Tooling\asset_files;
use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the files that the tooling ships against the template.
 *
 * The tooling's assets are the only copy of each tool's configuration, the
 * dev dependencies and the npm manifest with its lock file.
 */
#[CoversNothing]
#[Group('p0')]
final class ToolingDefaultsTest extends UnitTestCase {

  public function testTemplateHoldsNoToolingFile(): void {
    $in_template = array_values(array_filter(asset_files(self::toolingDir() . '/assets'), static fn(string $file): bool => File::exists(self::rootDir() . '/' . $file)));

    $this->assertSame([], $in_template, 'The template holds a file that the tooling ships. Keep it in .eddy/tooling/assets/ only.');
  }

  public function testAssetsUseExtensionTokensOnly(): void {
    foreach (asset_files(self::toolingDir() . '/assets') as $file) {
      $content = File::read(self::toolingDir() . '/assets/' . $file);
      preg_match_all('/#;([<>]) ([A-Z0-9_]+)/', $content, $matches, PREG_SET_ORDER);
      $open = [];

      foreach ($matches as [, $direction, $token]) {
        $this->assertContains($token, ['EXTENSION_MODULE', 'EXTENSION_THEME'], sprintf('%s holds a %s block, which render_tool_config() never strips.', $file, $token));

        if ($direction === '<') {
          $this->assertArrayNotHasKey($token, $open, sprintf('%s opens a %s block inside another.', $file, $token));
          $open[$token] = TRUE;

          continue;
        }

        $this->assertArrayHasKey($token, $open, sprintf('%s closes a %s block that is not open.', $file, $token));
        unset($open[$token]);
      }

      $this->assertSame([], $open, sprintf('%s leaves a block open.', $file));
    }
  }

  public function testCspellConfigReadsProjectWords(): void {
    $config = json_decode(File::read(self::toolingDir() . '/assets/.cspell.json'), TRUE);
    $this->assertIsArray($config);

    $definitions = $config['dictionaryDefinitions'] ?? NULL;
    $dictionaries = $config['dictionaries'] ?? NULL;
    $this->assertIsArray($definitions);
    $this->assertIsArray($dictionaries);

    $this->assertArrayNotHasKey('words', $config, 'The project words belong in .cspell-project-words.txt.');
    $this->assertContains(['name' => 'project-words', 'path' => './.cspell-project-words.txt', 'addWords' => TRUE], $definitions);
    $this->assertContains('project-words', $dictionaries);
  }

  public function testCspellProjectWordsAreNormalized(): void {
    $content = File::read(self::toolingDir() . '/assets/.cspell-project-words.txt');
    $words = explode("\n", rtrim($content, "\n"));
    $normalized = array_values(array_unique(array_map(strtolower(...), $words)));
    sort($normalized, SORT_STRING);

    $this->assertNotContains('', $words, 'The word list holds a blank line.');
    $this->assertSame($normalized, $words, 'The word list is not lowercase, unique and in byte order.');
    $this->assertStringEndsWith("\n", $content);
  }

}
