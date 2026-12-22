<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Tests\Traits;

use AlexSkrypnyk\File\File;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads the matrix jobs of the test workflow so that tests can assert on them.
 */
trait CiJobsTrait {

  /**
   * List the jobs of the given matrices of the 'test.yml' workflow.
   *
   * @param array<int, string> $job_names
   *   The workflow jobs whose matrices to read.
   *
   * @return array<int, array{name: string, label: string, php: string, drupal: string}>
   *   The jobs in workflow order, each with its label and its PHP and Drupal
   *   versions.
   */
  protected static function ciJobs(array $job_names = ['lint', 'test']): array {
    $workflow = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/test.yml'));
    $jobs = [];

    foreach ($job_names as $job_name) {
      $job = is_array($workflow) && is_array($workflow['jobs'] ?? NULL) ? ($workflow['jobs'][$job_name] ?? NULL) : NULL;
      $strategy = is_array($job) && is_array($job['strategy'] ?? NULL) ? $job['strategy'] : [];
      $matrix = is_array($strategy['matrix'] ?? NULL) ? $strategy['matrix'] : [];
      $include = $matrix['include'] ?? NULL;
      $template = is_array($job) && is_string($job['name'] ?? NULL) ? $job['name'] : '';

      self::assertIsArray($include, sprintf('test.yml has no matrix for the `%s` job.', $job_name));

      foreach ($include as $leg) {
        self::assertIsArray($leg);

        $name = $leg['name'] ?? NULL;
        $php = $leg['php-version'] ?? NULL;
        $drupal = $leg['drupal-version'] ?? NULL;

        self::assertIsScalar($name);
        self::assertIsScalar($php);
        self::assertIsScalar($drupal);

        $jobs[] = [
          'name' => (string) $name,
          'label' => self::ciJobLabel($template, $leg),
          'php' => (string) $php,
          'drupal' => (string) $drupal,
        ];
      }
    }

    return $jobs;
  }

  /**
   * Render the label of 1 matrix job from the job's 'name' template.
   *
   * @param string $template
   *   The 'name' of the workflow job, such as 'Lint Drupal
   *   ${{ matrix.drupal-version }}, PHP ${{ matrix.php-version }}'.
   * @param array<mixed> $leg
   *   The matrix entry of the job.
   *
   * @return string
   *   The label that GitHub shows, such as 'Lint Drupal 11, PHP 8.5'.
   */
  protected static function ciJobLabel(string $template, array $leg): string {
    self::assertNotSame('', $template, 'A matrix job of test.yml has no label.');

    return (string) preg_replace_callback('/\$\{\{\s*matrix\.([\w-]+)(?:\s*\|\|\s*\'([^\']*)\')?\s*\}\}/', static function (array $matches) use ($leg): string {
      $value = $leg[$matches[1]] ?? NULL;

      return is_scalar($value) && (string) $value !== '' ? (string) $value : ($matches[2] ?? '');
    }, $template);
  }

}
