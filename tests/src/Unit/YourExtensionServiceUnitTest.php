<?php

declare(strict_types=1);

namespace Drupal\Tests\your_extension\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use Drupal\Tests\UnitTestCase;
use Drupal\your_extension\YourExtensionService;

/**
 * Tests the YourExtensionService class.
 *
 * @group your_extension
 */
#[Group('your_extension')]
class YourExtensionServiceUnitTest extends UnitTestCase {

  /**
   * Tests the getText method of YourExtensionService.
   *
   * @covers \Drupal\your_extension\YourExtensionService::getText
   *
   * @dataProvider dataProviderGetText
   */
  #[DataProvider('dataProviderGetText')]
  public function testGetText(array $settings, string $expected): void {
    $service = new YourExtensionService($this->getConfigFactoryStub(['your_extension.settings' => $settings]));

    $this->assertSame($expected, $service->getText());
  }

  /**
   * Provides data for testing the getText method.
   */
  public static function dataProviderGetText(): array {
    return [
      [['text' => '<p>This is <strong>bold</strong> text.</p>'], 'This is bold text.'],
      [['text' => ''], ''],
      [[], ''],
    ];
  }

  /**
   * Tests the sanitize method of YourExtensionService.
   *
   * @covers \Drupal\your_extension\YourExtensionService::sanitize
   *
   * @dataProvider dataProviderSanitize
   */
  #[DataProvider('dataProviderSanitize')]
  public function testSanitize(string $input, string $expected): void {
    $this->assertEquals($expected, YourExtensionService::sanitize($input));
  }

  /**
   * Provides data for testing the sanitize method.
   */
  public static function dataProviderSanitize(): array {
    return [
      ['', ''],
      ['<p>This is <strong>bold</strong> text.</p>', 'This is bold text.'],
      ['<div><span>This is some <em>italic</em> text.</span></div>', 'This is some italic text.'],
      ['<script>alert("Hello!");</script>', 'alert("Hello!");'],
    ];
  }

}
