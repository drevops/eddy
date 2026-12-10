<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests that the shipped code scanning workflow stays out of the template.
 *
 * The template scans itself with 'eddy-audit.yml'. The jobs of the shipped
 * 'audit.yml' skip in the template repository, and their names differ from
 * the jobs of 'eddy-audit.yml', so a skipped job reports no check that the
 * template's ruleset requires.
 */
#[Group('p0')]
final class AuditWorkflowTest extends UnitTestCase {

  protected const string GUARD = "github.repository != 'drevops/eddy' && ";

  public function testJobsSkipInTemplate(): void {
    $jobs = self::jobs('audit.yml');
    $this->assertNotSame([], $jobs, 'audit.yml declares no job.');

    foreach ($jobs as $id => $job) {
      $condition = is_array($job) ? ($job['if'] ?? NULL) : NULL;

      $this->assertIsString($condition, sprintf('The "%s" job of audit.yml has no condition.', $id));
      $this->assertStringStartsWith(self::GUARD, $condition, sprintf('The "%s" job of audit.yml must skip in the template repository.', $id));
    }
  }

  public function testJobNamesDifferFromTemplateAudit(): void {
    $shipped = self::jobNames('audit.yml');
    $template = self::jobNames('eddy-audit.yml');

    $this->assertNotSame([], $shipped, 'audit.yml declares no job name.');
    $this->assertSame([], array_values(array_intersect($shipped, $template)), 'A job of audit.yml shares its name with a job of eddy-audit.yml.');
  }

  /**
   * Read the jobs of a workflow.
   *
   * @param string $file
   *   The workflow file name.
   *
   * @return array<mixed, mixed>
   *   The jobs, keyed by job ID.
   */
  protected static function jobs(string $file): array {
    $workflow = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/' . $file));
    $jobs = is_array($workflow) ? ($workflow['jobs'] ?? NULL) : NULL;

    return is_array($jobs) ? $jobs : [];
  }

  /**
   * Read the job names of a workflow.
   *
   * @param string $file
   *   The workflow file name.
   *
   * @return array<int, string>
   *   The job names.
   */
  protected static function jobNames(string $file): array {
    $names = array_map(static fn(mixed $job): mixed => is_array($job) ? ($job['name'] ?? NULL) : NULL, self::jobs($file));

    return array_values(array_filter($names, is_string(...)));
  }

}
