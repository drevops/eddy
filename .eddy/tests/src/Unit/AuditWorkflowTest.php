<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the code scanning workflow that the scaffold shares with projects.
 *
 * Generated projects get 'audit.yml' with its 'META' blocks removed, so the
 * rest of the file names nothing of the scaffold.
 */
#[Group('p0')]
final class AuditWorkflowTest extends UnitTestCase {

  public function testNamesNoTemplateRepository(): void {
    $this->assertStringNotContainsString('drevops', File::read(self::rootDir() . '/.github/workflows/audit.yml'), 'audit.yml ships to every project, so it must not name the template repository.');
  }

}
