<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use function DrevOps\Eddy\Tooling\resolve_env_flag;
use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[CoversFunction('DrevOps\Eddy\Tooling\resolve_env_flag')]
#[Group('p0')]
final class HelpersResolveEnvFlagTest extends UnitTestCase {

  protected const array VARIABLES = ['XDEBUG', 'CLOUDFLARE_TUNNEL', 'LOGIN_QRCODE'];

  #[DataProvider('dataProviderResolveEnvFlag')]
  public function testResolveEnvFlag(string $name, ?string $env, ?string $dotenv, bool $expected): void {
    foreach (self::VARIABLES as $variable) {
      self::envUnset($variable);
    }

    $file = self::$tmp . '/resolve_env_flag_' . uniqid();

    if ($dotenv !== NULL) {
      File::dump($file, $name . '=' . $dotenv . "\n");
    }

    if ($env !== NULL) {
      self::envSet($name, $env);
    }

    $this->assertSame($expected, resolve_env_flag($name, $file));
  }

  public static function dataProviderResolveEnvFlag(): \Iterator {
    $cases = [
      'unset' => [NULL, NULL, FALSE],
      'empty' => ['', NULL, FALSE],
      'whitespace only' => ['  ', NULL, FALSE],
      '1' => ['1', NULL, TRUE],
      'true' => ['true', NULL, TRUE],
      'yes' => ['yes', NULL, TRUE],
      'on' => ['on', NULL, TRUE],
      'any other value' => ['enabled', NULL, TRUE],
      '2' => ['2', NULL, TRUE],
      '0' => ['0', NULL, FALSE],
      'false' => ['false', NULL, FALSE],
      'no' => ['no', NULL, FALSE],
      'off' => ['off', NULL, FALSE],
      'upper case FALSE' => ['FALSE', NULL, FALSE],
      'upper case NO' => ['NO', NULL, FALSE],
      'mixed case Off' => ['Off', NULL, FALSE],
      'surrounding whitespace around 0' => [' 0 ', NULL, FALSE],
      'surrounding whitespace around 1' => [' 1 ', NULL, TRUE],
      'on in .env' => [NULL, '1', TRUE],
      '0 in .env' => [NULL, '0', FALSE],
      'off in .env' => [NULL, 'off', FALSE],
      'empty in .env' => [NULL, '', FALSE],
      'env 0 overrides .env 1' => ['0', '1', FALSE],
      'env 1 overrides .env 0' => ['1', '0', TRUE],
      'empty env falls back to .env' => ['', '1', TRUE],
    ];

    foreach (self::VARIABLES as $name) {
      foreach ($cases as $label => [$env, $dotenv, $expected]) {
        yield $name . ': ' . $label => [$name, $env, $dotenv, $expected];
      }
    }
  }

}
