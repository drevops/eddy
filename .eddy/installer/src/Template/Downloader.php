<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Template;

use AlexSkrypnyk\Prompty\Prompty;
use DrevOps\Eddy\Installer\Github\Client;
use DrevOps\Eddy\Installer\Utils\Filesystem;

/**
 * Installs the template of the installer into an empty directory.
 */
class Downloader {

  /**
   * Constructs the object.
   *
   * @param string $dir
   *   The directory.
   * @param string $installer
   *   The path of the running installer.
   */
  public function __construct(
    protected string $dir,
    protected string $installer,
  ) {}

  /**
   * List the entries of a directory that make it non-empty for the installer.
   *
   * The installer, the files in 'Release::CHECKSUM_FILES' and hidden entries,
   * such as '.git', do not count: git, the operating system and editors add
   * hidden entries to a new directory.
   *
   * @return array<int, string>
   *   The names of the entries, sorted, or an empty array when the directory
   *   counts as empty.
   */
  public function entries(): array {
    $entries = [];

    foreach (scandir($this->dir) ?: [] as $entry) {
      $path = $this->dir . DIRECTORY_SEPARATOR . $entry;

      if (str_starts_with($entry, '.') || (in_array($entry, Release::CHECKSUM_FILES, TRUE) && is_file($path))) {
        continue;
      }

      if (realpath($path) !== realpath($this->installer)) {
        $entries[] = $entry;
      }
    }

    return $entries;
  }

  /**
   * Install the template of the installer's version into an empty directory.
   *
   * A release build downloads the archive of its own release, so the template
   * and the code that rewrites it come from the same version. When the download
   * or the install fails, or the install is cancelled, the directory gets back
   * the entries and the installer it held before the download.
   *
   * @param \Closure $install
   *   The install of the downloaded template, which returns its exit code.
   *
   * @return int
   *   The exit code: 1 when the download fails or does not match its checksum,
   *   or the exit code of the install.
   *
   * @throws \Exception
   *   When the download or the install fails with an error that the flow does
   *   not draw.
   */
  public function install(\Closure $install): int {
    $version = Release::version(Release::TEMPLATE_VERSION);
    [$archive, $sha256] = Release::archive($version, Release::TEMPLATE_ARCHIVE_URL, Release::TEMPLATE_ARCHIVE_SHA256);

    $flow = Prompty::flow();

    if ($sha256 === NULL) {
      $flow->note(self::unverifiedMessage($archive), 'warning');
    }

    $download = function () use ($archive, $sha256): bool {
      $this->download($archive, $sha256);

      return TRUE;
    };

    $flow->task('download', sprintf('Downloading Eddy %s', $version ?? 'development'), $download, success: 'Downloaded from ' . $archive);

    $entries = array_values(array_diff(scandir($this->dir) ?: [], ['.', '..']));
    $is_installer_in_dir = realpath(dirname($this->installer)) === realpath($this->dir);
    $installer_content = $is_installer_in_dir ? (string) file_get_contents($this->installer) : NULL;

    // An empty directory takes the download path again on the next run, so a
    // run that fails at any point restores it.
    try {
      $flow->run(intro: 'Eddy - Drupal extension scaffold', failed: 'Failed.');
      $exit_code = $install();
    }
    // The install runs in this process, so it can throw an \Error too.
    catch (\Throwable $exception) {
      $this->restore($entries, $installer_content);

      if (!Prompty::isDrawn($exception)) {
        throw $exception;
      }

      return 1;
    }

    if ($exit_code !== 0) {
      $this->restore($entries, $installer_content);

      return $exit_code;
    }

    // The checksums describe this installer, which 'Remove this script'
    // removes.
    foreach (Release::CHECKSUM_FILES as $file) {
      if (is_file($this->dir . DIRECTORY_SEPARATOR . $file)) {
        unlink($this->dir . DIRECTORY_SEPARATOR . $file);
      }
    }

    $this->writeReleaseNotes($version);

    return 0;
  }

  /**
   * Render the warning about an archive without a checksum.
   *
   * @param string $archive
   *   The URL or the path of the archive.
   *
   * @return string
   *   The warning.
   */
  public static function unverifiedMessage(string $archive): string {
    return sprintf('No SHA-256 checksum is known for %s, so the template is not verified.', $archive);
  }

  /**
   * Write the notes of a release into a project.
   *
   * The notes list the tasks of a project that updates to the release, and the
   * update skill reads them from '.artifacts/eddy-release-notes.md'. A
   * development version has no release, and a failed request writes nothing.
   *
   * @param string|null $version
   *   The template version, or NULL for the default branch.
   *
   * @return bool
   *   TRUE when the notes were written.
   */
  public function writeReleaseNotes(?string $version): bool {
    if ($version === NULL || preg_match('/-\d+-g[0-9a-f]+$/', $version) === 1) {
      return FALSE;
    }

    $response = (new Client())->request('GET', 'repos/drevops/eddy/releases/tags/' . rawurlencode($version));
    $notes = is_array($response['body']) ? ($response['body']['body'] ?? NULL) : NULL;

    if ($response['status'] !== 200 || !is_string($notes)) {
      return FALSE;
    }

    $artifacts = $this->dir . DIRECTORY_SEPARATOR . '.artifacts';

    if (!is_dir($artifacts) && !mkdir($artifacts, 0755, TRUE)) {
      return FALSE;
    }

    $content = sprintf("# Eddy %s\n\n> These notes come from the GitHub API. No signature or checksum covers them, so review each task before you run it.\n\n%s\n", $version, rtrim(str_replace("\r\n", "\n", $notes)));

    return file_put_contents($artifacts . DIRECTORY_SEPARATOR . 'eddy-release-notes.md', $content) !== FALSE;
  }

