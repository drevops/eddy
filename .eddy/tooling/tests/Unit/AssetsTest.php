<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tooling\Tests\Unit;

use function DrevOps\Eddy\Tooling\asset_files;
use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Checks the files that the tooling supplies to every project.
 */
#[CoversNothing]
final class AssetsTest extends UnitTestCase {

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

  #[DataProvider('dataProviderPhpunitCorePathsUseDocrootPrefix')]
  public function testPhpunitCorePathsUseDocrootPrefix(string $path): void {
    $content = File::read($path);

    // These configs are run from the build root, not the Drupal root, so the
    // docroot prefix in `bootstrap` applies to every other core-relative path.
    // Paths inside comments are included.
    preg_match('/bootstrap="([^"]+)"/', $content, $bootstrap);
    $bootstrap_path = $bootstrap[1] ?? '';

    $this->assertNotSame('', $bootstrap_path, sprintf('%s declares no bootstrap attribute.', basename($path)));

    $position = strpos($bootstrap_path, 'core/');
    $this->assertIsInt($position, sprintf('%s bootstraps outside core: %s', basename($path), $bootstrap_path));

    $prefix = substr($bootstrap_path, 0, $position);

    $unprefixed = [];

    foreach (explode("\n", $content) as $index => $line) {
      // Each reference is matched together with the path segments leading
      // into it, so the prefix can be compared by value. A lookbehind does
      // not work here: PCRE requires a fixed-length one, and the prefix is
      // derived.
      preg_match_all('/[A-Za-z0-9_.\/-]*\bcore\//', $line, $references);

      $offenders = array_filter($references[0], static fn(string $reference): bool => !str_starts_with($reference, $prefix));

      foreach ($offenders as $offender) {
        $unprefixed[] = sprintf('line %d: %s', $index + 1, $offender);
      }
    }

    $this->assertSame([], $unprefixed, sprintf('%s references core paths without the `%s` docroot prefix.', basename($path), $prefix));
  }

  public static function dataProviderPhpunitCorePathsUseDocrootPrefix(): \Iterator {
    $paths = glob(self::toolingDir() . '/assets/phpunit*.xml') ?: [];

    self::assertNotSame([], $paths, 'No PHPUnit configuration files found in the tooling assets.');

    foreach ($paths as $path) {
      yield basename($path) => ['path' => $path];
    }
  }

}
