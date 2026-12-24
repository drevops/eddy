<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Github;

/**
 * Collects the lines of a dry run.
 */
class Plan {

  /**
   * The lines, in the order they were added.
   *
   * @var list<string>
   */
  protected array $lines = [];

  /**
   * Add a line.
   *
   * @param string $line
   *   The line.
   */
  public function add(string $line): void {
    $this->lines[] = $line;
  }

  /**
   * List the lines.
   *
   * @return list<string>
   *   The lines, in the order they were added.
   */
  public function lines(): array {
    return $this->lines;
  }

  /**
   * Format a name or a value of a plan line.
   *
   * A string of printable ASCII without a space, a quote or an equals sign
   * stays as it is, so a line splits on spaces. Any other value, such as a
   * label name with a space or a list, is written as ASCII JSON. That escapes
   * the control, bidirectional and invisible characters of a name that a
   * collaborator chose.
   *
   * @param mixed $value
   *   The value.
   *
   * @return string
   *   The value as a single token.
   */
  public static function value(mixed $value): string {
    return match (TRUE) {
      is_bool($value) => $value ? 'true' : 'false',
      $value === NULL => 'null',
      is_string($value) && preg_match('/^[^"=\x00-\x20\x7f-\xff]+$/D', $value) === 1 => $value,
      // JSON leaves the DEL character as it is.
      default => str_replace("\x7f", '\u007f', (string) json_encode($value, JSON_UNESCAPED_SLASHES)),
    };
  }

  /**
   * Build a plan line.
   *
   * @param string $kind
   *   What the line is about, such as 'RULESET'.
   * @param string $name
   *   The name of the item, such as 'default-branch'.
   * @param string $action
   *   'ADD', 'SET', 'REMOVE', 'MOVE' or 'KEEP'.
   * @param string ...$details
   *   The tokens that follow, already formatted.
   *
   * @return string
   *   The line.
   */
  public static function line(string $kind, string $name, string $action, string ...$details): string {
    return implode(' ', [$kind, self::value($name), $action, ...$details]);
  }

  /**
   * Build the plan line of a value that changes.
   *
   * @param string $kind
   *   What the line is about, such as 'SETTING'.
   * @param string $name
   *   The name of the item, such as 'allow_merge_commit'.
   * @param string $field
   *   The field of the item that changes, already formatted, or an empty
   *   string when the item is the value.
   * @param mixed $old
   *   The current value.
   * @param mixed $new
   *   The value the setup sets.
   *
   * @return string
   *   The line, such as 'SETTING allow_merge_commit SET true -> false'.
   */
  public static function set(string $kind, string $name, string $field, mixed $old, mixed $new): string {
    $tokens = [...($field === '' ? [] : [$field]), self::value($old), '->', self::value($new)];

    return self::line($kind, $name, 'SET', ...$tokens);
  }

  /**
   * Check whether a plan holds a difference.
   *
   * Every line other than a KEEP, UNMANAGED or SKIPPED line names a difference
   * or a setting that can't be read, so the repository can't be shown to match.
   *
   * @param list<string> $lines
   *   The plan lines.
   *
   * @return bool
   *   Whether a line names a difference.
   */
  public static function holdsChanges(array $lines): bool {
    foreach ($lines as $line) {
      if (preg_match('/^(?:UNMANAGED|SKIPPED) |^\S+ (?:"(?:[^"\\\\]|\\\\.)*"|[^"\s]\S*) KEEP(?: |$)/', $line) !== 1) {
        return TRUE;
      }
    }

    return FALSE;
  }

}
