<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use Laravel\SerializableClosure\SerializableClosure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function DrevOps\Eddy\Installer\Build\build;
use function DrevOps\Eddy\Installer\Build\main;
use function DrevOps\Eddy\Installer\Build\part_body;

/**
 * Tests for '.eddy/installer/build.php'.
 */
#[Group('p0')]
final class InstallerBuildTest extends UnitTestCase {

  protected const string PREAMBLE = "<?php\n\n/**\n * @file\n * A part.\n */\n\ndeclare(strict_types=1);\n\n";

  /**
   * A copy of the installer directory, with 'src/' and no 'install.php'.
   */
  protected string $dir;

  protected function setUp(): void {
    parent::setUp();

    require_once self::rootDir() . '/.eddy/installer/build.php';

    $this->dir = self::$tmp . '/installer';
    File::copy(self::rootDir() . '/.eddy/installer/src', $this->dir . '/src');
  }

  public function testCommittedInstallerIsBuildOfSources(): void {
    $this->assertSame(build(self::rootDir() . '/.eddy/installer/src'), File::read(self::installerPath()), 'install.php is the build of src/. Run "php .eddy/installer/build.php" and commit the result.');
  }

  public function testBuildNormalizesLineEndings(): void {
    $expected = build($this->dir . '/src');

    foreach (glob($this->dir . '/src/*.php') ?: [] as $file) {
      File::dump($file, str_replace("\n", "\r\n", str_replace("\r\n", "\n", File::read($file))));
    }

    $this->assertSame($expected, build($this->dir . '/src'));
  }

  #[DataProvider('dataProviderBuildFails')]
  public function testBuildFails(SerializableClosure $prepare, string $expected): void {
    self::cu($prepare)($this->dir . '/src');

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage($expected);

    build($this->dir . '/src');
  }

  public static function dataProviderBuildFails(): \Iterator {
    yield 'missing part' => [self::cw(fn(string $src) => File::remove($src . '/main.php')), 'src/main.php is missing.'];
    yield 'file that is not a part' => [self::cw(fn(string $src) => File::dump($src . '/extra.php', '<?php')), 'src/extra.php is not in PARTS of build.php.'];
    yield 'part with a malformed preamble' => [self::cw(fn(string $src) => File::dump($src . '/json.php', "<?php\n\nfunction a(): void {}\n")), 'src/json.php has no @file docblock after "<?php".'];
    yield 'code that does not parse' => [self::cw(fn(string $src) => File::append($src . '/json.php', "function (\n")), 'The built file does not parse: '];
    yield 'header without a shebang line' => [self::cw(fn(string $src) => File::dump($src . '/header.php', substr(File::read($src . '/header.php'), strlen("#!/usr/bin/env php\n")))), 'The built file does not start with a shebang line and "<?php". src/header.php opens it.'];
    yield 'second placeholder' => [self::cw(fn(string $src) => File::append($src . '/json.php', "\n// \$Format:%H\$\n")), 'The built file holds "$Format:" 2 times instead of once.'];
    yield 'no placeholder' => [self::cw(fn(string $src) => File::dump($src . '/header.php', str_replace('$Format:', 'Format:', File::read($src . '/header.php')))), 'The built file holds "$Format:" 0 times instead of once.'];
  }

  #[DataProvider('dataProviderPartBody')]
  public function testPartBody(string $content, string $expected): void {
    $this->assertSame($expected, part_body($content, 'part'));
  }

  public static function dataProviderPartBody(): \Iterator {
    yield 'code after the preamble' => [self::PREAMBLE . "function a(): void {}\n", 'function a(): void {}'];
    yield 'trailing blank lines' => [self::PREAMBLE . "function a(): void {}\n\n\n", 'function a(): void {}'];
    yield 'comment before the code' => [self::PREAMBLE . "// A comment.\nfunction a(): void {}\n", "// A comment.\nfunction a(): void {}"];
    yield 'spaces inside declare' => [str_replace('declare(strict_types=1);', 'declare( strict_types = 1 );', self::PREAMBLE) . "function a(): void {}\n", 'function a(): void {}'];
    yield 'CRLF line endings' => [str_replace("\n", "\r\n", self::PREAMBLE) . "function a(): void {}\r\n", 'function a(): void {}'];
  }

  #[DataProvider('dataProviderPartBodyFails')]
  public function testPartBodyFails(string $content, string $expected): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage($expected);

