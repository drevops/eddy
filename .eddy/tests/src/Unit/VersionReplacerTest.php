<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Tests\Traits\VersionReplacerTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the replacer that the install snapshots go through.
 *
 * A value that the replacer leaves in a fixture fails the snapshot as soon as
 * Renovate or an upstream release moves it.
 */
#[Group('p0')]
final class VersionReplacerTest extends UnitTestCase {

  use VersionReplacerTrait;

  #[DataProvider('dataProviderReplace')]
  public function testReplace(string $content, string $expected): void {
    self::versionReplacer()->replace($content);

    $this->assertSame($expected, $content);
  }

  public static function dataProviderReplace(): \Iterator {
    yield 'image digest on a named tag' => [
      'image: selenium/standalone-chromium:latest@sha256:15e4837078779917bc81dc3815019e0f955e31ac09bd43b07a523d78e7808b46',
      'image: selenium/standalone-chromium:latest@__HASH__',
    ];

    yield 'image digest on a version tag' => [
      'image: ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0@sha256:63b48b7cfab51ae3604bd11f83d62146961f707bebbce4f98ac542e0be29b645',
      'image: ghcr.io/drevops/eddy-devcontainer-php8.3:__VERSION__@__HASH__',
    ];

    yield 'image digest without a tag' => [
      'FROM mcr.microsoft.com/devcontainers/php@sha256:63b48b7cfab51ae3604bd11f83d62146961f707bebbce4f98ac542e0be29b645',
      'FROM mcr.microsoft.com/devcontainers/php@__HASH__',
    ];

    yield 'image version tag' => [
      'image: ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0',
      'image: ghcr.io/drevops/eddy-devcontainer-php8.3:__VERSION__',
    ];

    yield 'image named tag' => [
      'image: selenium/standalone-chromium:latest',
      'image: selenium/standalone-chromium:latest',
    ];

    yield 'action commit with a version comment' => [
      'uses: actions/checkout@08eba0b27e820071cde6df949e0beb9ba4906955 # v4.3.0',
      'uses: actions/checkout@__HASH__ # __VERSION__',
    ];

    yield 'action version' => [
      'uses: actions/checkout@v4',
      'uses: actions/checkout@__VERSION__',
    ];

    yield 'Ubuntu runner' => [
      'runs-on: ubuntu-26.04',
      'runs-on: ubuntu-__VERSION__',
    ];

    yield 'macOS runner' => [
      'runs-on: macos-15',
      'runs-on: macos-__VERSION__',
    ];

    yield 'Windows runner' => [
      'runs-on: windows-2025',
      'runs-on: windows-__VERSION__',
    ];

    yield 'latest runner' => [
      'runs-on: ubuntu-latest',
      'runs-on: ubuntu-latest',
    ];

    yield 'Node.js version' => [
      'node-version: 22.23.5',
      'node-version: __VERSION__',
    ];

    yield 'SQLite tarball' => [
      'wget https://www.sqlite.org/2024/sqlite-autoconf-3450300.tar.gz && cd /tmp/sqlite-autoconf-3450300',
      'wget https://www.sqlite.org/2024/sqlite-autoconf-__VERSION__.tar.gz && cd /tmp/sqlite-autoconf-__VERSION__',
    ];

    yield 'composer constraint' => [
      '"drupal/sdc_devel": "^1.1",',
      '"drupal/sdc_devel": "__VERSION__",',
    ];

    yield 'composer constraint with a stability flag' => [
      '"palantirnet/drupal-rector": "^1@beta",',
      '"palantirnet/drupal-rector": "__VERSION__",',
    ];

    yield 'composer constraint list of majors' => [
      '"drush/drush": "^12 || ^13 || ^14",',
      '"drush/drush": "__VERSION__",',
    ];

    yield 'composer constraint list of minors' => [
      '"phpunit/phpunit": "^9.6 || ^10.5 || ^11",',
      '"phpunit/phpunit": "__VERSION__",',
    ];

    yield 'composer constraint list with a patch release' => [
      '"jangregor/phpstan-prophecy": "^1.0.2 || ^2",',
      '"jangregor/phpstan-prophecy": "__VERSION__",',
    ];

    yield 'composer constraint list with a stability flag' => [
      '"phpcompatibility/php-compatibility": "^9.3.5 || ^10@alpha",',
      '"phpcompatibility/php-compatibility": "__VERSION__",',
    ];

    yield 'composer constraint range' => [
      '"php": ">=8.3 <9",',
      '"php": "__VERSION__",',
    ];

    yield 'npm engine' => [
      '"node": ">=22",',
      '"node": "__VERSION__",',
    ];

    yield 'license' => [
      '"license": "GPL-2.0-or-later",',
      '"license": "GPL-2.0-or-later",',
    ];

    yield 'address bound to every interface' => [
      'WEBSERVER_HOST: 0.0.0.0',
      'WEBSERVER_HOST: 0.0.0.0',
    ];

    yield 'loopback address' => [
      'if [ "$webserver_host" = "0.0.0.0" ]; then webserver_host=127.0.0.1; fi',
      'if [ "$webserver_host" = "0.0.0.0" ]; then webserver_host=127.0.0.1; fi',
    ];

    yield 'Docker bridge address' => [
      "\$host = PHP_OS_FAMILY === 'Darwin' ? 'host.docker.internal' : '172.17.0.1';",
      "\$host = PHP_OS_FAMILY === 'Darwin' ? 'host.docker.internal' : '172.17.0.1';",
    ];

    yield 'private network address' => [
      'http://192.168.10.20:8080',
      'http://192.168.10.20:8080',
    ];

    yield 'version' => [
      'Requires 1.2.3 or later.',
      'Requires __VERSION__ or later.',
    ];

    yield 'version with a prefix and a suffix' => [
      'Tag v1.2.3-rc.1 and ^4.5.6@beta here',
      'Tag __VERSION__ and __VERSION__ here',
    ];

    yield 'PHP matrix version' => [
      'php-version: 8.3',
      'php-version: 8.3',
    ];

    yield 'Drupal channel' => [
      'drupal-version: 11@beta',
      'drupal-version: 11@beta',
    ];

    yield 'every pattern in 1 file' => [
      implode("\n", [
        'runs-on: ubuntu-26.04',
        'uses: actions/checkout@08eba0b27e820071cde6df949e0beb9ba4906955 # v4.3.0',
        'node-version: 22.23.5',
        'image: selenium/standalone-chromium:latest@sha256:15e4837078779917bc81dc3815019e0f955e31ac09bd43b07a523d78e7808b46',
        'wget https://www.sqlite.org/2024/sqlite-autoconf-3450300.tar.gz',
        '"drush/drush": "^12 || ^13",',
        '"drupal/sdc_devel": "^1.1",',
        'drupal-version: 11.1.0',
        'WEBSERVER_HOST: 0.0.0.0',
        'WEBDRIVER_HOST: 172.17.0.1',
      ]),
      implode("\n", [
        'runs-on: ubuntu-__VERSION__',
        'uses: actions/checkout@__HASH__ # __VERSION__',
        'node-version: __VERSION__',
        'image: selenium/standalone-chromium:latest@__HASH__',
        'wget https://www.sqlite.org/2024/sqlite-autoconf-__VERSION__.tar.gz',
        '"drush/drush": "__VERSION__",',
        '"drupal/sdc_devel": "__VERSION__",',
        'drupal-version: __VERSION__',
        'WEBSERVER_HOST: 0.0.0.0',
        'WEBDRIVER_HOST: 172.17.0.1',
      ]),
    ];
  }

  public function testReplaceVersions(): void {
    $file = self::$tmp . '/.github/workflows/test.yml';
    File::dump($file, "runs-on: ubuntu-26.04\n");

    self::replaceVersions(self::$tmp);

    $this->assertSame("runs-on: ubuntu-__VERSION__\n", File::read($file));
  }

}
