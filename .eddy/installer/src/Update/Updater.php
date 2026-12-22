<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Update;

use DrevOps\Eddy\Installer\InstallSettings;
use DrevOps\Eddy\Installer\Options\CommandWrappers;
use DrevOps\Eddy\Installer\Options\Tools;
use DrevOps\Eddy\Installer\Step\CleanupStep;
use DrevOps\Eddy\Installer\Step\StepInterface;
use DrevOps\Eddy\Installer\Template\Downloader;
use DrevOps\Eddy\Installer\Template\Files;
use DrevOps\Eddy\Installer\Template\Release;
use DrevOps\Eddy\Installer\Utils\Filesystem;
use DrevOps\Eddy\Installer\Utils\Git;

/**
 * Updates an existing project to the release of the installer.
 *
 * The release is rendered in a scratch directory inside the project, so the
 * project changes only once the whole render succeeds.
 */
class Updater {

  /**
   * The scratch directory, relative to the project root.
   */
  public const SCRATCH_DIR = '.eddy-update';

  /**
   * The paths of the extension's own code, apart from its machine name files.
   */
  public const EXTENSION_PATHS = ['composer.json', 'config', 'css', 'js', 'logo.png', 'src', 'tests'];

  /**
   * The answers that the project holds.
   */
  protected InstalledAnswers $installed;

  /**
   * The release that the project was installed from or updated to.
   */
  protected ?string $installedVersion;

  /**
   * The files of the release before the render.
   *
   * @var list<string>
   */
  protected array $templateFiles = [];

  /**
   * Whether this update created the scratch directory.
   */
  protected bool $isScratchCreated = FALSE;

  /**
   * Constructs the object.
   *
   * @param string $dir
   *   The project root, which is the current directory.
   * @param string $installer
   *   The path of the running installer.
   *
   * @throws \Exception
   *   When the project can't be updated.
   */
  public function __construct(
    protected string $dir,
    protected string $installer,
  ) {
    self::assertClean();
    $this->assertScratchFree();
    $this->installed = Discovery::answers();
    $this->installedVersion = Discovery::installedVersion();
  }

  /**
   * Get the answers that the project holds.
   *
   * @return \DrevOps\Eddy\Installer\Update\InstalledAnswers
   *   The answers.
   */
  public function installed(): InstalledAnswers {
    return $this->installed;
  }

  /**
   * Run an update, and remove the scratch directory after it.
   *
   * @param \Closure $update
   *   The update, which returns its exit code.
   *
   * @return int
   *   The exit code of the update.
   */
  public function run(\Closure $update): int {
    try {
      $exit_code = $update();
    }
    finally {
      $this->removeScratch();
    }

    return $exit_code;
  }

  /**
   * Download the template of the release into the scratch directory.
   *
   * @param string $archive
   *   The URL or the path of the archive.
   * @param string|null $sha256
   *   The SHA-256 checksum the archive must match, or NULL to skip the check.
   *
   * @throws \Exception
   *   When the scratch directory exists already or can't be created.
   */
  public function download(string $archive, ?string $sha256): void {
    $this->removeScratch();
    $this->assertScratchFree();

    if (!mkdir($this->scratch())) {
      throw new \Exception(sprintf('Unable to create the directory %s.', self::SCRATCH_DIR));
    }

    $this->isScratchCreated = TRUE;
    (new Downloader($this->scratch(), $this->installer))->download($archive, $sha256);
    $this->templateFiles = self::listFiles($this->scratch());
  }

  /**
   * Run a step of the installation in the scratch directory.
   *
   * @param \DrevOps\Eddy\Installer\Step\StepInterface $step
   *   The step.
   * @param \DrevOps\Eddy\Installer\InstallSettings $settings
   *   The settings of the installation.
   *
   * @return string
   *   The message of the step.
   *
   * @throws \Exception
   *   When the settings change the machine name or the type of the project.
   */
  public function render(StepInterface $step, InstallSettings $settings): string {
    $this->assertSameExtension($settings);
    chdir($this->scratch());

    try {
      return $step->run($settings);
    }
    finally {
      chdir($this->dir);
    }
  }

