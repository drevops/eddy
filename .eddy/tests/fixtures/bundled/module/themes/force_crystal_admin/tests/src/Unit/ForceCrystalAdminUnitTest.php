<?php

declare(strict_types=1);

namespace Drupal\Tests\force_crystal_admin\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the hooks of the theme that the module bundles.
 *
 * @group force_crystal_admin
 */
#[Group('force_crystal_admin')]
class ForceCrystalAdminUnitTest extends UnitTestCase {

  /**
   * Tests that the html preprocess hook adds the body class.
   */
  public function testPreprocessHtml(): void {
    require_once __DIR__ . '/../../../force_crystal_admin.theme';

    $variables = [];
    force_crystal_admin_preprocess_html($variables);

    $this->assertSame(['force-crystal-admin'], $variables['attributes']['class']);
  }

}
