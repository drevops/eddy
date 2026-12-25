<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Tests\Functional;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Installer\Tests\Traits\GitTrait;
use Symfony\Component\Process\Process;

/**
 * Tests the update of a project that an earlier release generated.
 */
final class UpdateTest extends FunctionalTestCase {

  use GitTrait;

  /**
   * A release that shipped the tool configuration files to projects.
   */
  protected const string RELEASE = '5.4.0';

  /**
   * The checksum of the release's installer, from its 'SHA256SUMS'.
   */
  protected const string RELEASE_SHA256 = '872cb5317724828cbffc041fb40ae322b714ae5e8bf31d626e5d72c0875cd5a8';

  public function testUpdateFromRelease(): void {
    $project = self::$tmp . '/project';
    $this->installRelease($project);

    File::dump($project . '/src/Heron.php', "<?php\n");
    File::dump($project . '/blue_heron.module', "<?php\n\n// Own hooks.\n");
    File::dump($project . '/scripts/start-queue.sh', "#!/usr/bin/env bash\n");
    File::append($project . '/.editorconfig', "\n[*.own]\nindent_size = 3\n");
    File::append($project . '/README.md', "\nOwn footer.\n\n## Usage\n\nOwn section.\n");
    self::gitInit($project, ['--initial-branch=1.x']);
    self::gitRun($project, ['add', '--all']);
    self::gitRun($project, ['commit', '--quiet', '-m', 'Updated scaffold to ' . self::RELEASE . '.']);

    $archive = self::$tmp . '/eddy.tar.gz';
    (new Process(['git', 'archive', '--format=tar.gz', '--prefix=eddy/', '--output=' . $archive, 'HEAD'], self::rootDir()))->mustRun();
    File::copy(self::builtInstallerPath(), $project . '/install.php');

    $this->processCwd = $project;
    $this->processRun('php', ['install.php'], [], ['INSTALL_TEMPLATE_ARCHIVE' => $archive]);

    $this->assertProcessSuccessful();
    $this->assertProcessOutputContains(['removed 7 (.npmrc, composer.dev.json', self::RELEASE . '. Its file list is not verified', 'Removed this installer', 'Replaced your changes in:', '  - .editorconfig', '  - README.md', 'Blue Heron (blue_heron) is updated.']);

    $changes = explode("\n", self::gitRun($project, ['status', '--porcelain', '--untracked-files=all']));
    $deleted = array_values(array_filter(array_map(static fn(string $line): string => preg_match('/^ ?D (.+)$/', $line, $matches) === 1 ? $matches[1] : '', $changes)));

    // The tools that the project was installed without had no file to remove.
    $this->assertSame(['.npmrc', 'composer.dev.json', 'jest.config.js', 'package-lock.json', 'package.json', 'phpcs.xml', 'phpunit.xml'], $deleted);

    foreach (['.eddy-update', 'install.php', 'Makefile', 'rector.php', '.github/workflows/audit.yml'] as $path) {
      $this->assertFileDoesNotExist($project . '/' . $path);
    }

    $this->assertFileExists($project . '/.ahoy.yml');
    $this->assertStringContainsString('M scripts/eddy-tooling', implode("\n", $changes));
    $this->assertStringContainsString("## Usage\n\nOwn section.\n", File::read($project . '/README.md'));
    $this->assertStringNotContainsString('Own footer.', File::read($project . '/README.md'));
    $this->assertStringNotContainsString('*.own', File::read($project . '/.editorconfig'));

    $own = self::gitRun($project, ['status', '--porcelain', '--', 'src', 'tests', 'config', 'css', 'js', 'composer.json', 'logo.png', 'blue_heron.*', 'scripts/start-queue.sh']);
    $this->assertSame('', $own, 'The code of the extension changes.');
    $this->assertSame('1', self::gitRun($project, ['rev-list', '--count', 'HEAD']), 'The update commits.');
  }

  public function testUpdateRefusesUncommittedChanges(): void {
    $project = self::$tmp . '/project';
    File::dump($project . '/blue_heron.info.yml', "name: Blue Heron\ntype: module\n");
    File::dump($project . '/scripts/eddy-tooling', '');
    self::gitInit($project);
    self::gitRun($project, ['add', '--all']);
    self::gitRun($project, ['commit', '--quiet', '-m', 'Initial commit.']);
    File::append($project . '/blue_heron.info.yml', "description: Changed\n");
    File::copy(self::builtInstallerPath(), $project . '/install.php');

    $this->processCwd = $project;
    $this->processRun('php', ['install.php']);

    $this->assertProcessFailed();
    $this->assertStringContainsString('The project has uncommitted changes.', $this->processGet()->getOutput() . $this->processGet()->getErrorOutput());
    $this->assertFileExists($project . '/install.php');
  }

  /**
   * Generate a module with the installer of the earlier release.
   *
   * @param string $project
   *   The directory to create.
   */
  protected function installRelease(string $project): void {
    $url = sprintf('https://github.com/drevops/eddy/releases/download/%s/install.php', self::RELEASE);
    $installer = (string) file_get_contents($url);
    $this->assertSame(self::RELEASE_SHA256, hash('sha256', $installer), $url);
    File::dump($project . '/install.php', $installer);

    $this->processCwd = $project;
    $this->processRun('php', ['install.php'], [], [
      'INSTALL_NAME' => 'Blue Heron',
      'INSTALL_MACHINE_NAME' => 'blue_heron',
      'INSTALL_TYPE' => 'module',
      'INSTALL_DRUPAL_VERSION' => '11',
      'INSTALL_COMMAND_WRAPPER' => 'ahoy',
      'INSTALL_TOOLS' => 'phpcs,jest,phpunit,renovate',
      'INSTALL_EXAMPLES' => 'false',
      'INSTALL_DEVCONTAINER' => 'false',
      'INSTALL_REMOVE_SELF' => 'true',
      'INSTALL_PROCEED' => 'true',
    ]);
    $this->assertProcessSuccessful();
  }

}
