<?php

declare(strict_types=1);

namespace Drupal\Tests\session_notes\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use Drupal\Tests\UnitTestCase;
use Drupal\session_notes\SessionNotesService;

/**
 * Tests the SessionNotesService class.
 *
 * @group session_notes
 */
#[Group('session_notes')]
class SessionNotesServiceUnitTest extends UnitTestCase {

  /**
   * Tests the getText method of SessionNotesService.
   *
   * @covers \Drupal\session_notes\SessionNotesService::getText
   *
   * @dataProvider dataProviderGetText
   */
  #[DataProvider('dataProviderGetText')]
  public function testGetText(array $settings, string $expected): void {
    $service = new SessionNotesService($this->getConfigFactoryStub(['session_notes.settings' => $settings]));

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
   * Tests the getRetentionDays method of SessionNotesService.
   *
   * @covers \Drupal\session_notes\SessionNotesService::getRetentionDays
   *
   * @dataProvider dataProviderGetRetentionDays
   */
  #[DataProvider('dataProviderGetRetentionDays')]
  public function testGetRetentionDays(array $settings, int $expected): void {
    $service = new SessionNotesService($this->getConfigFactoryStub(['session_notes.settings' => $settings]));

    $this->assertSame($expected, $service->getRetentionDays());
  }

  /**
   * Provides data for testing the getRetentionDays method.
   */
  public static function dataProviderGetRetentionDays(): array {
    return [
      [['retention_days' => 7], 7],
      [[], 30],
    ];
  }

  /**
   * Tests the sanitize method of SessionNotesService.
   *
   * @covers \Drupal\session_notes\SessionNotesService::sanitize
   *
   * @dataProvider dataProviderSanitize
   */
  #[DataProvider('dataProviderSanitize')]
  public function testSanitize(string $input, string $expected): void {
    $this->assertEquals($expected, SessionNotesService::sanitize($input));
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
