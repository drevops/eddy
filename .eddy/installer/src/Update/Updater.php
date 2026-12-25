<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Update;

use DrevOps\Eddy\Installer\Installation;
use DrevOps\Eddy\Installer\InstallSettings;
use DrevOps\Eddy\Installer\Options\CommandWrappers;
use DrevOps\Eddy\Installer\Options\ReleaseAge;
use DrevOps\Eddy\Installer\Options\Tools;
use DrevOps\Eddy\Installer\Step\CleanupStep;
use DrevOps\Eddy\Installer\Step\StepInterface;
use DrevOps\Eddy\Installer\Template\Downloader;
use DrevOps\Eddy\Installer\Template\Files;
use DrevOps\Eddy\Installer\Template\Release;
use DrevOps\Eddy\Installer\Utils\Filesystem;
use DrevOps\Eddy\Installer\Utils\Git;
use DrevOps\Eddy\Installer\Workflow\WorkflowBranches;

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
   * The files whose project changes the update replaced.
   *
   * @var list<string>
   */
  protected array $replaced = [];

  /**
   * Whether the installed release is extracted and holds no link.
   */
  protected bool $isInstalledSafe = FALSE;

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

    if (!mkdir($this->release(), 0777, TRUE)) {
      throw new \Exception(sprintf('Unable to create the directory %s.', self::SCRATCH_DIR));
    }

    $this->isScratchCreated = TRUE;
    (new Downloader($this->release(), $this->installer))->download($archive, $sha256);
    $this->templateFiles = self::listFiles($this->release());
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
    chdir($this->release());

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
   * The extension's own code stays as it is, and so do the README sections that
   * the project filled in. The changes are left uncommitted.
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
    $is_compared = FALSE;

    if ($this->isInstalledSafe) {
      try {
        $this->renderInstalled($settings);
        $is_compared = TRUE;
      }
      catch (\Throwable $exception) {
        $message .= sprintf(' The files with changes that the update replaced are not listed, because that release can not be rendered: %s', $exception->getMessage());
      }
    }

    // A file can change while the prompts wait for an answer or an archive
    // downloads.
    self::assertClean();

    $rendered = [];

    foreach (self::listFiles($this->release()) as $file) {
      if (self::isExtensionPath($file, $settings->machineName)) {
        unlink($this->release() . DIRECTORY_SEPARATOR . $file);

        continue;
      }

      $rendered[] = $file;
    }

    self::removeEmptyDirs($this->release());

    [, $output] = Git::run(['ls-files', '-z']);
    $tracked = array_values(array_filter(explode("\0", $output), static fn(string $file): bool => $file !== ''));

    $this->assertRestorable(array_values(array_diff($rendered, $tracked)));

    $overwritten = array_values(array_intersect($rendered, $tracked));

    if (in_array('README.md', $overwritten, TRUE)) {
      $this->mergeReadme($is_compared);
    }

    $this->replaced = $is_compared ? array_values(array_filter($overwritten, $this->isReplaced(...))) : [];

    $removed = array_intersect(array_diff([...$dropped, ...$this->turnedOffFiles($settings)], $rendered), $tracked);
    $removed = array_filter($removed, static fn(string $file): bool => !self::isExtensionPath($file, $settings->machineName) && !Files::isScaffoldPath($file));

    $removed = array_unique($removed);
    sort($removed);

    foreach ($removed as $file) {
      Filesystem::removeFile($file);
    }

    Filesystem::moveEntries($this->release(), $this->dir);

    // The file list of the installed release has no checksum to verify, so
    // name each file that it can remove.
    $names = $removed === [] ? '' : sprintf(' (%s)', implode(', ', $removed));

    return sprintf('Wrote %d files and removed %d%s. %s', count($rendered), count($removed), $names, $message);
  }

  /**
   * List the files whose project changes the update replaced.
   *
   * @return list<string>
   *   The files, or an empty array when the installed release is unknown.
   */
  public function replaced(): array {
    return $this->replaced;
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
      if (is_dir($file) || is_link($file) || (is_file($file) && file_get_contents($file) !== file_get_contents($this->release() . DIRECTORY_SEPARATOR . $file))) {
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
   * The archive of the installed release is extracted for 'renderInstalled()'.
   * Its checksum is not known, and the message says so.
   *
   * @return array{list<string>, string}
   *   The files, and a sentence on why none are listed or an empty string.
   */
  protected function droppedFiles(): array {
    if ($this->installedVersion === NULL) {
      $message = 'The installed release is unknown, so files that later releases dropped stay, and the files with changes that the update replaced are not listed. Set INSTALL_INSTALLED_VERSION to remove and list them.';

      return [[], $message];
    }

    try {
      $installed = $this->downloadInstalled($this->installedVersion);
    }
    catch (\Exception $exception) {
      $message = 'Files that later releases dropped stay, and the files with changes that the update replaced are not listed: ' . $exception->getMessage();

      return [[], $message];
    }

    // No installer keeps the 'LICENSE.txt' of a template that has one, so the
    // file belongs to the project.
    $dropped = array_values(array_diff($installed, $this->templateFiles, ['LICENSE.txt']));

    $message = sprintf('Updated from %s. Its file list is not verified, so check the removed files.', $this->installedVersion);

    return [$dropped, $message];
  }

  /**
   * Download the template of the installed release.
   *
   * @param string $version
   *   The release.
   *
   * @return list<string>
   *   The files of the template.
   *
   * @throws \Exception
   *   When the archive can't be downloaded or extracted, or holds a link that
   *   can't be removed.
   */
  protected function downloadInstalled(string $version): array {
    $dir = $this->installedRelease();
    mkdir($dir);
    (new Downloader($dir, $this->installer))->download($this->installedArchive($version));
    $files = self::listFiles($dir);

    // The archive is not verified, and a step would write through a link to a
    // file outside the scratch directory.
    foreach ($files as $file) {
      if (is_link($dir . DIRECTORY_SEPARATOR . $file)) {
        Filesystem::removeLinkOrFile($dir . DIRECTORY_SEPARATOR . $file);

        if (is_link($dir . DIRECTORY_SEPARATOR . $file)) {
          throw new \Exception(sprintf('Unable to remove the link %s.', $file));
        }
      }
    }

    $this->isInstalledSafe = TRUE;

    return $files;
  }

  /**
   * Render the installed release with the answers that the project holds.
   *
   * @param \DrevOps\Eddy\Installer\InstallSettings $settings
   *   The settings of the update.
   *
   * @throws \Exception
   *   When the steps of this installer can't render the release.
   */
  protected function renderInstalled(InstallSettings $settings): void {
    $installed = new InstallSettings(
      name: $this->installed->name ?? $settings->name,
      machineName: $this->installed->machineName,
      type: $this->installed->type ?? $settings->type,
      drupalVersions: $this->installed->drupalVersions ?: $settings->drupalVersions,
      commandWrapper: $this->installed->commandWrapper,
      toolsRemove: array_values(array_diff(array_keys(Tools::options()), $this->installed->tools)),
      removeExamples: !$this->installed->examples,
      removeSelf: FALSE,
      branches: WorkflowBranches::resolve([]),
      repository: $settings->repository,
      removeDevcontainer: !$this->installed->devcontainer,
      renovateAutomerge: $this->installed->renovateAutomerge ?? TRUE,
      removeAgents: !$this->installed->agents,
      renovateMinimumReleaseAge: $this->installed->renovateMinimumReleaseAge ?? ReleaseAge::DEFAULT,
      securityEmail: $this->installed->securityEmail,
    );

    chdir($this->installedRelease());

    try {
      self::removeOtherVersions($installed->drupalVersions);

      foreach (Installation::steps() as $step) {
        $step->run($installed);
      }
    }
    finally {
      chdir($this->dir);
    }
  }

  /**
   * Remove the blocks of the Drupal majors that the project doesn't target.
   *
   * 'DrupalVersionsStep' removes only the majors that this installer supports,
   * and an earlier release can support others.
   *
   * @param array<int|string> $majors
   *   The Drupal majors of the project.
   */
  protected static function removeOtherVersions(array $majors): void {
    $found = [];

    foreach (Files::all() as $file) {
      preg_match_all('/#;< DRUPAL_(\d+)\b/', (string) file_get_contents($file), $matches);
      $found = [...$found, ...$matches[1]];
    }

    foreach (array_diff(array_unique($found), array_map(strval(...), $majors)) as $major) {
      Files::removeBlocks('DRUPAL_' . $major);
    }
  }

  /**
   * Keep the README sections that the project filled in.
   *
   * @param bool $is_compared
   *   Whether the installed release is rendered.
   */
  protected function mergeReadme(bool $is_compared): void {
    $file = $this->release() . DIRECTORY_SEPARATOR . 'README.md';
    $installed = $is_compared ? self::read($this->installedRelease() . DIRECTORY_SEPARATOR . 'README.md') : NULL;
    $release = (string) self::read($file);
    $merged = Readme::merge((string) self::read('README.md'), $release, $installed);

    if ($merged !== Readme::normalize($release)) {
      file_put_contents($file, $merged);
    }
  }

  /**
   * Check whether the update replaces changes of the project in a file.
   *
   * @param string $file
   *   A rendered file that the project tracks.
   *
   * @return bool
   *   TRUE when the file differs from both releases. A README differs only when
   *   the merge loses a part of it.
   */
  protected function isReplaced(string $file): bool {
    $own = self::read($file);
    $installed = self::read($this->installedRelease() . DIRECTORY_SEPARATOR . $file);

    if ($file === 'README.md' && $own !== NULL && $installed !== NULL) {
      $installed = Readme::merge($own, $installed, $installed);
      $own = Readme::normalize($own);
    }

    return $own !== NULL && $own !== $installed && $own !== self::read($this->release() . DIRECTORY_SEPARATOR . $file);
  }

  /**
   * Read a file to compare it.
   *
   * @param string $file
   *   The file path.
   *
   * @return string|null
   *   The content with LF line endings, or NULL when the file is missing. The
   *   list items of a YAML file lose their quotes, since releases quote the
   *   workflow branches differently.
   */
  protected static function read(string $file): ?string {
    if (!is_file($file)) {
      return NULL;
    }

    $content = str_replace("\r\n", "\n", (string) file_get_contents($file));

    return str_ends_with($file, '.yml') ? (string) preg_replace('/^( *- )([\'"])(.*)\2$/m', '$1$3', $content) : $content;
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

  /**
   * Get the directory that the release is rendered in.
   *
   * @return string
   *   The path.
   */
  protected function release(): string {
    return $this->scratch() . DIRECTORY_SEPARATOR . 'release';
  }

  /**
   * Get the directory that the installed release is rendered in.
   *
   * @return string
   *   The path.
   */
  protected function installedRelease(): string {
    return $this->scratch() . DIRECTORY_SEPARATOR . 'installed';
  }

}
