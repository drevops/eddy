<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tooling\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

/**
 * Tests what Composer installs from the package.
 */
#[CoversNothing]
final class PackageTest extends UnitTestCase {

  #[DataProvider('dataProviderToolingCommandExists')]
  public function testToolingCommandExists(string $name): void {
    $this->assertFileExists(self::toolingDir() . '/' . $name, sprintf('composer.json declares the bin `%s`, which does not exist.', $name));
  }

  public static function dataProviderToolingCommandExists(): \Iterator {
    yield from self::toolingCommands();
  }

  #[DataProvider('dataProviderToolingScriptIsDeclared')]
  public function testToolingScriptIsDeclared(string $name): void {
    $names = array_column(iterator_to_array(self::toolingCommands()), 'name');

    $this->assertContains($name, $names, sprintf('composer.json does not declare `%s` as a bin, so Composer does not install it.', $name));
  }

  public static function dataProviderToolingScriptIsDeclared(): \Iterator {
    $paths = glob(self::toolingDir() . '/src/*') ?: [];

    self::assertNotSame([], $paths, 'No scripts found in the tooling package.');

    foreach ($paths as $path) {
      $name = 'src/' . basename($path);

      if ($name === 'src/helpers.php') {
        continue;
      }

      yield $name => ['name' => $name];
    }
  }

  /**
   * The package archive leaves out the development files.
   *
   * GitHub builds the archive that Composer installs with 'git archive'.
   * 'git stash create' records the tracked changes of the working tree, so
   * the test covers them too.
   */
  public function testArchive(): void {
    // A stash commit needs an identity, which a CI checkout has none of.
    $commit = $this->git(['-c', 'user.name=Tests', '-c', 'user.email=tests@example.com', 'stash', 'create']) ?: 'HEAD';
    // The prefix is empty in a repository that holds the package at its root.
    $tree = $commit . ':' . rtrim($this->git(['rev-parse', '--show-prefix']), '/');
    $root = $this->git(['rev-parse', '--show-toplevel']);

    $tracked = array_values(array_filter(explode("\0", $this->git(['ls-tree', '-r', '-z', '--name-only', '--full-tree', $tree])), static fn(string $path): bool => $path !== ''));

    $archive = new Process(['git', 'archive', '--format=tar', $tree], $root);
    $archive->mustRun();
    $list = new Process(['tar', '-tf', '-'], $root);
    $list->setInput($archive->getOutput());
    $list->mustRun();
    $actual = array_values(array_filter(explode("\n", str_replace("\r", '', $list->getOutput())), static fn(string $path): bool => $path !== '' && !str_ends_with($path, '/')));

    $expected = array_values(array_filter($tracked, static fn(string $path): bool => preg_match('#^(?:skills/[^/]+/(?:evals|\.claude-plugin)/|tests/|(?:phpcs\.xml|phpstan\.neon|phpunit\.xml|rector\.php)$)#', $path) !== 1));
    sort($expected);
    sort($actual);

    $this->assertNotSame($tracked, $expected, 'The package holds no eval suite for the archive to leave out.');
    $this->assertNotContains('composer.lock', $tracked, 'The package is a library, so it must not track a lock file.');
    $this->assertContains('tests/Unit/UnitTestCase.php', $tracked, 'The package holds no tests for the archive to leave out.');
    $this->assertContains('skills/update-readme/SKILL.md', $actual, 'The archive holds the skills.');
    $this->assertSame($expected, $actual, 'The archive holds every tracked file of the package apart from its tests, their configuration, and the eval suites and plugin manifests of the skills.');
  }

  /**
   * Run git in the package and return its trimmed output.
   *
   * @param array<int, string> $arguments
   *   The arguments of the command.
   */
  protected function git(array $arguments): string {
    $process = new Process(['git', ...$arguments], self::toolingDir());
    $process->mustRun();

    return trim($process->getOutput());
  }

  /**
   * List the commands that the package installs.
   *
   * @return \Iterator<string, array{name: string}>
   *   The paths of the commands from the package root, keyed by path.
   */
  protected static function toolingCommands(): \Iterator {
    $manifest = json_decode(File::read(self::toolingDir() . '/composer.json'), TRUE);
    $bins = is_array($manifest) && is_array($manifest['bin'] ?? NULL) ? $manifest['bin'] : [];

    self::assertNotSame([], $bins, 'composer.json declares no bins.');

    foreach ($bins as $bin) {
      self::assertIsString($bin);

      yield $bin => ['name' => $bin];
    }
  }

}
