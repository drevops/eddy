<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Template;

use DrevOps\Eddy\Installer\Installer;
use DrevOps\Eddy\Installer\Utils\Filesystem;
use DrevOps\Eddy\Installer\Utils\Gitignore;

/**
 * Edits the files that the template and the project share.
 */
class Files {

  /**
   * List the paths that only the template has.
   *
   * No generated project keeps them. A path is relative to the project root and
   * may hold a '*' wildcard. It matches a file or a directory of that name, as
   * an 'export-ignore' pattern in '.gitattributes' does.
   *
   * @return list<string>
   *   The paths.
   */
  public static function scaffoldPaths(): array {
    return [
      '.eddy',
      '.github/CODEOWNERS',
      '.github/workflows/eddy-*.yml',
      'RELEASING.md',
      'SECURITY.md',
      'logo.svg',
    ];
  }

  /**
   * Check whether only the template has a path.
   *
   * @param string $path
   *   The path, relative to the project root and separated with '/'.
   *
   * @return bool
   *   TRUE when the path, or a directory above it, is in 'scaffoldPaths()'.
   */
  public static function isScaffoldPath(string $path): bool {
    foreach (self::scaffoldPaths() as $pattern) {
      if (preg_match('#^' . Gitignore::globRegex($pattern) . '(?:/|$)#', $path) === 1) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Check whether a project path belongs to the template.
   *
   * The '.git', '.idea', '.chromedriver', 'vendor' and 'node_modules'
   * directories do not, at any depth. Neither does a path of
   * 'scaffoldPaths()', since no project keeps it, nor anything in '.claude'
   * except 'settings.json', nor any path that the '.gitignore' rules ignore.
   *
   * @param string $path
   *   The path, relative to the project root and separated with '/'.
   * @param bool $is_dir
   *   Whether the path is a directory.
   * @param list<array{regex: string, negate: bool, dir_only: bool}> $rules
   *   The rules of the project root '.gitignore'.
   *
   * @return bool
   *   TRUE when the path belongs to the template, FALSE otherwise.
   */
  public static function isTemplatePath(string $path, bool $is_dir, array $rules): bool {
    if ($is_dir && in_array(basename($path), ['.git', '.idea', '.chromedriver', 'vendor', 'node_modules'], TRUE)) {
      return FALSE;
    }

    if (self::isScaffoldPath($path)) {
      return FALSE;
    }

    // A project keeps local settings and skills in '.claude' too.
    if (str_starts_with($path, '.claude/') && $path !== '.claude/settings.json') {
      return FALSE;
    }

    return !Gitignore::isIgnored($path, $is_dir, $rules);
  }

  /**
   * Get all non-binary template files in the project.
   *
   * A path that 'isTemplatePath()' rejects is skipped, and so is everything
   * inside a rejected directory.
   *
   * @return array<string>
   *   Array of file paths.
   */
  public static function all(): array {
    $root = (string) getcwd();
    $gitignore = $root . '/.gitignore';
    $rules = is_file($gitignore) ? Gitignore::rules((string) file_get_contents($gitignore)) : [];

    $directory = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS);
    $filter = new \RecursiveCallbackFilterIterator($directory, static function (\SplFileInfo $current) use ($root, $rules): bool {
      $path = substr($current->getPathname(), strlen($root) + 1);

      return self::isTemplatePath($path, $current->isDir(), $rules);
    });
    $iterator = new \RecursiveIteratorIterator($filter);

    $files = [];
    $installer = realpath(Installer::file());

    /** @var \SplFileInfo $item */
    foreach ($iterator as $item) {
      if ($item->isFile() && $item->getRealPath() !== $installer && !Filesystem::isBinary($item->getPathname())) {
        $files[] = $item->getPathname();
      }
    }

    return $files;
  }

  /**
   * Replace string content in all project files recursively.
   *
   * @param string $needle
   *   The string to search for.
   * @param string $replacement
   *   The replacement string.
   */
  public static function replace(string $needle, string $replacement): void {
    foreach (self::all() as $file) {
      $content = file_get_contents($file);

      if ($content === FALSE) {
        // @codeCoverageIgnoreStart
        continue;
        // @codeCoverageIgnoreEnd
      }

      if (!str_contains($content, $needle)) {
        continue;
      }

      file_put_contents($file, str_replace($needle, $replacement, $content));
    }
  }

  /**
   * Remove lines starting with the given token from all project files.
   *
   * @param string $token
   *   The token to match at the start of lines.
   */
  public static function removeLinesStartingWith(string $token): void {
    foreach (self::all() as $file) {
      $content = file_get_contents($file);

      if ($content === FALSE) {
        // @codeCoverageIgnoreStart
        continue;
        // @codeCoverageIgnoreEnd
      }

      if (!str_contains($content, $token)) {
        continue;
      }

      $lines = explode("\n", $content);
      $removed = array_map(static fn(string $line): bool => str_starts_with($line, $token), $lines);
      file_put_contents($file, implode("\n", self::removeLines($lines, $removed)));
    }
  }

  /**
   * Remove blocks between token markers from project files.
   *
   * Removes all content between lines containing "#;< TOKEN" and "#;> TOKEN"
   * markers, inclusive. 'all()' lists the files it walks.
   *
   * @param string $token
   *   The token name used in the markers.
   */
  public static function removeBlocks(string $token): void {
    $start_marker = '#;< ' . $token;
    $end_marker = '#;> ' . $token;

    foreach (self::all() as $file) {
      $content = file_get_contents($file);

      if ($content === FALSE) {
        // @codeCoverageIgnoreStart
        continue;
        // @codeCoverageIgnoreEnd
      }

      if (!str_contains($content, $end_marker)) {
        continue;
      }

      $lines = explode("\n", $content);
      $removed = [];
      $inside = FALSE;

      foreach ($lines as $line) {
        if (str_contains($line, $start_marker)) {
          $inside = TRUE;
          $removed[] = TRUE;
          continue;
        }

        if (str_contains($line, $end_marker)) {
          $inside = FALSE;
          $removed[] = TRUE;
          continue;
        }

        $removed[] = $inside;
      }

      file_put_contents($file, implode("\n", self::removeLines($lines, $removed)));
    }
  }

  /**
   * Remove all lines containing special comment markers from project files.
   *
   * 'all()' lists the files it walks.
   */
  public static function removeMarkerLines(): void {
    foreach (self::all() as $file) {
      $content = file_get_contents($file);

      if ($content === FALSE) {
        // @codeCoverageIgnoreStart
        continue;
        // @codeCoverageIgnoreEnd
      }

      if (!str_contains($content, '#;')) {
        continue;
      }

      $lines = explode("\n", $content);
      $removed = array_map(static fn(string $line): bool => str_contains($line, '#;'), $lines);
      file_put_contents($file, implode("\n", self::removeLines($lines, $removed)));
    }
  }

  /**
   * Remove lines without leaving a run of blank lines behind.
   *
   * A removal between 2 blank lines keeps only 1 of them, and a removal at the
   * start or the end of the content keeps no blank line there. A removed block
   * with a blank line on each side leaves a single one.
   *
   * @param array<int, string> $lines
   *   The lines.
   * @param array<int, bool> $removed
   *   Whether each line goes, keyed like the lines.
   *
   * @return array<int, string>
   *   The lines that stay.
   */
  public static function removeLines(array $lines, array $removed): array {
    $kept = [];
    // The start of the content counts as a blank line.
    $after_blank = TRUE;
    $after_removal = FALSE;

    foreach ($lines as $index => $line) {
      if ($removed[$index] ?? FALSE) {
        $after_removal = TRUE;
        continue;
      }

      $blank = trim($line) === '';

      if (!$after_removal || !$blank || !$after_blank) {
        $kept[] = $line;
        $after_blank = $blank;
      }

      $after_removal = FALSE;
    }

    return $kept;
  }

  /**
   * Uncomment every line in a file that starts with "# " and the given string.
   *
   * @param string $file
   *   The file to modify.
   * @param string $start_string
   *   The string that follows "# " at the start of the line.
   */
  public static function uncommentLine(string $file, string $start_string): void {
    if (!file_exists($file)) {
      return;
    }

    $content = file_get_contents($file);

    if ($content === FALSE) {
      // @codeCoverageIgnoreStart
      return;
      // @codeCoverageIgnoreEnd
    }

    $prefix = '# ' . $start_string;
    $lines = explode("\n", $content);

    foreach ($lines as &$line) {
      if (str_starts_with($line, $prefix)) {
        $line = substr($line, 2);
      }
    }

    unset($line);
    file_put_contents($file, implode("\n", $lines));
  }

}
