<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Installer\Installer;
use DrevOps\Eddy\Installer\Tests\Traits\GitTrait;
use DrevOps\Eddy\Installer\Update\Updater;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Process\Process;

/**
 * Tests the update flow of 'install.php' in the root of a project.
 *
 * Every test runs in its own process, so an unanswered prompt takes its
 * default instead of reading the terminal. 'INSTALL_REMOVE_SELF' is always
 * 'false', since the installer is the source in the repository.
 */
#[RunTestsInSeparateProcesses]
final class UpdateMainTest extends UnitTestCase {

  use GitTrait;

  protected function setUp(): void {
    parent::setUp();
    chdir(self::$sut);
    self::envUnsetPrefix('INSTALL_');
    self::envUnset('EDDY_GITHUB_TOKEN');

    $archive = self::$tmp . '/eddy.tar.gz';
    (new Process(['git', 'archive', '--format=tar.gz', '--prefix=eddy/', '--output=' . $archive, 'HEAD'], self::rootDir()))->mustRun();
    self::envSetMultiple(['INSTALL_TEMPLATE_ARCHIVE' => $archive, 'INSTALL_REMOVE_SELF' => 'false']);
  }

  public function testUpdate(): void {
    $this->install(['INSTALL_NAME' => 'Blue Heron', 'INSTALL_TYPE' => 'theme', 'INSTALL_DRUPAL_VERSION' => '11', 'INSTALL_COMMAND_WRAPPER' => 'makefile', 'INSTALL_TOOLS' => 'phpcs,renovate', 'INSTALL_RENOVATE_AUTOMERGE' => 'false', 'INSTALL_RENOVATE_MINIMUM_RELEASE_AGE' => '3 days', 'INSTALL_AGENTS' => 'false', 'INSTALL_SECURITY_EMAIL' => 'jane@acme.org', 'INSTALL_BRANCHES' => '2.x', 'INSTALL_GITHUB_REPOSITORY' => 'acme/heron']);
    self::gitRun(self::$sut, ['remote', 'add', 'origin', 'https://github.com/acme/heron.git']);

    File::dump(self::$sut . '/README.md', 'Changed');
    File::dump(self::$sut . '/blue_heron.theme', 'Changed');
    self::gitRun(self::$sut, ['commit', '--quiet', '--all', '-m', 'Changed files.']);
    // A token in the environment opens no GitHub setup in an update.
    self::envSet('EDDY_GITHUB_TOKEN', 'secret');

    $output = $this->capture(fn() => $this->assertSame(0, (new Installer())->run(['install.php'])));

    $this->assertStringContainsString('Eddy - Drupal extension scaffold update', $output);
    $this->assertStringContainsString('Blue Heron (blue_heron) is updated.', $output);
    $this->assertStringContainsString('1. Review: git status && git diff', $output);
    $this->assertStringContainsString('2. Build: make build', $output);
    $this->assertStringContainsString('https://eddy.drevops.com/updating', $output);
    $this->assertStringNotContainsString('Configure the GitHub repository', $output);
    $this->assertStringNotContainsString('git init', $output);
    $this->assertStringNotContainsString('Replaced your changes', $output);

    // The answers of the project render every template file as it was.
    $this->assertSame('M README.md', self::gitRun(self::$sut, ['status', '--porcelain']));
    $this->assertSame('', self::gitRun(self::$sut, ['diff', 'HEAD~1', '--name-only', '--', 'README.md']));
    $this->assertSame('Changed', File::read(self::$sut . '/blue_heron.theme'));
  }

  public function testUpdateListsReplacedChanges(): void {
    $this->install(['INSTALL_NAME' => 'Blue Heron']);
    File::append(self::$sut . '/.gitattributes', "docs export-ignore\n");
    File::replaceContentInFile(self::$sut . '/README.md', '**Blue Heron** solves a problem for someone.', '**Blue Heron** counts herons.');
    self::gitRun(self::$sut, ['commit', '--quiet', '--all', '-m', 'Changed files.']);

    // The archive of the release stands in for the one of the installed one.
    $installer = new class() extends Installer {

      public function update(string $dir): int {
        $updater = new class($dir, self::file()) extends Updater {

          protected function installedArchive(string $version): string {
            return (string) getenv('INSTALL_TEMPLATE_ARCHIVE');
          }

        };

        return $updater->run(fn(): int => $this->install(updater: $updater));
      }

    };
    self::envSet('INSTALL_INSTALLED_VERSION', '5.0.0');

    $output = $this->capture(fn() => $this->assertSame(0, $installer->update(self::$sut)));

    $this->assertMatchesRegularExpression('/Replaced your changes in:\V*\R\V*  - \.gitattributes\V*\R\V*Bring back the lines/', $output);
    $this->assertStringNotContainsString('- README.md', $output);
  }

