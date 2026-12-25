<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Installer\InstallSettings;
use DrevOps\Eddy\Installer\Step\CleanupStep;
use DrevOps\Eddy\Installer\Step\StepInterface;
use DrevOps\Eddy\Installer\Tests\Traits\GitTrait;
use DrevOps\Eddy\Installer\Update\Updater;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

/**
 * Tests the update of a project with small archives in place of the template.
 */
final class UpdaterTest extends UnitTestCase {

  use GitTrait;

  protected function setUp(): void {
    parent::setUp();
    chdir(self::$sut);
    self::envUnsetPrefix('INSTALL_');
  }

  /**
   * @param array<string, string> $committed
   * @param array<string, string> $changed
   */
  #[DataProvider('dataProviderRefuses')]
  public function testRefuses(bool $init, array $committed, array $changed, string $expected): void {
    if ($init) {
      self::gitInit(self::$sut);
    }

    if ($committed !== []) {
      self::commitFiles($committed);
    }

    self::dumpFiles(self::$sut, $changed);

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage($expected);

    new Updater(self::$sut, self::installerPath());
  }

  public static function dataProviderRefuses(): \Iterator {
    $not_repository = 'The project is not the root of a git repository with a commit.';
    $project = ['acme.info.yml' => 'name: Acme', 'README.md' => 'Acme'];

    yield 'no repository' => [FALSE, [], $project, $not_repository];
    yield 'no commit' => [TRUE, [], $project, $not_repository];
    yield 'changed file' => [TRUE, $project, ['README.md' => 'Changed'], "The project has uncommitted changes. Commit or stash them, then run the update again:\n M README.md"];
    yield '2 info files' => [TRUE, $project + ['other.info.yml' => ''], [], 'Expected 1 .info.yml file in the project root, found 2'];
  }

  public function testRefusesDirectoryBelowRepositoryRoot(): void {
    self::gitInit(self::$sut);
    self::commitFiles(['docs/acme.info.yml' => '']);
    chdir(self::$sut . '/docs');

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('The project is not the root of a git repository');

    new Updater(self::$sut . '/docs', self::installerPath());
  }

  public function testApply(): void {
    $own = [
      'acme.info.yml' => 'own',
      'acme.services.yml' => 'own',
      'composer.json' => 'own',
      'logo.png' => 'own',
      'src/Acme.php' => 'own',
      'tests/src/Unit/AcmeTest.php' => 'own',
      'config/schema/acme.schema.yml' => 'own',
      'css/acme.css' => 'own',
      'js/acme.js' => 'own',
      'docs/notes.md' => 'own',
      'LICENSE.txt' => 'own',
      'RELEASING.md' => 'old',
      'phpcs.xml' => 'old',
      'old/deep/file.txt' => 'old',
      'README.md' => 'old',
      'scripts/eddy-tooling' => 'old',
    ];
    self::gitInit(self::$sut);
    self::commitFiles($own, 'Updated scaffold to 5.0.0.');
    self::dumpFiles(self::$sut, ['notes.txt' => 'untracked', 'ignored/phpcs.xml' => 'untracked', 'dropped-untracked.txt' => 'untracked']);

    // 'src/Removed.php' is the extension's own path, so it stays removed.
    $release = array_fill_keys(['acme.info.yml', 'acme.module', 'composer.json', 'logo.png', 'src/Acme.php', 'src/Removed.php', 'tests/src/Unit/AcmeTest.php', 'css/acme.css', 'README.md', 'scripts/eddy-tooling', '.github/workflows/new.yml'], 'new');
    $installed = array_fill_keys(['README.md', 'LICENSE.txt', 'RELEASING.md', 'phpcs.xml', 'old/deep/file.txt', 'src/Acme.php', 'dropped-untracked.txt', 'never-kept.txt', 'scripts/eddy-tooling'], 'old');

    $updater = $this->updater($release, $installed);
    $message = $updater->apply(self::settings());

    $this->assertSame('Wrote 3 files and removed 2 (old/deep/file.txt, phpcs.xml). Updated from 5.0.0. Its file list is not verified, so check the removed files.', $message);

    foreach (['README.md', 'scripts/eddy-tooling', '.github/workflows/new.yml'] as $file) {
      $this->assertSame('new', File::read(self::$sut . '/' . $file), $file);
    }

    foreach (['phpcs.xml', 'old', 'src/Removed.php', 'acme.module', 'never-kept.txt'] as $file) {
      $this->assertFileDoesNotExist(self::$sut . '/' . $file);
    }

    foreach (array_keys($own, 'own', TRUE) as $file) {
      $this->assertSame('own', File::read(self::$sut . '/' . $file), $file);
    }

    $this->assertSame('old', File::read(self::$sut . '/RELEASING.md'), 'A file that only the template has the name of stays.');

    foreach (['notes.txt', 'ignored/phpcs.xml', 'dropped-untracked.txt'] as $file) {
      $this->assertSame('untracked', File::read(self::$sut . '/' . $file), $file);
    }

    $this->assertSame('', self::gitRun(self::$sut, ['diff', '--cached', '--name-only']), 'The update stages nothing.');
    $this->assertSame('1', self::gitRun(self::$sut, ['rev-list', '--count', 'HEAD']), 'The update commits nothing.');
  }