  /**
   * Write the render over the project.
   *
   * The extension's own code stays as it is. The changes are left uncommitted.
   *
   * @param \DrevOps\Eddy\Installer\InstallSettings $settings
   *   The settings that the render was made with.
   *
   * @return string
   *   What changed.
   *
   * @throws \Exception
   *   When a tracked file has uncommitted changes, or the render would
   *   overwrite a file that git doesn't track. The project is unchanged then.
   */
  public function apply(InstallSettings $settings): string {
    [$dropped, $message] = $this->droppedFiles();

    // A file can change while the prompts wait for an answer or an archive
    // downloads.
    self::assertClean();

    $rendered = [];

    foreach (self::listFiles($this->scratch()) as $file) {
      if (self::isExtensionPath($file, $settings->machineName)) {
        unlink($this->scratch() . DIRECTORY_SEPARATOR . $file);

        continue;
      }

      $rendered[] = $file;
    }

    self::removeEmptyDirs($this->scratch());

    [, $output] = Git::run(['ls-files', '-z']);
    $tracked = array_values(array_filter(explode("\0", $output), static fn(string $file): bool => $file !== ''));

    $this->assertRestorable(array_values(array_diff($rendered, $tracked)));

    $removed = array_intersect(array_diff([...$dropped, ...$this->turnedOffFiles($settings)], $rendered), $tracked);
    $removed = array_filter($removed, static fn(string $file): bool => !self::isExtensionPath($file, $settings->machineName) && !Files::isScaffoldPath($file));

    $removed = array_unique($removed);
    sort($removed);

    foreach ($removed as $file) {
      Filesystem::removeFile($file);
    }

    Filesystem::moveEntries($this->scratch(), $this->dir);

    // The file list of the installed release has no checksum to verify, so
    // name each file that it can remove.
    $names = $removed === [] ? '' : sprintf(' (%s)', implode(', ', $removed));

    return sprintf('Wrote %d files and removed %d%s. %s', count($rendered), count($removed), $names, $message);
  }

  /**
   * Finish an update that succeeded.
   *
   * @param bool $remove_self
   *   Whether to remove the installer.
   *
   * @return string
   *   What was removed, or an empty string for nothing.
   */
  public function finish(bool $remove_self): string {
    foreach (Release::CHECKSUM_FILES as $file) {
      if (Git::run(['ls-files', '--error-unmatch', $file], FALSE)[0] !== 0) {
        @unlink($file);
      }
    }

    // The notes of an earlier update would pass for the notes of this release.
    @unlink('.artifacts/eddy-release-notes.md');
    (new Downloader($this->dir, $this->installer))->writeReleaseNotes(Release::version(Release::TEMPLATE_VERSION));

    if (!$remove_self) {
      return '';
    }

    CleanupStep::removeInstaller($this->installer);

    return 'Removed this installer';
  }

  /**
   * Check whether a file is the extension's own code.
   *
   * @param string $file
   *   The path, relative to the project root and separated with '/'.
   * @param string $machine_name
   *   The machine name of the extension.
   *
   * @return bool
   *   TRUE for a path in 'EXTENSION_PATHS' and for a file in the project root
   *   that is named after the machine name.
   */
  public static function isExtensionPath(string $file, string $machine_name): bool {
    if (in_array(explode('/', $file)[0], self::EXTENSION_PATHS, TRUE)) {
      return TRUE;
    }

    return !str_contains($file, '/') && str_starts_with($file, $machine_name . '.');
  }

  /**
   * Remove the scratch directory that this update created.
   */
  protected function removeScratch(): void {
    if ($this->isScratchCreated) {
      Filesystem::removeDir($this->scratch());
      $this->isScratchCreated = FALSE;
    }
  }

  /**
   * Check that the project holds nothing in place of the scratch directory.
   *
   * @throws \Exception
   *   When the path exists.
   */
  protected function assertScratchFree(): void {
    if (file_exists($this->scratch()) || is_link($this->scratch())) {
      throw new \Exception(sprintf('The update needs the %s path, which already exists. An interrupted update leaves that directory behind. Check what it holds, remove it and run the update again.', self::SCRATCH_DIR));
    }
  }

  /**
   * Check that the settings name the extension that the project holds.
   *
   * The extension's own files keep their names and their type in an update.
   *
   * @param \DrevOps\Eddy\Installer\InstallSettings $settings
   *   The settings of the update.
   *
   * @throws \Exception
   *   When the machine name or the type differs.
   */
  protected function assertSameExtension(InstallSettings $settings): void {
    $identity = [
      'machine name' => [$this->installed->machineName, $settings->machineName],
      'type' => [$this->installed->type, $settings->type],
    ];

    foreach ($identity as $label => [$installed, $answer]) {
      if ($installed !== NULL && $installed !== $answer) {
        throw new \Exception(sprintf('An update can not change the %s of the extension from "%s" to "%s". Run it again with "%s".', $label, $installed, $answer, $installed));
      }
    }
  }

  /**
   * Check that git can show and undo everything that an update changes.
   *
   * @throws \Exception
   *   When the current directory is not the root of a git repository with a
   *   commit, or a tracked file has uncommitted changes or a flag that hides
   *   them.
   */
  protected static function assertClean(): void {
    if (!Git::rootIsCwd() || Git::run(['rev-parse', '--verify', '--quiet', 'HEAD'], FALSE)[0] !== 0) {
      throw new \Exception('The project is not the root of a git repository with a commit. An update leaves its changes uncommitted for you to review, so commit the project first.');
    }

    [, $output] = Git::run(['status', '--porcelain', '--untracked-files=no']);

    if (trim($output) !== '') {
      throw new \Exception("The project has uncommitted changes. Commit or stash them, then run the update again:\n" . rtrim($output));
    }

    // 'git status' reports no change to a file with the 'assume-unchanged'
    // flag, a lowercase tag here, or the 'skip-worktree' flag, the tag 'S'.
    [, $output] = Git::run(['ls-files', '-v', '-z']);
    $flagged = array_map(static fn(string $line): string => substr($line, 2), preg_grep('/^[a-zS] /', explode("\0", $output)) ?: []);

    if ($flagged !== []) {
      throw new \Exception(sprintf('Git hides changes to files that the project marks as assume-unchanged or skip-worktree: %s. Clear the flags with "git update-index --no-assume-unchanged <file>" or "git update-index --no-skip-worktree <file>", then run the update again.', implode(', ', $flagged)));
    }
  }

