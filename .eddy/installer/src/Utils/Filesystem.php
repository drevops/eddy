<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Utils;

/**
 * Moves, removes and inspects files and directories.
 */
class Filesystem {

  /**
   * Remove directory recursively with all files.
   *
   * @param string $dir
   *   Path to the directory to remove.
   * @param string|null $keep
   *   A file inside the directory to keep, along with the directories that
   *   hold it, or NULL to remove everything.
   */
  public static function removeDir(string $dir, ?string $keep = NULL): void {
    if (!is_dir($dir)) {
      return;
    }

    // The iterator lists the target of a link, so the link is removed instead.
    if (is_link($dir)) {
      self::removeLinkOrFile($dir);

      return;
    }

    $kept = $keep === NULL ? FALSE : realpath($keep);

    // The iterator does not descend into a link to a directory.
    $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

    /** @var \SplFileInfo $item */
    foreach ($items as $item) {
      $path = $item->getPathname();

      // A link resolves to its target, so only the kept path itself is spared.
      if ($kept !== FALSE && !$item->isLink() && self::isWithin($kept, $path)) {
        continue;
      }

      $item->isDir() && !$item->isLink() ? rmdir($path) : self::removeLinkOrFile($path);
    }

    if ($kept === FALSE || !self::isWithin($kept, $dir)) {
      rmdir($dir);
    }
  }

  /**
   * Check whether a path is another path or lies below it.
   *
   * @param string $path
   *   The real path to check.
   * @param string $container
   *   The path of the file or the directory to check against.
   *
   * @return bool
   *   TRUE when the path is the container or lies below it.
   */
  public static function isWithin(string $path, string $container): bool {
    $real = realpath($container);

    return $real !== FALSE && ($path === $real || str_starts_with($path, $real . DIRECTORY_SEPARATOR));
  }

  /**
   * Remove a file or a link, without what the link points to.
   *
   * @param string $path
   *   The path of the file or the link.
   */
  public static function removeLinkOrFile(string $path): void {
    // Windows removes a link to a directory with 'rmdir()' only.
    PHP_OS_FAMILY === 'Windows' && is_link($path) && is_dir($path) ? rmdir($path) : unlink($path);
  }

  /**
   * Remove a file and each parent directory that the removal leaves empty.
   *
   * @param string $file
   *   The file path, relative to the current directory.
   */
  public static function removeFile(string $file): void {
    @unlink($file);

    $dir = dirname($file);

    while ($dir !== '.' && is_dir($dir) && scandir($dir) === ['.', '..']) {
      rmdir($dir);
      $dir = dirname($dir);
    }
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
  public static function moveEntries(string $src, string $dst): void {
    foreach (array_diff(scandir($src) ?: [], ['.', '..']) as $entry) {
      $from = $src . DIRECTORY_SEPARATOR . $entry;
      $to = $dst . DIRECTORY_SEPARATOR . $entry;

      if (is_dir($from) && !is_link($from) && is_dir($to) && !is_link($to)) {
        self::moveEntries($from, $to);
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

  /**
   * Check if a file is binary by looking for null bytes.
   *
   * @param string $file
   *   The file path to check.
   *
   * @return bool
   *   TRUE if the file is binary, FALSE otherwise.
   */
  public static function isBinary(string $file): bool {
    $handle = fopen($file, 'rb');

    if ($handle === FALSE) {
      return TRUE;
    }

    $chunk = fread($handle, 8192);
    fclose($handle);

    if ($chunk === FALSE) {
      // @codeCoverageIgnoreStart
      return TRUE;
      // @codeCoverageIgnoreEnd
    }

    return str_contains($chunk, "\0");
  }

  /**
   * Get the path of the null device.
   *
   * @return string
   *   'NUL' on Windows, '/dev/null' elsewhere.
   */
  public static function nullDevice(): string {
    return PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
  }

}
