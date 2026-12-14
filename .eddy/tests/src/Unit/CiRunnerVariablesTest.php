<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests the runner role variables that determine which tools run where.
 *
 * Each tool reads a `CI_IS_<TOOL>_RUNNER` flag declared once at the top of the
 * job. A flag that no step reads leaves the tool running everywhere.
 *
 * A flag declared outside its `#;< DEV_<TOOL>` block remains after that block
 * is removed, as a name nothing consumes. Both cases stay valid YAML, so no
 * linter reports either.
 */
#[Group('p0')]
final class CiRunnerVariablesTest extends UnitTestCase {

  /**
   * The names that anchor the declaration when every tool is removed.
   */
  protected const array ANCHORS = ['CI_RUNNER_INDEX', 'CI_RUNNER_TOTAL'];

  public function testGithubActionsFlagsAreReadByStep(): void {
    $parsed = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/test.yml'));
    $this->assertIsArray($parsed);
    $this->assertArrayHasKey('jobs', $parsed);
    $this->assertIsArray($parsed['jobs']);

    $flags = [];
    $unread = [];

    foreach ($parsed['jobs'] as $job_name => $job) {
      if (!is_array($job)) {
        continue;
      }

      if (!is_array($job['env'] ?? NULL)) {
        continue;
      }

      $conditions = '';
      foreach (is_array($job['steps'] ?? NULL) ? $job['steps'] : [] as $step) {
        $conditions .= is_array($step) && is_string($step['if'] ?? NULL) ? $step['if'] : '';
      }

      foreach (array_keys($job['env']) as $name) {
        if (!is_string($name)) {
          continue;
        }

        if (preg_match('/^CI_IS_[A-Z0-9]+_RUNNER$/', $name) !== 1) {
          continue;
        }

        $flags[] = $name;

        if (!str_contains($conditions, 'env.' . $name)) {
          $unread[] = sprintf('%s: %s', $job_name, $name);
        }
      }
    }

    $this->assertNotSame([], $flags, 'test.yml declares no runner flags.');
    $this->assertSame([], $unread, sprintf('test.yml declares runner flags that no step reads: %s', implode(', ', $unread)));
  }

  public function testDuplicateLegSkipsEveryStep(): void {
    $job = self::testJob();
    $env = $job['env'] ?? NULL;
    $steps = $job['steps'] ?? NULL;

    $this->assertIsArray($env);
    $this->assertSame("\${{ matrix.php-bound == 'min' && matrix.php-version == matrix.php-version-max }}", $env['CI_IS_DUPLICATE_LEG'] ?? NULL);
    $this->assertIsArray($steps);

    $gate = array_shift($steps);

    $this->assertIsArray($gate);
    $this->assertSame('Skip a duplicate leg', $gate['name'] ?? NULL, 'The first step of the test job does not report a duplicate leg.');
    $this->assertSame("\${{ env.CI_IS_DUPLICATE_LEG == 'true' }}", $gate['if'] ?? NULL);

    $unguarded = [];

    foreach ($steps as $step) {
      $this->assertIsArray($step);

      $name = $step['name'] ?? NULL;
      $condition = $step['if'] ?? '';

      $this->assertIsString($name);
      $this->assertIsString($condition);

      if (!str_contains($condition, "env.CI_IS_DUPLICATE_LEG != 'true'")) {
        $unguarded[] = $name;
      }
    }

    $this->assertSame([], $unguarded, sprintf('test.yml runs steps on a duplicate leg: %s', implode(', ', $unguarded)));
  }

  public function testDuplicateLegNamesItsMaxLeg(): void {
    $strategy = self::testJob()['strategy'] ?? NULL;
    $this->assertIsArray($strategy);

    $matrix = $strategy['matrix'] ?? NULL;
    $this->assertIsArray($matrix);

    $include = $matrix['include'] ?? NULL;
    $this->assertIsArray($include);

    $all = [];
    $legs = [];

    foreach ($include as $entry) {
      $this->assertIsArray($entry);

      $leg = [];

      foreach ($entry as $key => $value) {
        $this->assertIsScalar($value);
        $leg[(string) $key] = (string) $value;
      }

      $all[] = $leg;
      $legs[$leg['drupal-version'] ?? ''][$leg['php-bound'] ?? ''] = $leg;
    }

    $stable_mins = 0;

    foreach ($all as $leg) {
      $leg += ['name' => '', 'drupal-version' => '', 'php-bound' => ''];
      $is_stable_min = !isset($leg['stability']) && $leg['php-bound'] === 'min';

      if (!$is_stable_min) {
        $this->assertArrayNotHasKey('php-version-max', $leg, sprintf('%s is not a stable min leg, so it has no max leg to compare with.', $leg['name']));
        continue;
      }

      $stable_mins++;
      $max = $legs[$leg['drupal-version']]['max'] ?? NULL;

      $this->assertIsArray($max, sprintf('%s has no stable max leg.', $leg['name']));
      $this->assertArrayHasKey('php-version-max', $leg, sprintf('%s does not name the PHP version of its max leg.', $leg['name']));
      $this->assertSame($max['php-version'] ?? NULL, $leg['php-version-max'], sprintf('%s names a PHP version other than that of %s.', $leg['name'], $max['name'] ?? ''));
    }

    $this->assertGreaterThan(0, $stable_mins, 'test.yml has no stable min legs.');
  }

