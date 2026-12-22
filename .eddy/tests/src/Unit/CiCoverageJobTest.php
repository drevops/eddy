<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests the 'coverage' matrix key of the 'test' job in 'test.yml'.
 *
 * Only the entry that sets the key collects PHPUnit coverage, so each Drupal
 * major needs exactly 1 such entry inside its own 'DRUPAL_<major>' block. The
 * installer strips the blocks of the majors that a project leaves out, and a
 * flag outside a block would survive with no job to carry it.
 */
#[Group('p0')]
final class CiCoverageJobTest extends UnitTestCase {

  #[DataProvider('dataProviderCoverageJobIsStableOnHighestPhp')]
  public function testCoverageJobIsStableOnHighestPhp(string $major): void {
    $entries = array_values(array_filter(self::matrix(), static fn(array $entry): bool => self::value($entry, 'drupal-major') === $major));
    $this->assertNotSame([], $entries, sprintf('The test matrix has no Drupal %s job.', $major));

    $coverage = array_values(array_filter($entries, static fn(array $entry): bool => ($entry['coverage'] ?? NULL) === TRUE));
    $this->assertCount(1, $coverage, sprintf('Exactly 1 Drupal %s job must set "coverage: true".', $major));

    $versions = array_map(static fn(array $entry): string => self::value($entry, 'php-version'), $entries);
    sort($versions, SORT_NATURAL);

    $this->assertArrayNotHasKey('stability', $coverage[0], sprintf('The Drupal %s coverage job must be the stable job.', $major));
    $this->assertSame(end($versions), self::value($coverage[0], 'php-version'), sprintf('The Drupal %s coverage job must run the highest PHP of the major.', $major));
  }

  public static function dataProviderCoverageJobIsStableOnHighestPhp(): \Iterator {
    $majors = array_unique(array_map(static fn(array $entry): string => self::value($entry, 'drupal-major'), self::matrix()));

    foreach ($majors as $major) {
      yield 'Drupal ' . $major => ['major' => $major];
    }
  }

  public function testCoverageFlagsSitInsideMajorBlocks(): void {
    $flags = [];
    $block = NULL;

    foreach (explode("\n", File::read(self::workflowPath())) as $line) {
      if (preg_match('/#;< DRUPAL_(\d+)/', $line, $matches) === 1) {
        $block = $matches[1];
        $flags[$block] = 0;
      }
      elseif (preg_match('/#;> DRUPAL_\d+/', $line) === 1) {
        $block = NULL;
      }
      elseif (preg_match('/^\s+coverage: true\s*$/', $line) === 1) {
        $this->assertNotNull($block, 'A "coverage: true" line sits outside every DRUPAL_<major> block.');
        $flags[$block]++;
      }
    }

    $this->assertNotSame([], $flags, 'test.yml has no DRUPAL_<major> blocks.');

    foreach ($flags as $major => $count) {
      $this->assertSame(1, $count, sprintf('The DRUPAL_%s block of test.yml must hold exactly 1 "coverage: true" line.', $major));
    }
  }

  #[DataProvider('dataProviderStepsReadCoverageFlag')]
  public function testStepsReadCoverageFlag(string $step_name, string $key, string $expected): void {
    $steps = self::job()['steps'] ?? [];
    $this->assertIsArray($steps);

    $matches = array_values(array_filter($steps, static fn(mixed $step): bool => is_array($step) && ($step['name'] ?? NULL) === $step_name));
    $this->assertCount(1, $matches, sprintf('The test job has no "%s" step.', $step_name));

    $value = $matches[0];

    foreach (explode('.', $key) as $part) {
      $this->assertIsArray($value, sprintf('The "%s" step has no "%s".', $step_name, $key));
      $value = $value[$part] ?? NULL;
    }

    $this->assertIsString($value, sprintf('The "%s" step has no "%s".', $step_name, $key));
    $this->assertStringContainsString($expected, $value, sprintf('The "%s" step must read the coverage flag in its "%s".', $step_name, $key));
  }