  /**
   * @param array<string, mixed> $answers
   */
  #[DataProvider('dataProviderRenderRefusesOtherExtension')]
  public function testRenderRefusesOtherExtension(array $answers, string $expected): void {
    self::gitInit(self::$sut);
    self::commitFiles(['acme.info.yml' => "type: module\n"]);
    $updater = $this->updater(['README.md' => 'new'], []);

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage($expected);

    $updater->render(new CleanupStep(), self::settings($answers));
  }

  public static function dataProviderRenderRefusesOtherExtension(): \Iterator {
    yield 'machine name' => [['machine_name' => 'other'], 'An update can not change the machine name of the extension from "acme" to "other".'];
    yield 'type' => [['type' => 'theme'], 'An update can not change the type of the extension from "module" to "theme".'];
  }

  public function testApplyRefusesLateChanges(): void {
    self::gitInit(self::$sut);
    self::commitFiles(['acme.info.yml' => '', 'README.md' => 'old']);
    $updater = $this->updater(['README.md' => 'new'], []);
    File::dump(self::$sut . '/README.md', 'edited');

    try {
      $updater->apply(self::settings());
      $this->fail('The update overwrites an uncommitted change.');
    }
    catch (\Exception $exception) {
      $this->assertStringContainsString('The project has uncommitted changes.', $exception->getMessage());
    }

    $this->assertSame('edited', File::read(self::$sut . '/README.md'));
  }

  #[DataProvider('dataProviderRefusesHiddenChanges')]
  public function testRefusesHiddenChanges(string $flag): void {
    self::gitInit(self::$sut);
    self::commitFiles(['acme.info.yml' => '', 'README.md' => 'committed']);
    self::gitRun(self::$sut, ['update-index', $flag, 'README.md']);
    File::dump(self::$sut . '/README.md', 'edited');

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('Git hides changes to files that the project marks as assume-unchanged or skip-worktree: README.md.');

    new Updater(self::$sut, self::installerPath());
  }

  public static function dataProviderRefusesHiddenChanges(): \Iterator {
    yield 'assume-unchanged' => ['--assume-unchanged'];
    yield 'skip-worktree' => ['--skip-worktree'];
  }

  public function testRefusesExistingScratchDirectory(): void {
    self::gitInit(self::$sut);
    self::commitFiles(['acme.info.yml' => '']);
    $updater = new Updater(self::$sut, self::installerPath());
    $notes = self::$sut . '/' . Updater::SCRATCH_DIR . '/notes.txt';
    File::dump($notes, 'own');

    foreach ([static fn(): Updater => new Updater(self::$sut, self::installerPath()), static fn(): int => $updater->run(static function () use ($updater): int {
      $updater->download('missing.tar.gz', NULL);

      return 0;
    })] as $update) {
      try {
        $update();
        $this->fail('The update takes over a directory it did not create.');
      }
      catch (\Exception $exception) {
        $this->assertStringContainsString('The update needs the .eddy-update path, which already exists.', $exception->getMessage());
      }

      $this->assertSame('own', File::read($notes));
    }
  }

