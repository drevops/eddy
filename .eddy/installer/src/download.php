<?php

/**
 * @file
 * The download of the template into an empty directory.
 */

declare(strict_types=1);

use AlexSkrypnyk\Prompty\Prompty;

/**
 * Read the template version that the build of the installer set.
 *
 * @param string $version
 *   The version, such as '5.0.0' or '5.0.0-3-g1a2b3c4'.
 *
 * @return string|null
 *   The version, or NULL for 'development', the placeholder of code that runs
 *   from 'src/', or any other value that is not a version.
 */
function template_version(string $version): ?string {
  return $version !== 'development' && preg_match('/^[\w.+-]+$/', $version) === 1 ? $version : NULL;
}

/**
 * Build the URL of the GitHub archive of a template version.
 *
 * A commit after a tag has no tag of its own, so its archive is named after
 * the commit.
 *
 * @param string|null $version
 *   The version, such as '5.0.0' or '5.0.0-3-g1a2b3c4', or NULL for the
 *   default branch.
 *
 * @return string
 *   The URL of the '.tar.gz' archive.
 */
function template_archive_url(?string $version): string {
  $ref = $version ?? 'main';

  if (preg_match('/-\d+-g([0-9a-f]+)$/', $ref, $matches) === 1) {
    $ref = $matches[1];
  }

  return 'https://github.com/drevops/eddy/archive/' . $ref . '.tar.gz';
}

/**
 * Resolve the template archive to download and its checksum.
 *
 * 'INSTALL_TEMPLATE_ARCHIVE' takes precedence, with the checksum from
 * 'INSTALL_TEMPLATE_ARCHIVE_SHA256'. Otherwise the archive URL of a release
 * build comes with its checksum, and the GitHub archive of the version comes
 * with none.
 *
 * @param string|null $version
 *   The template version, or NULL for the default branch.
 * @param string $url
 *   The archive URL of a release build, an empty string, or the placeholder.
 * @param string $sha256
 *   The checksum of a release build, an empty string, or the placeholder.
 *
 * @return array{string, string|null}
 *   The URL or the path of the archive, and its SHA-256 checksum, or NULL
 *   when no checksum is known.
 *
 * @throws \Exception
 *   When a checksum is not a SHA-256 checksum, or a stamped URL comes without
 *   one.
 */
function template_archive(?string $version, string $url, string $sha256): array {
  $override = (string) getenv('INSTALL_TEMPLATE_ARCHIVE');

  if ($override !== '') {
    $override_sha256 = (string) getenv('INSTALL_TEMPLATE_ARCHIVE_SHA256');
    $override_sha256 = $override_sha256 === '' ? NULL : template_archive_sha256($override_sha256, 'INSTALL_TEMPLATE_ARCHIVE_SHA256');

    return [$override, $override_sha256];
  }

  // A build other than a release sets an empty string, and code that runs from
  // 'src/' keeps the placeholder.
  if ($url === '' || str_starts_with($url, '@')) {
    return [template_archive_url($version), NULL];
  }

  return [$url, template_archive_sha256($sha256, 'The checksum of ' . $url)];
}

/**
 * Validate a SHA-256 checksum.
 *
 * @param string $sha256
 *   The checksum, in either case.
 * @param string $source
 *   What the checksum came from, for the error message.
 *
 * @return string
 *   The checksum in lowercase.
 *
 * @throws \Exception
 *   When the value is not 64 hexadecimal digits.
 */
function template_archive_sha256(string $sha256, string $source): string {
  if (preg_match('/^[0-9a-fA-F]{64}$/D', $sha256) !== 1) {
    throw new \Exception(sprintf('%s is not a SHA-256 checksum: "%s".', $source, $sha256));
  }

  return strtolower($sha256);
}

/**
 * List the entries of a directory that make it non-empty for the installer.
 *
 * The installer, the files in 'RELEASE_CHECKSUM_FILES' and hidden entries,
 * such as '.git', do not count: git, the operating system and editors add
 * hidden entries to a new directory.
 *
 * @param string $dir
 *   The directory.
 * @param string $installer
 *   The path of the installer.
 *
 * @return array<int, string>
 *   The names of the entries, sorted, or an empty array when the directory
 *   counts as empty.
 */
