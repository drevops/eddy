<?php

declare(strict_types=1);

namespace Drupal\Tests\force_crystal_companion\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the hooks of the module that the theme bundles.
 *
 * @group force_crystal_companion
 */
#[Group('force_crystal_companion')]
class ForceCrystalCompanionUnitTest extends UnitTestCase {

  /**
   * Tests that the html preprocess hook adds the body class.
   */
  public function testPreprocessHtml(): void {
    require_once __DIR__ . '/../../../force_crystal_companion.module';

    $variables = [];
    force_crystal_companion_preprocess_html($variables);

    $this->assertSame(['force-crystal-companion'], $variables['attributes']['class']);
  }

}
