<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Functional;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the PHPUnit coverage of a project whose path holds a hidden directory.
 *
 * The extension directory in the build holds symlinks that resolve outside it,
 * so 'phpunit/php-file-iterator' checks their whole absolute path for hidden
 * directories unless the build patches it.
 */
#[Group('p4')]
final class HiddenProjectPathTest extends ToolingTestCase {

  /**
   * {@inheritdoc}
   */
  protected function sutPrepare(): void {
    self::$sut = self::locationsMkdir(self::$workspace . '/.hidden/sut');

    parent::sutPrepare();
  }

  public function testUnitTestCoverage(): void {
    File::dump(self::$sut . '/.skip_npm_build');

    $this->processRun('make', ['assemble'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('ASSEMBLE COMPLETE');
    $assemble_output = $this->processGet()->getOutput() . $this->processGet()->getErrorOutput();

    $this->processRun('make', ['test-unit'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputNotContains('Configured filter does not match any files');
    $this->assertTestCoverage();

    $this->assertStringContainsString('to phpunit/php-file-iterator', $assemble_output, 'The build patches php-file-iterator.');
  }

}