  /**
   * @param array<string, mixed> $answers
   * @param array<int, string> $expected_removed
   */
  #[DataProvider('dataProviderApplyTurnsOff')]
  public function testApplyTurnsOff(array $answers, array $expected_removed): void {
    $files = ['.ahoy.yml', 'Makefile', 'renovate.json', 'tests/src/FunctionalJavascript/AcmeTest.php', 'AGENTS.md', 'CLAUDE.md', '.claude/settings.json', '.devcontainer/devcontainer.json', 'scripts/start-example.sh'];
    self::gitInit(self::$sut);
    self::commitFiles(['acme.info.yml' => ''] + array_fill_keys($files, ''));

    $updater = $this->updater(['README.md' => 'new'], []);
    $updater->apply(self::settings($answers));

    $this->assertSame($expected_removed, array_values(array_filter($files, static fn(string $file): bool => !File::exists(self::$sut . '/' . $file))));
  }

  public static function dataProviderApplyTurnsOff(): \Iterator {
    yield 'nothing' => [[], []];
    yield 'command wrapper' => [['command_wrapper' => ['ahoy']], ['Makefile']];
    yield 'tool' => [['tools' => ['functional_javascript']], ['renovate.json']];
    yield 'tool with files of the extension' => [['tools' => ['renovate']], []];
    yield 'agent files' => [['agents' => FALSE], ['AGENTS.md', 'CLAUDE.md', '.claude/settings.json']];
    yield 'dev container' => [['devcontainer' => FALSE], ['.devcontainer/devcontainer.json']];
    yield 'example scripts' => [['examples' => FALSE], ['scripts/start-example.sh']];
  }

  /**
   * A project without agent files can hold its own 'CLAUDE.md'.
   */
  public function testApplyKeepsFilesOfAnswersAlreadyOff(): void {
    self::gitInit(self::$sut);
    self::commitFiles(['acme.info.yml' => '', 'CLAUDE.md' => 'own']);

    $this->updater(['README.md' => 'new'], [])->apply(self::settings(['agents' => FALSE]));

    $this->assertSame('own', File::read(self::$sut . '/CLAUDE.md'));
  }

  public function testApplyRefusesToOverwriteUntrackedFile(): void {
    self::gitInit(self::$sut);
    self::commitFiles(['acme.info.yml' => '', 'README.md' => 'old', 'phpcs.xml' => 'old'], 'Updated scaffold to 5.0.0.');
    self::dumpFiles(self::$sut, ['LICENSE' => 'mine', 'SECURITY.md' => 'new']);

    $updater = $this->updater(['README.md' => 'new', 'LICENSE' => 'new', 'SECURITY.md' => 'new'], ['phpcs.xml' => 'old']);

    try {
      $updater->apply(self::settings());
      $this->fail('The update overwrites an untracked file.');
    }
    catch (\Exception $exception) {
      $this->assertStringContainsString('The update would overwrite paths that git can not restore: LICENSE.', $exception->getMessage());
    }

    $this->assertSame('mine', File::read(self::$sut . '/LICENSE'));
    $this->assertSame('old', File::read(self::$sut . '/README.md'));
    $this->assertFileExists(self::$sut . '/phpcs.xml');
  }

  public function testApplyRefusesFileInPlaceOfDirectory(): void {
    self::gitInit(self::$sut);
    self::commitFiles(['acme.info.yml' => '', 'phpcs.xml' => 'old'], 'Updated scaffold to 5.0.0.');
    self::dumpFiles(self::$sut, ['.github' => 'mine']);

    $updater = $this->updater(['.github/workflows/test.yml' => 'new', '.github/workflows/audit.yml' => 'new'], ['phpcs.xml' => 'old']);

    try {
      $updater->apply(self::settings());
      $this->fail('The update writes below a file.');
    }
    catch (\Exception $exception) {
      $this->assertStringContainsString('The update would overwrite paths that git can not restore: .github.', $exception->getMessage());
    }

    $this->assertSame('mine', File::read(self::$sut . '/.github'));
    $this->assertFileExists(self::$sut . '/phpcs.xml');
  }

  #[DataProvider('dataProviderApplyKeepsDroppedFiles')]
  public function testApplyKeepsDroppedFiles(string $subject, string $expected): void {
    self::gitInit(self::$sut);
    self::commitFiles(['acme.info.yml' => '', 'phpcs.xml' => 'old'], $subject);

    $updater = $this->updater(['README.md' => 'new'], NULL);
    $message = $updater->apply(self::settings());

    $this->assertStringContainsString($expected, $message);
    $this->assertSame([], $updater->replaced());
    $this->assertFileExists(self::$sut . '/phpcs.xml');
    $this->assertSame('new', File::read(self::$sut . '/README.md'));
  }

