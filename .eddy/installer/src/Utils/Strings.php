<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Utils;

/**
 * Converts and joins strings.
 */
class Strings {

  /**
   * Convert a string to a specific format.
   *
   * @param string $input
   *   The input string to convert.
   * @param string $type
   *   The conversion type.
   *
   * @return string
   *   The converted string.
   */
  public static function convert(string $input, string $type): string {
    return match ($type) {
      'file_name', 'route_path', 'deployment_id', 'function_name', 'ui_id', 'cli_command' => strtolower(str_replace(' ', '_', $input)),
      'domain_name', 'package_namespace' => str_replace('-', '', strtolower(str_replace(' ', '_', $input))),
      'namespace', 'class_name' => implode('', array_map(ucfirst(...), array_map(strtolower(...), preg_split('/[-_ ]+/', $input, -1, PREG_SPLIT_NO_EMPTY) ?: []))),
      'package_name' => strtolower(str_replace(' ', '-', $input)),
      'log_entry', 'code_comment_title' => $input,
      default => throw new \InvalidArgumentException('Invalid conversion type: ' . $type),
    };
  }

  /**
   * Join items into a list for a sentence, such as 'A, B and C'.
   *
   * @param array<string> $items
   *   The items.
   * @param string $conjunction
   *   The word before the last item.
   *
   * @return string
   *   The list, or an empty string for no items.
   */
  public static function joinList(array $items, string $conjunction = 'and'): string {
    $items = array_values($items);
    $last = array_pop($items);

    if ($last === NULL) {
      return '';
    }

    if ($items === []) {
      return $last;
    }

    return implode(', ', $items) . ' ' . $conjunction . ' ' . $last;
  }

}
