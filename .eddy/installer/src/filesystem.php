<?php

/**
 * @file
 * Removal of files and directories.
 */

declare(strict_types=1);

/**
 * Remove directory recursively with all files.
 *
 * @param string $dir
 *   Path to the directory to remove.
 * @param string|null $keep
 *   A file inside the directory to keep, along with the directories that
 *   hold it, or NULL to remove everything.
 */
function remove_dir(string $dir, ?string $keep = NULL): void {
  if (!is_dir($dir)) {
    return;
  }

  // The iterator lists the target of a link, so the link is removed instead.
  if (is_link($dir)) {
    remove_link_or_file($dir);

    return;
  }

  $kept = $keep === NULL ? FALSE : realpath($keep);

  // The iterator does not descend into a link to a directory.
  $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

  /** @var \SplFileInfo $item */
  foreach ($items as $item) {
    $path = $item->getPathname();

    // A link resolves to its target, so only the kept path itself is spared.
    if ($kept !== FALSE && !$item->isLink() && is_path_within($kept, $path)) {
      continue;
    }

    $item->isDir() && !$item->isLink() ? rmdir($path) : remove_link_or_file($path);
  }

  if ($kept === FALSE || !is_path_within($kept, $dir)) {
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
function is_path_within(string $path, string $container): bool {
  $real = realpath($container);

  return $real !== FALSE && ($path === $real || str_starts_with($path, $real . DIRECTORY_SEPARATOR));
}

/**
 * Remove a file or a link, without what the link points to.
 *
 * @param string $path
 *   The path of the file or the link.
 */
function remove_link_or_file(string $path): void {
  // Windows removes a link to a directory with 'rmdir()' only.
  PHP_OS_FAMILY === 'Windows' && is_link($path) && is_dir($path) ? rmdir($path) : unlink($path);
}

/**
 * Remove a file and each parent directory that the removal leaves empty.
 *
 * @param string $file
 *   The file path, relative to the current directory.
 */
function remove_file(string $file): void {
  @unlink($file);

  $dir = dirname($file);

  while ($dir !== '.' && is_dir($dir) && scandir($dir) === ['.', '..']) {
    rmdir($dir);
    $dir = dirname($dir);
  }
}