  public static function dataProviderApplyKeepsDroppedFiles(): \Iterator {
    yield 'unknown release' => ['Initial commit.', 'The installed release is unknown, so files that later releases dropped stay, and the files with changes that the update replaced are not listed.'];
    yield 'archive that is gone' => ['Updated scaffold to 5.0.0.', 'Files that later releases dropped stay, and the files with changes that the update replaced are not listed: Unable to download the template from'];
  }

  /**
   * @param array<string, string> $own
   * @param array<string, string> $installed
   * @param array<string, string> $release
   * @param list<string> $expected
   */
  #[DataProvider('dataProviderReplaced')]
  public function testReplaced(array $own, array $installed, array $release, array $expected): void {
    self::gitInit(self::$sut);
    self::commitFiles(['acme.info.yml' => "name: Acme\ntype: module\n"] + $own, 'Updated scaffold to 5.0.0.');

    $updater = $this->updater($release, $installed);
    $this->assertSame([], $updater->replaced());
    $updater->apply(self::settings());

    $this->assertSame($expected, $updater->replaced());
  }

  public static function dataProviderReplaced(): \Iterator {
    $readme = "Header\n\n---\n\nAcme solves a problem for someone.\n\n## Features\n\nYour first feature\n";
    $workflow = '.github/workflows/test.yml';

    yield 'untouched file' => [['a.txt' => 'old'], ['a.txt' => 'old'], ['a.txt' => 'new'], []];
    yield 'rendered file' => [['a.txt' => 'Acme'], ['a.txt' => 'Your Extension'], ['a.txt' => 'new'], []];
    yield 'line endings' => [['a.txt' => "old\r\n"], ['a.txt' => "old\n"], ['a.txt' => 'new'], []];
    yield 'changed files' => [['a.txt' => 'own', 'b/c.txt' => 'own', 'd.txt' => 'old'], ['a.txt' => 'old', 'b/c.txt' => 'old', 'd.txt' => 'old'], ['a.txt' => 'new', 'b/c.txt' => 'new', 'd.txt' => 'new'], ['a.txt', 'b/c.txt']];
    yield 'change that the release has too' => [['a.txt' => 'new'], ['a.txt' => 'old'], ['a.txt' => 'new'], []];
    yield 'file that the installed release lacks' => [['a.txt' => 'own'], [], ['a.txt' => 'new'], ['a.txt']];
    yield 'file of the extension' => [['src/A.php' => 'own'], ['src/A.php' => 'old'], ['src/A.php' => 'new'], []];
    yield 'file that the release adds' => [[], [], ['a.txt' => 'new'], []];
    yield 'majors of the project' => [[$workflow => "drupal-version: 11\n"], [$workflow => "#;< DRUPAL_10\ndrupal-version: 10\n#;> DRUPAL_10\n#;< DRUPAL_11\ndrupal-version: 11\n#;> DRUPAL_11\n#;< DRUPAL_12\ndrupal-version: 12\n#;> DRUPAL_12\n"], [$workflow => 'new'], []];
    yield 'branches of the project' => [[$workflow => "on:\n  push:\n    branches:\n      - 2.x\n"], [$workflow => "on:\n  push:\n    branches:\n      - main\n"], [$workflow => 'new'], []];
    yield 'untouched README' => [['README.md' => $readme], ['README.md' => $readme], ['README.md' => 'new'], []];
    yield 'README with a kept section' => [['README.md' => str_replace('Your first feature', 'Counts.', $readme)], ['README.md' => $readme], ['README.md' => $readme . "\n## New\n\nNew\n"], []];
    yield 'README with a replaced header' => [['README.md' => str_replace('Header', 'Own', $readme)], ['README.md' => $readme], ['README.md' => $readme], ['README.md']];
    yield 'README with the header of the release' => [['README.md' => str_replace('Header', 'New', $readme)], ['README.md' => $readme], ['README.md' => str_replace('Header', 'New', $readme) . "\n## New\n\nNew\n"], []];
    yield 'README without a section that the release dropped' => [['README.md' => $readme], ['README.md' => $readme . "\n## Dropped\n\nText\n"], ['README.md' => $readme . "\n## New\n\nNew\n"], []];
    yield 'README without a section that the release brings back' => [['README.md' => $readme], ['README.md' => $readme . "\n## Back\n\nText\n"], ['README.md' => $readme . "\n## Back\n\nText\n"], ['README.md']];
    yield 'README that the installed release lacks' => [['README.md' => 'own'], [], ['README.md' => 'new'], ['README.md']];
  }