    part_body($content, 'part');
  }

  public static function dataProviderPartBodyFails(): \Iterator {
    yield 'empty file' => ['', 'src/part.php does not start with "<?php".'];
    yield 'text before the opening tag' => ["text\n" . self::PREAMBLE . 'function a(): void {}', 'src/part.php does not start with "<?php".'];
    yield 'no docblock' => ["<?php\n\ndeclare(strict_types=1);\n\nfunction a(): void {}\n", 'src/part.php has no @file docblock after "<?php".'];
    yield 'docblock without @file' => [str_replace(' * @file', ' * Summary.', self::PREAMBLE) . 'function a(): void {}', 'src/part.php has no @file docblock after "<?php".'];
    yield 'line comment in place of the docblock' => ["<?php\n\n// @file\n\ndeclare(strict_types=1);\n\nfunction a(): void {}\n", 'src/part.php has no @file docblock after "<?php".'];
    yield 'no declare' => [str_replace("declare(strict_types=1);\n\n", '', self::PREAMBLE) . "function a(): void {}\n", 'src/part.php has no "declare(strict_types=1);" after its @file docblock.'];
    yield 'strict types off' => [str_replace('strict_types=1', 'strict_types=0', self::PREAMBLE) . "function a(): void {}\n", 'src/part.php has no "declare(strict_types=1);" after its @file docblock.'];
    yield 'unterminated declare' => [str_replace("declare(strict_types=1);\n\n", 'declare(strict_types=1)', self::PREAMBLE), 'src/part.php has no "declare(strict_types=1);" after its @file docblock.'];
    yield 'no code' => [self::PREAMBLE, 'src/part.php holds no code.'];
    yield 'only whitespace after the preamble' => [self::PREAMBLE . "\n\n  \n", 'src/part.php holds no code.'];
  }

  public function testMainBuilds(): void {
    $output = $this->capture(fn() => $this->assertSame(0, main(['build.php'], $this->dir)));

    $this->assertSame('Built install.php from 23 parts.' . "\n", $output);
    $this->assertSame(File::read(self::installerPath()), File::read($this->dir . '/install.php'));
  }

  #[Group('posix')]
  public function testMainWritesExecutableFile(): void {
    $this->capture(fn(): int => main(['build.php'], $this->dir));

    $this->assertSame(0755, fileperms($this->dir . '/install.php') & 0777);
  }

  #[DataProvider('dataProviderMainChecks')]
  public function testMainChecks(?string $installer, int $expected_exit_code, string $expected_output): void {
    if ($installer !== NULL) {
      File::dump($this->dir . '/install.php', $installer === 'build' ? build($this->dir . '/src') : $installer);
    }

    $before = File::exists($this->dir . '/install.php') ? File::read($this->dir . '/install.php') : NULL;

    $output = $this->capture(fn() => $this->assertSame($expected_exit_code, main(['build.php', '--check'], $this->dir)));

    $this->assertSame($expected_output . "\n", $output);
    $this->assertSame($before, File::exists($this->dir . '/install.php') ? File::read($this->dir . '/install.php') : NULL, 'The check writes nothing.');
  }

  public static function dataProviderMainChecks(): \Iterator {
    $stale = 'install.php is not the build of src/. Run "php .eddy/installer/build.php" and commit the result.';

    yield 'build' => ['build', 0, 'install.php is the build of src/.'];
    yield 'changed file' => ['<?php // Edited by hand.', 1, $stale];
    yield 'missing file' => [NULL, 1, $stale];
  }

  #[DataProvider('dataProviderMainFails')]
  public function testMainFails(array $argv, SerializableClosure $prepare, string $expected): void {
    self::cu($prepare)($this->dir . '/src');

    $output = $this->capture(fn() => $this->assertSame(1, main($argv, $this->dir)));

    $this->assertSame($expected . "\n", $output);
    $this->assertFalse(File::exists($this->dir . '/install.php'), 'A failed build writes nothing.');
  }

  public static function dataProviderMainFails(): \Iterator {
    $none = self::cw(fn(string $src): null => NULL);
    $missing = self::cw(fn(string $src) => File::remove($src . '/main.php'));

    yield 'unknown argument' => [['build.php', '--force'], $none, 'Error: Unknown argument "--force". Pass no argument to build, or --check to check the build.'];
    yield 'unknown argument after --check' => [['build.php', '--check', 'extra'], $none, 'Error: Unknown argument "extra". Pass no argument to build, or --check to check the build.'];
    yield 'build error' => [['build.php'], $missing, 'Error: src/main.php is missing.'];
    yield 'build error on check' => [['build.php', '--check'], $missing, 'Error: src/main.php is missing.'];
  }

}