  /**
   * Check that the render overwrites no file that git doesn't hold.
   *
   * @param list<string> $files
   *   The rendered files that git doesn't track in the project.
   *
   * @throws \Exception
   *   When the project holds 1 of them with other content, or a file or a
   *   link in place of a directory above it.
   */
  protected function assertRestorable(array $files): void {
    $blocked = [];

    foreach ($files as $file) {
      if (is_dir($file) || is_link($file) || (is_file($file) && file_get_contents($file) !== file_get_contents($this->scratch() . DIRECTORY_SEPARATOR . $file))) {
        $blocked[] = $file;
      }

      for ($parent = dirname($file); $parent !== '.'; $parent = dirname($parent)) {
        if (is_file($parent) || is_link($parent)) {
          $blocked[] = $parent;
        }
      }
    }

    if ($blocked !== []) {
      throw new \Exception(sprintf('The update would overwrite paths that git can not restore: %s. Commit, move or remove them, then run the update again.', implode(', ', array_unique($blocked))));
    }
  }

  /**
   * List the template files that the release no longer ships.
   *
   * Only the file names of the installed release's archive are read. Its
   * checksum is not known, and the message says so.
   *
   * @return array{list<string>, string}
   *   The files, and a sentence on why none are listed or an empty string.
   */
  protected function droppedFiles(): array {
    if ($this->installedVersion === NULL) {
      $message = 'The installed release is unknown, so files that later releases dropped stay. Set INSTALL_INSTALLED_VERSION to remove them.';

      return [[], $message];
    }

    try {
      $installed = (new Downloader($this->scratch(), $this->installer))->listFiles($this->installedArchive($this->installedVersion));
    }
    catch (\Exception $exception) {
      return [[], 'Files that later releases dropped stay: ' . $exception->getMessage()];
    }

    // No installer keeps the 'LICENSE.txt' of a template that has one, so the
    // file belongs to the project.
    $dropped = array_values(array_diff($installed, $this->templateFiles, ['LICENSE.txt']));

    $message = sprintf('Updated from %s. Its file list is not verified, so check the removed files.', $this->installedVersion);

    return [$dropped, $message];
  }

  /**
   * Get the template archive of the installed release.
   *
   * @param string $version
   *   The release.
   *
   * @return string
   *   The URL of the archive.
   */
  protected function installedArchive(string $version): string {
    return Release::archiveUrl($version);
  }

  /**
   * List the files of the answers that the update turns off.
   *
   * @param \DrevOps\Eddy\Installer\InstallSettings $settings
   *   The settings of the update.
   *
   * @return list<string>
   *   The files of each answer that the project holds and the update doesn't.
   */
  protected function turnedOffFiles(InstallSettings $settings): array {
    $files = array_values(array_intersect_key(CommandWrappers::files(), array_flip(array_diff($this->installed->commandWrapper, $settings->commandWrapper))));

    foreach (array_intersect($this->installed->tools, $settings->toolsRemove) as $tool) {
      $files = [...$files, ...(Tools::specs()[$tool]['files'] ?? [])];
    }

    if ($this->installed->agents && $settings->removeAgents) {
      $files = [...$files, 'AGENTS.md', 'CLAUDE.md', '.claude/settings.json'];
    }

    if ($this->installed->devcontainer && $settings->removeDevcontainer) {
      $files[] = '.devcontainer/devcontainer.json';
    }

    if ($this->installed->examples && $settings->removeExamples) {
      $files = [...$files, ...CleanupStep::EXAMPLE_SCRIPTS];
    }

    return $files;
  }

  /**
   * List the files in a directory, at any depth.
   *
   * @param string $dir
   *   The directory.
   *
   * @return list<string>
   *   The paths, relative to the directory and separated with '/'.
   */
  protected static function listFiles(string $dir): array {
    $files = [];

    /** @var \SplFileInfo $item */
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS)) as $item) {
      $files[] = substr($item->getPathname(), strlen($dir) + 1);
    }

    sort($files);

    return $files;
  }

  /**
   * Remove the empty directories below a directory.
   *
   * @param string $dir
   *   The directory, which stays.
   */
  protected static function removeEmptyDirs(string $dir): void {
    $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

    /** @var \SplFileInfo $item */
    foreach ($items as $item) {
      if ($item->isDir() && !$item->isLink()) {
        @rmdir($item->getPathname());
      }
    }
  }

  /**
   * Get the path of the scratch directory.
   *
   * @return string
   *   The path.
   */
  protected function scratch(): string {
    return $this->dir . DIRECTORY_SEPARATOR . self::SCRATCH_DIR;
  }

}