  public function testApplyKeepsReadmeSections(): void {
    $readme = "Header\n\n---\n\nAcme solves a problem for someone.\n\n## Features\n\nYour first feature\n";
    self::gitInit(self::$sut);
    self::commitFiles(['acme.info.yml' => '', 'README.md' => str_replace('Your first feature', 'Counts.', $readme)]);

    $this->updater(['README.md' => str_replace('Header', 'New', $readme)], [])->apply(self::settings());

    $this->assertSame("New\n\n---\n\nAcme solves a problem for someone.\n\n## Features\n\nCounts.\n", File::read(self::$sut . '/README.md'));
  }

  /**
   * A step would write through a link to a file outside the scratch directory.
   */
  #[DataProvider('dataProviderApplyRefusesLinksOfInstalledRelease')]
  public function testApplyRefusesLinksOfInstalledRelease(bool $is_symbolic): void {
    $outside = self::$tmp . '/outside.md';
    $link = self::$tmp . '/installed/eddy/docs/link.md';
    File::dump($outside, 'Your Extension');
    File::mkdir(dirname($link));

    if ($is_symbolic) {
      symlink($outside, $link);
    }
    else {
      // Tar stores a hard link only when it archives both names.
      link($outside, $link);
      link($outside, self::$tmp . '/installed/eddy/other.md');
    }

    self::gitInit(self::$sut);
    self::commitFiles(['acme.info.yml' => '', 'README.md' => 'own', 'phpcs.xml' => 'old'], 'Updated scaffold to 5.0.0.');

    $updater = $this->updater(['README.md' => 'new'], ['phpcs.xml' => 'old']);
    $message = $updater->apply(self::settings());

    $this->assertStringContainsString('are not listed: The template from ', $message);
    $this->assertStringContainsString('holds links', $message);
    $this->assertSame([], $updater->replaced());
    $this->assertFileExists(self::$sut . '/phpcs.xml');
    $this->assertSame('new', File::read(self::$sut . '/README.md'));
    $this->assertSame('Your Extension', File::read($outside));
  }

  public static function dataProviderApplyRefusesLinksOfInstalledRelease(): \Iterator {
    yield 'symbolic link' => [TRUE];
    yield 'hard link' => [FALSE];
  }

  public function testApplyReportsFailedRender(): void {
    self::gitInit(self::$sut);
    self::commitFiles(['acme.info.yml' => '', 'a.txt' => 'own', 'renovate.json' => '{}'], 'Updated scaffold to 5.0.0.');

    $updater = $this->updater(['a.txt' => 'new'], ['a.txt' => 'old', 'renovate.json' => '{', 'phpcs.xml' => 'old']);
    $message = $updater->apply(self::settings());

    $this->assertStringContainsString('Updated from 5.0.0.', $message);
    $this->assertStringContainsString('are not listed, because that release can not be rendered: ', $message);
    $this->assertSame([], $updater->replaced());
    $this->assertSame('new', File::read(self::$sut . '/a.txt'));
    $this->assertSame(File::realpath(self::$sut), File::realpath(File::cwd()));
  }