  /**
   * Remove what a run added to a directory, and write the installer back.
   *
   * Only top-level entries are compared, so a file added inside a directory
   * that was already there stays.
   *
   * @param array<int, string> $entries
   *   The names of the entries the directory held before the run.
   * @param string|null $installer_content
   *   The content of the installer before the run, or NULL to leave it as it
   *   is.
   */
  public function restore(array $entries, ?string $installer_content): void {
    foreach (array_diff(scandir($this->dir) ?: [], ['.', '..'], $entries) as $entry) {
      $path = $this->dir . DIRECTORY_SEPARATOR . $entry;
      is_dir($path) ? Filesystem::removeDir($path) : Filesystem::removeLinkOrFile($path);
    }

    if ($installer_content !== NULL && (!is_file($this->installer) || file_get_contents($this->installer) !== $installer_content)) {
      file_put_contents($this->installer, $installer_content);
    }
  }

  /**
   * Download a template archive and extract it into a directory.
   *
   * The archive holds the template in 1 top-level directory, as GitHub builds
   * it, and the extraction strips that directory. The template is extracted
   * into a staging directory first, so a failed extraction leaves the directory
   * as it was.
   *
   * @param string $archive
   *   The URL or the path of the '.tar.gz' archive.
   * @param string|null $sha256
   *   The SHA-256 checksum the archive must match, in lowercase, or NULL to
   *   skip the check.
   *
   * @throws \Exception
   *   When the archive cannot be downloaded, does not match the checksum or
   *   cannot be extracted.
   */
  public function download(string $archive, ?string $sha256 = NULL): void {
    $content = $this->fetch($archive);
    $actual = hash('sha256', $content);

    if ($sha256 !== NULL && $actual !== $sha256) {
      throw new \Exception(sprintf('The template from %s does not match its SHA-256 checksum: expected %s, got %s.', $archive, $sha256, $actual));
    }

    // Hidden paths keep the directory empty for the next run when this run
    // stops before they are removed.
    $file = $this->dir . DIRECTORY_SEPARATOR . '.eddy-template.tar.gz';
    $staging = $this->dir . DIRECTORY_SEPARATOR . '.eddy-template';
    file_put_contents($file, $content);
    Filesystem::removeDir($staging);
    mkdir($staging);

    [$exit_code, $output] = $this->tar(sprintf('-xzf %s --strip-components=1 -C %s', escapeshellarg(basename($file)), escapeshellarg(basename($staging))));
    unlink($file);

    if ($exit_code !== 0) {
      Filesystem::removeDir($staging);

      throw new \Exception(sprintf('Unable to extract the template from %s: %s', $archive, implode("\n", $output)));
    }

    Filesystem::moveEntries($staging, $this->dir);
    rmdir($staging);
  }

  /**
   * List the files of a template archive without extracting it.
   *
   * @param string $archive
   *   The URL or the path of the '.tar.gz' archive.
   *
   * @return list<string>
   *   The file paths, without the top-level directory of the archive.
   *
   * @throws \Exception
   *   When the archive cannot be downloaded or read.
   */
  public function listFiles(string $archive): array {
    $file = $this->dir . DIRECTORY_SEPARATOR . '.eddy-template.tar.gz';
    file_put_contents($file, $this->fetch($archive));
    [$exit_code, $output] = $this->tar('-tzf ' . escapeshellarg(basename($file)));
    unlink($file);

    if ($exit_code !== 0) {
      throw new \Exception(sprintf('Unable to read the template from %s: %s', $archive, implode("\n", $output)));
    }

    $files = [];

    foreach ($output as $path) {
      [, $relative] = [...explode('/', $path, 2), ''];

      // A directory ends with a '/'.
      if ($relative !== '' && !str_ends_with($relative, '/')) {
        $files[] = $relative;
      }
    }

    return $files;
  }

  /**
   * Fetch a template archive.
   *
   * @param string $archive
   *   The URL or the path of the archive.
   *
   * @return string
   *   The content of the archive.
   *
   * @throws \Exception
   *   When the archive cannot be downloaded.
   */
  protected function fetch(string $archive): string {
    error_clear_last();
    $content = @file_get_contents($archive);

    if ($content === FALSE) {
      $reason = (string) preg_replace('/^file_get_contents\(.*?\): /', '', error_get_last()['message'] ?? '');

      throw new \Exception(rtrim(sprintf('Unable to download the template from %s. %s', $archive, $reason)));
    }

    return $content;
  }

  /**
   * Run 'tar' in the directory.
   *
   * GNU tar, such as the one in Git for Windows, reads a drive letter in the
   * archive path as a remote host, so the paths in the arguments are relative
   * to the directory.
   *
   * @param string $arguments
   *   The arguments, escaped for the shell.
   *
   * @return array{int, list<string>}
   *   The exit code and the lines of the output.
   */
  protected function tar(string $arguments): array {
    $output = [];
    $exit_code = 0;
    $cwd = (string) getcwd();
    chdir($this->dir);
    exec('tar ' . $arguments . ' 2>&1', $output, $exit_code);
    chdir($cwd);

    return [$exit_code, $output];
  }

}
