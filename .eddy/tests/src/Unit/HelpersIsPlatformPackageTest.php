<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use function DrevOps\Eddy\Tooling\is_platform_package;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[CoversFunction('DrevOps\Eddy\Tooling\is_platform_package')]
#[Group('p0')]
final class HelpersIsPlatformPackageTest extends UnitTestCase {

  #[DataProvider('dataProviderIsPlatformPackage')]
  public function testIsPlatformPackage(string $name, bool $expected): void {
    $this->assertSame($expected, is_platform_package($name));
  }

  public static function dataProviderIsPlatformPackage(): \Iterator {
    yield 'php' => ['php', TRUE];
    yield 'php 64-bit' => ['php-64bit', TRUE];
    yield 'php ipv6' => ['php-ipv6', TRUE];
    yield 'php zts' => ['php-zts', TRUE];
    yield 'php debug' => ['php-debug', TRUE];
    yield 'hhvm' => ['hhvm', TRUE];
    yield 'extension' => ['ext-zip', TRUE];
    yield 'extension with an underscore' => ['ext-pdo_sqlite', TRUE];
    yield 'extension in upper case' => ['ext-PDO', TRUE];
    yield 'library' => ['lib-icu', TRUE];
    yield 'library with a dash' => ['lib-libxml', TRUE];
    yield 'composer' => ['composer', TRUE];
    yield 'composer plugin API' => ['composer-plugin-api', TRUE];
    yield 'composer runtime API' => ['composer-runtime-api', TRUE];
    yield 'drupal module' => ['drupal/token', FALSE];
    yield 'drupal module with a constraint' => ['drupal/token:^2.0', FALSE];
    yield 'vendor named php' => ['php/package', FALSE];
    yield 'vendor named ext' => ['ext-vendor/package', FALSE];
    yield 'php with an unknown suffix' => ['php-fpm', FALSE];
    yield 'extension without a name' => ['ext-', FALSE];
    yield 'composer package' => ['composer/installers', FALSE];
    yield 'empty' => ['', FALSE];
  }

}
