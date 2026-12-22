<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Config;

/**
 * Edits the '.claude/settings.json' of the project.
 */
class ClaudeSettings {

  /**
   * Trim wrapper-specific permissions from Claude settings to match selection.
   *
   * @param array<string> $command_wrapper
   *   The selected command wrappers ('ahoy', 'makefile', or both).
   */
  public static function trimCommandWrappers(array $command_wrapper): void {
    self::filterPermissions(static function (mixed $permission) use ($command_wrapper): bool {
      // A settings file of an earlier install allows each wrapper as a whole,
      // such as 'Bash(make:*)'.
      $wrapper = match (TRUE) {
        is_string($permission) && preg_match('/^Bash\(ahoy[ :]/', $permission) === 1 => 'ahoy',
        is_string($permission) && preg_match('/^Bash\(make[ :]/', $permission) === 1 => 'makefile',
        default => NULL,
      };

      return $wrapper === NULL || in_array($wrapper, $command_wrapper, TRUE);
    });
  }

  /**
   * Remove the Claude permissions for wrapper commands that no longer exist.
   *
   * @param array<string> $commands
   *   The names of the removed 'ahoy' and 'make' commands, such as 'lint-sdc'.
   */
  public static function removeCommands(array $commands): void {
    if ($commands === []) {
      return;
    }

    self::filterPermissions(static function (mixed $permission) use ($commands): bool {
      // Matches 'Bash(ahoy lint-sdc)' and a prefix rule such as
      // 'Bash(make lint-sdc:*)'.
      if (!is_string($permission) || preg_match('/^Bash\((?:ahoy|make) ([^\s:)]+)/', $permission, $matches) !== 1) {
        return TRUE;
      }

      return !in_array($matches[1], $commands, TRUE);
    });
  }

  /**
   * Keep the Claude permissions that a filter accepts.
   *
   * @param \Closure(mixed): bool $keep
   *   Returns whether to keep a permission of the 'allow' list.
   */
  public static function filterPermissions(\Closure $keep): void {
    $file = '.claude/settings.json';

    if (!file_exists($file)) {
      return;
    }

    $raw = file_get_contents($file);

    if ($raw === FALSE) {
      // @codeCoverageIgnoreStart
      return;
      // @codeCoverageIgnoreEnd
    }

    $config = json_decode($raw, TRUE, 512, JSON_THROW_ON_ERROR);

    if (!is_array($config) || !isset($config['permissions']) || !is_array($config['permissions']) || !isset($config['permissions']['allow']) || !is_array($config['permissions']['allow'])) {
      throw new \RuntimeException('Invalid .claude/settings.json structure.');
    }

    $config['permissions']['allow'] = array_values(array_filter($config['permissions']['allow'], $keep));

    $encoded = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    if (file_put_contents($file, $encoded . "\n") === FALSE) {
      // @codeCoverageIgnoreStart
      throw new \RuntimeException('Unable to write .claude/settings.json.');
      // @codeCoverageIgnoreEnd
    }
  }

}
