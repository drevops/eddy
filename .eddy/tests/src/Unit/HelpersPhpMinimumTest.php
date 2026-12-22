<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use function DrevOps\Eddy\Tooling\extension_php_version;
use function DrevOps\Eddy\Tooling\php_minimum;
use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[CoversFunction('DrevOps\Eddy\Tooling\php_minimum')]
#[CoversFunction('DrevOps\Eddy\Tooling\extension_php_version')]
#[Group('p0')]
final class HelpersPhpMinimumTest extends UnitTestCase {

  #[DataProvider('dataProviderPhpMinimum')]
  public function testPhpMinimum(string $constraint, ?string $expected): void {
    $this->assertSame($expected, php_minimum($constraint));
  }

  public static function dataProviderPhpMinimum(): \Iterator {
    yield 'lower bound' => ['>=8.4', '8.4'];
    yield 'lower bound with 3 numbers' => ['>=8.4.2', '8.4'];
    yield 'lower bound with 4 numbers' => ['>=8.4.2.1', '8.4'];
    yield 'lower bound of a major' => ['>=8', '8.0'];
    yield 'lower bound with a v prefix' => ['>=v8.4', '8.4'];
    yield 'operator apart from its version' => ['>= 8.4', '8.4'];
    yield 'greater than' => ['>8.3', '8.3'];
    yield 'caret' => ['^8.4', '8.4'];
    yield 'caret apart from its version' => ['^ 8.4', '8.4'];
    yield 'tilde' => ['~8.4', '8.4'];
    yield 'tilde with a patch version' => ['~8.4.1', '8.4'];
    yield 'exact version' => ['8.4', '8.4'];
    yield 'exact version with =' => ['=8.5.0', '8.5'];
    yield 'exact version with ==' => ['==8.5.0', '8.5'];
    yield 'wildcard patch version' => ['8.4.*', '8.4'];
    yield 'wildcard minor version' => ['8.*', '8.0'];
    yield 'wildcard with x' => ['8.4.x', '8.4'];
    yield 'hyphen range' => ['8.4 - 8.5', '8.4'];
    yield 'range joined with a space' => ['>=8.4 <9', '8.4'];
    yield 'range joined with a comma' => ['>=8.4, <9', '8.4'];
    yield 'upper bound first' => ['<9 >=8.4', '8.4'];
    yield 'highest of several lower bounds' => ['>=8.3 >=8.5', '8.5'];
    yield 'excluded version' => ['>=8.3 !=8.4.0', '8.3'];
    yield 'excluded version with <>' => ['>=8.3 <>8.4.0', '8.3'];
    yield 'lowest of the alternatives' => ['^8.5 || ^8.4', '8.4'];
    yield 'alternatives with a single pipe' => ['^8.5 | ^8.4', '8.4'];
    yield 'ranges as alternatives' => ['>=8.5 <9 || >=8.3 <8.4', '8.3'];
    yield 'surrounding whitespace' => ['  >=8.4  ', '8.4'];
    yield 'single version between inclusive bounds' => ['>=8.5 <=8.5', '8.5'];
    yield 'patch range' => ['>=8.5 <8.5.1', '8.5'];
    yield 'greater than below a higher upper bound' => ['>8.3 <8.3.1', '8.3'];
    yield 'lowest of several upper bounds' => ['>=8.4 <9 <8.5', '8.4'];
    yield 'exclusive upper bound wins a tie' => ['>=8.4 <=8.4 <8.4 || >=8.5', '8.5'];
    yield 'exclusive lower bound wins a tie' => ['>=8.4 >8.4 <=8.4 || >=8.5', '8.5'];
    yield 'impossible alternative with an exclusive upper bound' => ['>=8.4 <8.4 || >=8.5', '8.5'];
    yield 'impossible alternative with an exclusive lower bound' => ['>8.4 <=8.4 || ^8.5', '8.5'];
    yield 'impossible alternative with crossed bounds' => ['>=8.4 <8.3 || >=8.5', '8.5'];
    yield 'every alternative impossible' => ['>=9 <8', NULL];
    yield 'upper bound only' => ['<9', NULL];
    yield 'at most only' => ['<=8.5', NULL];
    yield 'alternative without a lower bound' => ['>=8.4 || <8', NULL];
    yield 'any version' => ['*', NULL];
    yield 'stability flag' => ['>=8.4@dev', NULL];
    yield 'empty' => ['', NULL];
    yield 'unknown form after a known one' => ['>=8.3 || 8.x-dev', NULL];
  }

  #[DataProvider('dataProviderExtensionPhpVersion')]
  public function testExtensionPhpVersion(?string $content, string $expected): void {
    $manifest = self::$tmp . '/composer.json';

    if ($content !== NULL) {
      File::dump($manifest, $content);
    }

    $this->assertSame($expected, extension_php_version($manifest));
  }

  public static function dataProviderExtensionPhpVersion(): \Iterator {
    yield 'missing manifest' => [NULL, '8.3'];
    yield 'invalid manifest' => ['{', '8.3'];
    yield 'no requirements' => ['{"name": "drupal/force_crystal"}', '8.3'];
    yield 'no PHP requirement' => ['{"require": {"drupal/token": "^1"}}', '8.3'];
    yield 'PHP requirement that is not a string' => ['{"require": {"php": 8.4}}', '8.3'];
    yield 'unknown form' => ['{"require": {"php": "<9"}}', '8.3'];
    yield 'the floor' => ['{"require": {"php": ">=8.3"}}', '8.3'];
    yield 'below the floor' => ['{"require": {"php": ">=8.1"}}', '8.3'];
    yield 'above the floor' => ['{"require": {"php": ">=8.4"}}', '8.4'];
    yield 'caret above the floor' => ['{"require": {"php": "^8.5"}}', '8.5'];
  }

}