  public static function dataProviderStepsReadCoverageFlag(): \Iterator {
    yield 'Setup PHP' => ['Setup PHP', 'with.coverage', "\${{ matrix.coverage && 'pcov' || 'none' }}"];
    yield 'Run tests option' => ['Run tests', 'run', '${PHPUNIT_NO_COVERAGE:+--no-coverage}'];
    yield 'Run tests flag' => ['Run tests', 'env.PHPUNIT_NO_COVERAGE', "\${{ !matrix.coverage && '1' || '' }}"];
    yield 'Artifact' => ['Upload coverage report as an artifact', 'if', 'matrix.coverage'];
    yield 'Codecov' => ['Upload coverage report to Codecov', 'if', 'matrix.coverage'];
    yield 'Codecov skipped' => ['Report skipped Codecov upload', 'if', 'matrix.coverage'];
    yield 'Job summary' => ['Show code coverage in the job summary', 'if', 'matrix.coverage'];
  }

  /**
   * Tests that the Codecov upload runs only once the repository opts in.
   *
   * An organization secret gives every repository a token, and Codecov rejects
   * the upload of a repository it doesn't know, which fails a required job.
   */
  #[DataProvider('dataProviderCodecovUploadIsOptIn')]
  public function testCodecovUploadIsOptIn(string $step_name, string $expected): void {
    $steps = self::job()['steps'] ?? [];
    $this->assertIsArray($steps);

    $steps = array_values(array_filter($steps, static fn(mixed $step): bool => is_array($step) && ($step['name'] ?? NULL) === $step_name));
    $this->assertCount(1, $steps, sprintf('The test job has no "%s" step.', $step_name));

    $condition = $steps[0]['if'] ?? NULL;
    $this->assertIsString($condition, sprintf('The "%s" step has no "if".', $step_name));
    $this->assertStringContainsString("env.CODECOV_TOKEN != ''", $condition, sprintf('The "%s" step must run only with a token.', $step_name));
    $this->assertStringContainsString($expected, $condition, sprintf('The "%s" step must read the CODECOV_ENABLED repository variable.', $step_name));
  }

  public static function dataProviderCodecovUploadIsOptIn(): \Iterator {
    yield 'upload' => ['Upload coverage report to Codecov', "vars.CODECOV_ENABLED == '1'"];
    yield 'notice' => ['Report skipped Codecov upload', "vars.CODECOV_ENABLED != '1'"];
  }

  /**
   * Get the path of the test workflow.
   */
  protected static function workflowPath(): string {
    return self::rootDir() . '/.github/workflows/test.yml';
  }

  /**
   * Get the 'test' job of the test workflow.
   *
   * @return array<mixed>
   *   The parsed job.
   */
  protected static function job(): array {
    $workflow = Yaml::parse(File::read(self::workflowPath()));
    $job = is_array($workflow) && is_array($workflow['jobs'] ?? NULL) ? ($workflow['jobs']['test'] ?? NULL) : NULL;
    self::assertIsArray($job, 'test.yml has no test job.');

    return $job;
  }

  /**
   * Get the matrix entries of the 'test' job.
   *
   * @return array<int, array<mixed>>
   *   The entries in workflow order.
   */
  protected static function matrix(): array {
    $strategy = self::job()['strategy'] ?? NULL;
    $include = is_array($strategy) && is_array($strategy['matrix'] ?? NULL) ? ($strategy['matrix']['include'] ?? NULL) : NULL;
    self::assertIsArray($include, 'The test job has no matrix.');

    return array_values(array_filter($include, is_array(...)));
  }

  /**
   * Read 1 value of a matrix entry as a string.
   *
   * @param array<mixed> $entry
   *   The matrix entry.
   * @param string $key
   *   The key to read, such as 'php-version'.
   *
   * @return string
   *   The value, or an empty string when it's missing or not scalar.
   */
  protected static function value(array $entry, string $key): string {
    $value = $entry[$key] ?? NULL;

    return is_scalar($value) ? (string) $value : '';
  }

}
