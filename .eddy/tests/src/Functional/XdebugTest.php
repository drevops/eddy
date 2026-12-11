<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Functional;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\Group;

#[Group('p5')]
final class XdebugTest extends ToolingTestCase {

  public function testToggle(): void {
    $this->assertTrue(extension_loaded('xdebug'), 'Xdebug PHP extension must be installed in the runner PHP for this test group.');

    // The toggle needs no front-end assets, so the build skips npm.
    File::dump(self::$sut . '/.skip_npm_build');

    $this->processRun('ahoy', ['assemble'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('ASSEMBLE COMPLETE');
    $this->assertDirectoryExists(self::$sut . '/build/vendor');
    $this->assertFileExists(self::$sut . '/build/composer.json');
    $this->assertFileExists(self::$sut . '/build/composer.lock');
    $this->assertDirectoryDoesNotExist(self::$sut . '/build/node_modules');
    $this->assertProcessAnyOutputNotContains('Would run build');

    // Both wrappers toggle the webserver of the same build.
    $this->assertToggle('ahoy');
    $this->assertToggle('make');
  }

  protected function assertToggle(string $tool): void {
    $this->processRun($tool, ['start'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('XDebug    : Disabled');

    // The Drupal `.ht.router.php` serves any existing file, so a PHP file in
    // the docroot runs in the webserver whose xdebug configuration the test
    // toggles.
    $probe = self::$sut . '/build/web/_xdebug_check.php';
    File::dump($probe, '<?php echo ini_get("xdebug.mode") ?: "off";');

    $this->assertSame('off', self::fetchProbe(), sprintf('%s baseline: xdebug.mode is off.', $tool));

    $this->processRun($tool, ['debug'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('Enabled XDebug');
    $this->assertSame('debug', self::fetchProbe(), sprintf('After %s debug: xdebug.mode is debug.', $tool));

    $this->processRun($tool, ['debug'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('XDebug is already enabled');
    $this->assertSame('debug', self::fetchProbe(), sprintf('After repeat %s debug: still debug.', $tool));

    $this->processRun($tool, ['start'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('XDebug    : Disabled');
    $this->assertSame('off', self::fetchProbe(), sprintf('After %s start: xdebug.mode is off again.', $tool));
  }

  protected static function fetchProbe(): string {
    $body = @file_get_contents('http://localhost:' . self::webserverPort() . '/_xdebug_check.php');

    return $body === FALSE ? '' : trim($body);
  }

}