  #[DataProvider('dataProviderAnchorsAreDeclaredOutsideToolBlocks')]
  public function testAnchorsAreDeclaredOutsideToolBlocks(string $path): void {
    $declared = self::declaredVariables($path);
    $blocks = self::openBlocksByLine($path);

    foreach (self::ANCHORS as $name) {
      $this->assertArrayHasKey($name, $declared, sprintf('%s does not declare %s.', basename($path), $name));

      $open = $blocks[$declared[$name]];

      $this->assertSame([], $open, sprintf('%s declares %s inside the %s block, so removing that tool takes the anchor with it.', basename($path), $name, implode(' and ', $open)));
    }
  }

  #[DataProvider('dataProviderFlagsAreDeclaredInsideTheirToolBlocks')]
  public function testFlagsAreDeclaredInsideTheirToolBlocks(string $path): void {
    $declared = self::declaredVariables($path);
    $blocks = self::openBlocksByLine($path);

    $flags = [];
    $misplaced = [];

    foreach ($declared as $name => $line) {
      if (preg_match('/^CI_IS_([A-Z0-9]+)_RUNNER$/', $name, $matches) !== 1) {
        continue;
      }

      $flags[] = $name;
      $token = 'DEV_' . $matches[1];

      if (!in_array($token, $blocks[$line], TRUE)) {
        $misplaced[] = sprintf('%s (expected %s)', $name, $token);
      }
    }

    $this->assertNotSame([], $flags, sprintf('%s declares no runner flags.', basename($path)));
    $this->assertSame([], $misplaced, sprintf('%s declares runner flags outside the block that removes their tool: %s', basename($path), implode(', ', $misplaced)));
  }

  public static function dataProviderAnchorsAreDeclaredOutsideToolBlocks(): \Iterator {
    yield from self::configurationPaths();
  }

  public static function dataProviderFlagsAreDeclaredInsideTheirToolBlocks(): \Iterator {
    yield from self::configurationPaths();
  }

  /**
   * @return \Iterator<string, array{path: string}>
   */
  protected static function configurationPaths(): \Iterator {
    yield 'test.yml' => ['path' => self::rootDir() . '/.github/workflows/test.yml'];
  }

  /**
   * Find the runner variables a configuration declares.
   *
   * @param string $path
   *   The configuration to read.
   *
   * @return array<string, int>
   *   The line each name is declared on, keyed by name.
   */
  protected static function declaredVariables(string $path): array {
    $declared = [];

    foreach (self::lines($path) as $number => $line) {
      if (preg_match('/^\s*(CI_IS_[A-Z0-9]+_RUNNER|CI_RUNNER_[A-Z]+)\s*[:=]/', $line, $matches) === 1) {
        $declared[$matches[1]] = $number;
      }
    }

    return $declared;
  }

  /**
   * Map each line of a configuration to the tool blocks open at that line.
   *
   * @param string $path
   *   The configuration to read.
   *
   * @return array<int, array<int, string>>
   *   The tokens of the open blocks, keyed by line.
   */
  protected static function openBlocksByLine(string $path): array {
    $blocks = [];
    $stack = [];

    foreach (self::lines($path) as $number => $line) {
      if (preg_match('/#;< (\S+)/', $line, $matches) === 1) {
        $stack[] = $matches[1];
      }
      elseif (preg_match('/#;> (\S+)/', $line) === 1) {
        array_pop($stack);
      }

      $blocks[$number] = $stack;
    }

    return $blocks;
  }

  /**
   * Read the 'test' job of the test workflow.
   *
   * @return array<mixed>
   *   The parsed job.
   */
  protected static function testJob(): array {
    $parsed = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/test.yml'));

    self::assertIsArray($parsed);

    $jobs = $parsed['jobs'] ?? NULL;
    self::assertIsArray($jobs);

    $job = $jobs['test'] ?? NULL;
    self::assertIsArray($job);

    return $job;
  }

  /**
   * Read a configuration into lines.
   *
   * @param string $path
   *   The configuration to read.
   *
   * @return array<int, string>
   *   The lines.
   */
  protected static function lines(string $path): array {
    return explode("\n", File::read($path));
  }

}
