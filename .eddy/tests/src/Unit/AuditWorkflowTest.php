<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests the shipped code scanning workflow against the template's own.
 *
 * Generated projects get 'audit.yml' as the template holds it, so it names
 * nothing of the template. It also runs in the template repository, next to
 * 'eddy-audit.yml', so its job names differ and report no check that the
 * template's ruleset requires.
 */
#[Group('p0')]
final class AuditWorkflowTest extends UnitTestCase {

  public function testNamesNoTemplateRepository(): void {
    $this->assertStringNotContainsString('drevops', File::read(self::rootDir() . '/.github/workflows/audit.yml'), 'audit.yml ships to every project, so it must not name the template repository.');
  }

  public function testJobNamesDifferFromTemplateAudit(): void {
    $shipped = self::jobNames('audit.yml');
    $template = self::jobNames('eddy-audit.yml');

    $this->assertNotSame([], $shipped, 'audit.yml declares no job name.');
    $this->assertSame([], array_values(array_intersect($shipped, $template)), 'A job of audit.yml shares its name with a job of eddy-audit.yml.');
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
    $workflow = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/' . $file));
    $jobs = is_array($workflow) ? ($workflow['jobs'] ?? NULL) : NULL;
    $names = array_map(static fn(mixed $job): mixed => is_array($job) ? ($job['name'] ?? NULL) : NULL, is_array($jobs) ? $jobs : []);

    return array_values(array_filter($names, is_string(...)));
  }

}
