<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Installer\Template\Downloader;
use DrevOps\Eddy\Installer\Tests\Traits\GithubApiServerTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests that 'install.php' writes the notes of its release into the project.
 */
final class InstallReleaseNotesTest extends UnitTestCase {

  use GithubApiServerTrait;

  protected function tearDown(): void {
    $this->githubApiStop();
    parent::tearDown();
  }

  #[DataProvider('dataProviderWriteReleaseNotes')]
  public function testWriteReleaseNotes(?string $version, array $responses, string $token, bool $expected, ?string $expected_content, array $expected_requests, string $expected_authorization): void {
    self::envSet('INSTALL_GITHUB_API_URL', $this->githubApiStart($responses));
    $token === '' ? self::envUnset('EDDY_GITHUB_TOKEN') : self::envSet('EDDY_GITHUB_TOKEN', $token);
    $dir = self::$sut . '/project';
    File::mkdir($dir);

    $this->assertSame($expected, (new Downloader($dir, ''))->writeReleaseNotes($version));

    $file = $dir . '/.artifacts/eddy-release-notes.md';

    if ($expected_content === NULL) {
      $this->assertFileDoesNotExist($file);
    }
    else {
      $this->assertSame($expected_content, File::read($file));
    }

    $requests = $this->githubApiRequests();
    $this->assertSame($expected_requests, array_column($requests, 'key'));

    foreach ($requests as $request) {
      $this->assertSame($expected_authorization, $request['authorization']);
    }
  }

  public static function dataProviderWriteReleaseNotes(): \Iterator {
    $release = ['GET repos/drevops/eddy/releases/tags/5.6.0' => [200, ['tag_name' => '5.6.0', 'body' => "## Tasks\r\n\r\nRemove the copies.\r\n"]]];

    $content = "# Eddy 5.6.0\n\n> These notes come from the GitHub API. No signature or checksum covers them, so review each task before you run it.\n\n## Tasks\n\nRemove the copies.\n";

    yield 'release' => ['5.6.0', $release, '', TRUE, $content, ['GET repos/drevops/eddy/releases/tags/5.6.0'], ''];
    yield 'release with a token' => ['5.6.0', $release, 'secret', TRUE, $content, ['GET repos/drevops/eddy/releases/tags/5.6.0'], 'Bearer secret'];
    yield 'development version' => [NULL, $release, '', FALSE, NULL, [], ''];
    yield 'commit after a tag' => ['5.6.0-3-g1a2b3c4', $release, '', FALSE, NULL, [], ''];
    yield 'missing release' => ['5.7.0', $release, '', FALSE, NULL, ['GET repos/drevops/eddy/releases/tags/5.7.0'], ''];
    yield 'release without notes' => ['5.6.0', ['GET repos/drevops/eddy/releases/tags/5.6.0' => [200, ['tag_name' => '5.6.0', 'body' => NULL]]], '', FALSE, NULL, ['GET repos/drevops/eddy/releases/tags/5.6.0'], ''];
  }

}
