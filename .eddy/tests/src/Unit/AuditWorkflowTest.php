<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests the Audit workflow that the scaffold shares with projects.
 *
 * Generated projects get 'audit.yml' with its 'META' blocks removed, so the
 * rest of the file names nothing of the scaffold.
 */
#[Group('p0')]
final class AuditWorkflowTest extends UnitTestCase {

  public function testNamesNoTemplateRepository(): void {
    $this->assertStringNotContainsString('drevops', File::read(self::rootDir() . '/.github/workflows/audit.yml'), 'audit.yml ships to every project, so it must not name the template repository.');
  }

  public function testManualRun(): void {
    $workflow = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/audit.yml'));
    $this->assertIsArray($workflow);
    $this->assertIsArray($workflow['on']);
    $this->assertArrayHasKey('workflow_dispatch', $workflow['on'], 'A maintainer must be able to start the audit by hand.');
    $this->assertNull($workflow['on']['workflow_dispatch'], 'A manual run must take no inputs.');
  }

  public function testNonDefaultBranch(): void {
    $workflow = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/audit.yml'));
    $this->assertIsArray($workflow);
    $this->assertIsArray($workflow['jobs']);
    $this->assertIsArray($workflow['jobs']['audit-repository']);
    $this->assertIsString($workflow['jobs']['audit-repository']['if']);
    $this->assertStringContainsString("&& (github.event_name == 'schedule' || github.ref == format('refs/heads/{0}', github.event.repository.default_branch))", $workflow['jobs']['audit-repository']['if'], 'Scorecard fails outside the default branch, so a push to another branch or a manual run on one must skip it.');

    $this->assertIsArray($workflow['jobs']['audit-code']);
    $this->assertSame("github.event_name != 'branch_protection_rule'", $workflow['jobs']['audit-code']['if'], 'A push or a manual run must scan the code of any branch.');
  }

}