function directory_entries(string $dir, string $installer): array {
  $entries = [];

  foreach (scandir($dir) ?: [] as $entry) {
    $path = $dir . DIRECTORY_SEPARATOR . $entry;

    if (str_starts_with($entry, '.') || (in_array($entry, RELEASE_CHECKSUM_FILES, TRUE) && is_file($path))) {
      continue;
    }

    if (realpath($path) !== realpath($installer)) {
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
 * @param string $dir
 *   The directory.
 * @param string $installer
 *   The path of the running installer.
 * @param \Closure|null $install
 *   The install of the downloaded template, which returns its exit code.
 *   Defaults to 'install_project()'.
 *
 * @return int
 *   The exit code: 1 when the download fails or does not match its checksum,
 *   or the exit code of the install.
 *
 * @throws \Exception
 *   When the download or the install fails with an error that the flow does
 *   not draw.
 */
function install_from_archive(string $dir, string $installer, ?\Closure $install = NULL): int {
  $install ??= static fn(): int => install_project(TRUE);

  $version = template_version(TEMPLATE_VERSION);
  [$archive, $sha256] = template_archive($version, TEMPLATE_ARCHIVE_URL, TEMPLATE_ARCHIVE_SHA256);

  $flow = Prompty::flow();

  if ($sha256 === NULL) {
    $flow->note(sprintf('No SHA-256 checksum is known for %s, so the template is not verified.', $archive), 'warning');
  }

  $download = static function () use ($archive, $dir, $sha256): bool {
    download_template($archive, $dir, $sha256);

    return TRUE;
  };

  $flow->task('download', sprintf('Downloading Eddy %s', $version ?? 'development'), $download, success: 'Downloaded from ' . $archive);

  $entries = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
  $is_installer_in_dir = realpath(dirname($installer)) === realpath($dir);
  $installer_content = $is_installer_in_dir ? (string) file_get_contents($installer) : NULL;

  // An empty directory takes the download path again on the next run, so a
  // run that fails at any point restores it.
  try {
    $flow->run(intro: 'Eddy - Drupal extension scaffold', failed: 'Failed.');
    $exit_code = $install();
  }
  // The install runs in this process, so it can throw an \Error too.
  catch (\Throwable $exception) {
    restore_directory($dir, $entries, $installer, $installer_content);

    if (!Prompty::isDrawn($exception)) {
      throw $exception;
    }

    return 1;
  }

  if ($exit_code !== 0) {
    restore_directory($dir, $entries, $installer, $installer_content);

    return $exit_code;
  }

  // The checksums describe this installer, which 'Remove this script'
  // removes.
  foreach (RELEASE_CHECKSUM_FILES as $file) {
    if (is_file($dir . DIRECTORY_SEPARATOR . $file)) {
      unlink($dir . DIRECTORY_SEPARATOR . $file);
    }
  }

  write_release_notes($dir, $version);

  return 0;
}

/**
 * Write the notes of a release into a project.
 *
 * The notes list the tasks of a project that updates to the release, and the
 * update skill reads them from '.artifacts/eddy-release-notes.md'. A
 * development version has no release, and a failed request writes nothing.
 *
 * @param string $dir
 *   The directory of the project.
 * @param string|null $version
 *   The template version, or NULL for the default branch.
 *
 * @return bool
 *   TRUE when the notes were written.
 */
function write_release_notes(string $dir, ?string $version): bool {
  if ($version === NULL || preg_match('/-\d+-g[0-9a-f]+$/', $version) === 1) {
    return FALSE;
  }

  $response = github_request('GET', 'repos/drevops/eddy/releases/tags/' . rawurlencode($version));
  $notes = is_array($response['body']) ? ($response['body']['body'] ?? NULL) : NULL;

  if ($response['status'] !== 200 || !is_string($notes)) {
    return FALSE;
  }

  $artifacts = $dir . DIRECTORY_SEPARATOR . '.artifacts';

  if (!is_dir($artifacts) && !mkdir($artifacts, 0755, TRUE)) {
    return FALSE;
  }

  $content = sprintf("# Eddy %s\n\n%s\n", $version, rtrim(str_replace("\r\n", "\n", $notes)));

  return file_put_contents($artifacts . DIRECTORY_SEPARATOR . 'eddy-release-notes.md', $content) !== FALSE;
}

/**
 * Remove what a run added to a directory, and write the installer back.
 *
 * Only top-level entries are compared, so a file added inside a directory that
 * was already there stays.
 *
 * @param string $dir
 *   The directory.
 * @param array<int, string> $entries
 *   The names of the entries the directory held before the run.
 * @param string $installer
 *   The path of the installer.
 * @param string|null $installer_content
 *   The content of the installer before the run, or NULL to leave it as it is.
 */
function restore_directory(string $dir, array $entries, string $installer, ?string $installer_content): void {
  foreach (array_diff(scandir($dir) ?: [], ['.', '..'], $entries) as $entry) {
    $path = $dir . DIRECTORY_SEPARATOR . $entry;
    is_dir($path) ? remove_dir($path) : remove_link_or_file($path);
  }

  if ($installer_content !== NULL && (!is_file($installer) || file_get_contents($installer) !== $installer_content)) {
    file_put_contents($installer, $installer_content);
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
 * @param string $dir
 *   The directory.
 * @param string|null $sha256
 *   The SHA-256 checksum the archive must match, in lowercase, or NULL to
 *   skip the check.
 *
 * @throws \Exception
 *   When the archive cannot be downloaded, does not match the checksum or
 *   cannot be extracted.
 */
function download_template(string $archive, string $dir, ?string $sha256 = NULL): void {
  error_clear_last();
  $content = @file_get_contents($archive);

  if ($content === FALSE) {
    $reason = (string) preg_replace('/^file_get_contents\(.*?\): /', '', error_get_last()['message'] ?? '');

    throw new \Exception(rtrim(sprintf('Unable to download the template from %s. %s', $archive, $reason)));
  }

  $actual = hash('sha256', $content);

  if ($sha256 !== NULL && $actual !== $sha256) {
    throw new \Exception(sprintf('The template from %s does not match its SHA-256 checksum: expected %s, got %s.', $archive, $sha256, $actual));
  }

  // Hidden paths keep the directory empty for the next run when this run
  // stops before they are removed.
  $file = $dir . DIRECTORY_SEPARATOR . '.eddy-template.tar.gz';
  $staging = $dir . DIRECTORY_SEPARATOR . '.eddy-template';
  file_put_contents($file, $content);
  remove_dir($staging);
  mkdir($staging);

  $output = [];
  $exit_code = 0;
  // GNU tar, such as the one in Git for Windows, reads a drive letter in the
  // archive path as a remote host, so the paths are relative to the directory.
  $cwd = (string) getcwd();
  chdir($dir);
  exec(sprintf('tar -xzf %s --strip-components=1 -C %s 2>&1', escapeshellarg(basename($file)), escapeshellarg(basename($staging))), $output, $exit_code);
  chdir($cwd);
  unlink($file);

  if ($exit_code !== 0) {
    remove_dir($staging);

    throw new \Exception(sprintf('Unable to extract the template from %s: %s', $archive, implode("\n", $output)));
  }

  move_entries($staging, $dir);
  rmdir($staging);
}

/**
 * Move the entries of a directory into another directory.
 *
 * A directory in both is merged, the way 'tar' extracts into an existing
 * directory, and any other entry replaces the entry of the same name.
 *
 * @param string $src
 *   The directory to move the entries from.
 * @param string $dst
 *   The directory to move the entries into.
 */
function move_entries(string $src, string $dst): void {
  foreach (array_diff(scandir($src) ?: [], ['.', '..']) as $entry) {
    $from = $src . DIRECTORY_SEPARATOR . $entry;
    $to = $dst . DIRECTORY_SEPARATOR . $entry;

    if (is_dir($from) && !is_link($from) && is_dir($to) && !is_link($to)) {
      move_entries($from, $to);
      rmdir($from);

      continue;
    }

    // Windows refuses to replace a file that a process holds open, such as
    // the running installer, but lets it be written to.
    if (!@rename($from, $to)) {
      if (!copy($from, $to)) {
        throw new \Exception(sprintf('Unable to move %s to %s.', $from, $to));
      }

      unlink($from);
    }
  }
}