  public function testUpdateWithOverride(): void {
    $this->install(['INSTALL_NAME' => 'Blue Heron', 'INSTALL_COMMAND_WRAPPER' => 'ahoy', 'INSTALL_TOOLS' => 'phpcs']);
    self::envSetMultiple(['INSTALL_COMMAND_WRAPPER' => 'makefile', 'INSTALL_TOOLS' => 'phpcs,pr_template']);

    $this->capture(fn() => $this->assertSame(0, (new Installer())->run(['install.php'])));

    $this->assertFileDoesNotExist(self::$sut . '/.ahoy.yml');
    $this->assertFileExists(self::$sut . '/Makefile');
    $this->assertFileExists(self::$sut . '/.github/PULL_REQUEST_TEMPLATE.md');
  }

  public function testUpdateKeepsDefaultBranch(): void {
    $this->install(['INSTALL_NAME' => 'Blue Heron', 'INSTALL_BRANCHES' => '2.x']);
    self::gitRun(self::$sut, ['branch', '--move', 'main']);
    self::envSet('INSTALL_DEFAULT_BRANCH', '1.x');

    $output = $this->capture(fn() => $this->assertSame(0, (new Installer())->run(['install.php'])));

    $this->assertSame('main', self::gitRun(self::$sut, ['branch', '--format=%(refname:short)']));
    $this->assertStringNotContainsString('default branch', strtolower($output));
    $this->assertSame('', self::gitRun(self::$sut, ['status', '--porcelain']));
  }

  /**
   * @param array<string, string> $env
   */
  #[DataProvider('dataProviderUpdateAborts')]
  public function testUpdateAborts(array $env, string $expected): void {
    $this->install(['INSTALL_NAME' => 'Blue Heron']);
    self::envSetMultiple($env);

    $output = $this->capture(fn() => $this->assertSame(1, (new Installer())->run(['install.php'])));

    $this->assertStringContainsString($expected, $output);
    $this->assertSame('', self::gitRun(self::$sut, ['status', '--porcelain', '--ignored']), 'The project is left as it was.');
    $this->assertDirectoryDoesNotExist(self::$sut . '/' . Updater::SCRATCH_DIR);
  }

  public static function dataProviderUpdateAborts(): \Iterator {
    yield 'declined' => [['INSTALL_PROCEED' => 'false'], 'Cancelled.'];
    yield 'checksum mismatch' => [['INSTALL_TEMPLATE_ARCHIVE_SHA256' => str_repeat('0', 64)], 'Failed.'];
  }

  public function testUpdateUnsupportedVersion(): void {
    $this->install(['INSTALL_NAME' => 'Blue Heron', 'INSTALL_DRUPAL_VERSION' => '11']);
    $workflow = self::$sut . '/.github/workflows/test.yml';
    File::append($workflow, "# The matrix of another job.\n#\n  - drupal-version: 10\n");
    self::gitRun(self::$sut, ['commit', '--quiet', '--all', '-m', 'Added Drupal 10.']);

    $output = $this->capture(fn() => $this->assertSame(0, (new Installer())->run(['install.php'])));

    $this->assertStringContainsString('This release does not support Drupal 10', $output);
    $this->assertStringNotContainsString('drupal-version: 10', File::read($workflow));
  }

  public function testUpdateOnlyUnsupportedVersion(): void {
    File::dump(self::$sut . '/acme.info.yml', '');
    File::dump(self::$sut . '/scripts/eddy-tooling', '');
    File::dump(self::$sut . '/.github/workflows/test.yml', '- drupal-version: 10');
    $this->commit();

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('This release does not support Drupal 10, the only version that the project targets. Set INSTALL_DRUPAL_VERSION');

    (new Installer())->run(['install.php']);
  }

  /**
   * Install a project in the empty directory and commit it.
   *
   * @param array<string, string> $env
   *   The answers, which are unset after the installation.
   */
  protected function install(array $env): void {
    self::envSetMultiple($env);
    $this->capture(fn() => $this->assertSame(0, (new Installer())->run(['install.php'])));

    foreach (array_keys($env) as $name) {
      self::envUnset($name);
    }

    $this->commit();
  }

  protected function commit(): void {
    self::gitInit(self::$sut, ['--initial-branch=2.x']);
    self::gitRun(self::$sut, ['add', '--all']);
    self::gitRun(self::$sut, ['commit', '--quiet', '-m', 'Initial commit.']);
  }

}