  public function testRender(): void {
    self::gitInit(self::$sut);
    self::commitFiles(['acme.info.yml' => '']);
    $updater = $this->updater(['README.md' => 'new'], []);

    $step = new class() implements StepInterface {

      public function label(): string {
        return 'Failing';
      }

      public function run(InstallSettings $settings): string {
        throw new \RuntimeException(basename(File::cwd()));
      }

    };

    try {
      $updater->render($step, self::settings());
      $this->fail('The exception of the step is lost.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('release', $exception->getMessage(), 'The step runs in the scratch directory.');
    }

    $this->assertSame(File::realpath(self::$sut), File::realpath(File::cwd()), 'A failed step returns to the project.');
  }

  public function testRunRemovesScratchDirectory(): void {
    self::gitInit(self::$sut);
    self::commitFiles(['acme.info.yml' => '']);
    $updater = $this->updater(['README.md' => 'new'], []);
    $this->assertDirectoryExists(self::$sut . '/' . Updater::SCRATCH_DIR);

    try {
      $updater->run(static fn(): int => throw new \RuntimeException('Failed.'));
      $this->fail('The exception of the update is lost.');
    }
    catch (\RuntimeException) {
      $this->assertDirectoryDoesNotExist(self::$sut . '/' . Updater::SCRATCH_DIR);
    }

    $this->assertSame(1, $updater->run(static fn(): int => 1));
    $this->assertSame('', self::gitRun(self::$sut, ['status', '--porcelain']));
  }

  public function testFinish(): void {
    self::gitInit(self::$sut);
    self::commitFiles(['acme.info.yml' => '', 'SHA256SUMS.asc' => 'own']);
    self::dumpFiles(self::$sut, ['SHA256SUMS' => '', '.artifacts/eddy-release-notes.md' => 'old', 'install.php' => '']);
    $updater = new Updater(self::$sut, self::$sut . '/install.php');

    $this->assertSame('', $updater->finish(FALSE));
    $this->assertFileExists(self::$sut . '/install.php');
    $this->assertFileDoesNotExist(self::$sut . '/SHA256SUMS');
    $this->assertFileDoesNotExist(self::$sut . '/.artifacts/eddy-release-notes.md');
    $this->assertFileExists(self::$sut . '/SHA256SUMS.asc', 'A checksum file that the project tracks stays.');

    $this->assertSame('Removed this installer', $updater->finish(TRUE));
    $this->assertFileDoesNotExist(self::$sut . '/install.php');
  }

  /**
   * Build an updater with a downloaded release.
   *
   * @param array<string, string> $release
   *   The files of the release, keyed by path.
   * @param array<string, string>|null $installed
   *   The files of the installed release, or NULL for an archive that is gone.
   *
   * @return \DrevOps\Eddy\Installer\Update\Updater
   *   The updater.
   */
  protected function updater(array $release, ?array $installed): Updater {
    $archive = $installed === NULL ? self::$tmp . '/missing.tar.gz' : self::archive('installed', $installed + ['placeholder' => '']);

    $updater = new class(self::$sut, self::installerPath(), $archive) extends Updater {

      public function __construct(string $dir, string $installer, protected string $archive) {
        parent::__construct($dir, $installer);
      }

      protected function installedArchive(string $version): string {
        return $this->archive;
      }

    };
    $updater->download(self::archive('release', $release), NULL);

    return $updater;
  }

  /**
   * Build a template archive with 1 top-level directory.
   *
   * @param string $name
   *   The name of the archive.
   * @param array<string, string> $files
   *   The content of each file, keyed by path.
   *
   * @return string
   *   The path of the archive.
   */
  protected static function archive(string $name, array $files): string {
    self::dumpFiles(self::$tmp . '/' . $name . '/eddy', $files);
    (new Process(['tar', '-czf', $name . '.tar.gz', '-C', $name, 'eddy'], self::$tmp))->mustRun();

    return self::$tmp . '/' . $name . '.tar.gz';
  }

  /**
   * Build the settings of an update that turns nothing off.
   *
   * @param array<string, mixed> $answers
   *   The answers to replace, keyed by prompt.
   */
  protected static function settings(array $answers = []): InstallSettings {
    $answers += [
      'name' => 'Acme',
      'machine_name' => 'acme',
      'type' => 'module',
      'drupal_version' => ['11'],
      'command_wrapper' => ['ahoy', 'makefile'],
      'tools' => ['functional_javascript', 'phpcs', 'renovate'],
      'examples' => TRUE,
      'devcontainer' => TRUE,
      'agents' => TRUE,
      'remove_self' => FALSE,
    ];

    return InstallSettings::fromAnswers($answers, ['1.x'], NULL);
  }

  /**
   * Commit files to the repository of the project.
   *
   * @param array<string, string> $files
   *   The content of each file, keyed by path.
   * @param string $subject
   *   The commit subject.
   */
  protected static function commitFiles(array $files, string $subject = 'Initial commit.'): void {
    self::dumpFiles(self::$sut, $files);
    self::gitRun(self::$sut, ['add', '--all']);
    self::gitRun(self::$sut, ['commit', '--quiet', '-m', $subject]);
  }

  /**
   * Write files into a directory.
   *
   * @param string $dir
   *   The directory.
   * @param array<string, string> $files
   *   The content of each file, keyed by path.
   */
  protected static function dumpFiles(string $dir, array $files): void {
    foreach ($files as $file => $content) {
      File::dump($dir . '/' . $file, $content);
    }
  }

}
