<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Utils;

/**
 * Reads and writes JSON files.
 */
class Json {

  /**
   * Read a JSON file.
   *
   * @param string $file
   *   The file path.
   *
   * @return array<int|string, mixed>|null
   *   The decoded content, or NULL when the file is missing or holds no JSON
   *   object or array.
   */
  public static function read(string $file): ?array {
    if (!file_exists($file)) {
      return NULL;
    }

    $raw = file_get_contents($file);

    if ($raw === FALSE) {
      // @codeCoverageIgnoreStart
      return NULL;
      // @codeCoverageIgnoreEnd
    }

    $content = json_decode($raw, TRUE, 512, JSON_THROW_ON_ERROR);

    return is_array($content) ? $content : NULL;
  }

  /**
   * Write a JSON file, indented with 4 spaces and ending with a new line.
   *
   * @param string $file
   *   The file path.
   * @param array<int|string, mixed> $content
   *   The content to encode.
   * @param bool $inline_lists
   *   Whether to write each list of scalars on 1 line, such as '["a", "b"]'.
   */
  public static function write(string $file, array $content, bool $inline_lists = FALSE): void {
    $encoded = json_encode($content, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    if ($inline_lists) {
      $encoded = self::inlineLists($encoded);
    }

    if (file_put_contents($file, $encoded . "\n") === FALSE) {
      // @codeCoverageIgnoreStart
      throw new \RuntimeException('Unable to write ' . $file . '.');
      // @codeCoverageIgnoreEnd
    }
  }

  /**
   * Put each list of scalars in pretty-printed JSON on 1 line.
   *
   * A list that holds an object or another list stays expanded. 'json_encode()'
   * escapes the new lines inside strings, so each item of an expanded list is
   * 1 line.
   *
   * @param string $json
   *   The JSON, as 'JSON_PRETTY_PRINT' encodes it.
   *
   * @return string
   *   The JSON with each list of scalars on 1 line, such as '["a", "b"]'.
   */
  public static function inlineLists(string $json): string {
    $scalar = '"(?:[^"\\\\]|\\\\.)*"|-?\d[\d.eE+-]*|true|false|null';

    return preg_replace_callback('/\[\n((?: +(?:' . $scalar . '),?\n)+) *\]/', static function (array $matches) use ($scalar): string {
      preg_match_all('/^ +(' . $scalar . '),?$/m', $matches[1], $items);

      return '[' . implode(', ', $items[1]) . ']';
    }, $json) ?? $json;
  }

}
