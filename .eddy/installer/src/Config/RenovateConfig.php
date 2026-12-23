<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Config;

use DrevOps\Eddy\Installer\Template\Files;
use DrevOps\Eddy\Installer\Utils\Json;

/**
 * Edits the 'renovate.json' of the project.
 */
class RenovateConfig {

  /**
   * Remove the Renovate managers that update only the template's own files.
   *
   * The 'dockerfile' manager updates the stages of the dev container image in
   * '.eddy/devcontainer/', which a generated project doesn't have. The regex
   * custom managers keep only what reads a file of the project.
   */
  public static function removeEddyManagers(): void {
    self::removeManager('dockerfile');
    self::scopeRegexManagers();
  }

  /**
   * Keep the parts of the regex managers that read a file of the project.
   *
   * Each regex entry of 'customManagers' keeps the match strings that match a
   * project file of its file patterns, and the file patterns of the files those
   * match strings match. An entry left without a file pattern goes. A
   * 'custom.regex' package rule loses the manager when no entry left reads any
   * of its 'matchDepNames'. With no regex entry left, the 'custom.regex'
   * manager goes through 'removeManager()'.
   *
   * Each list of scalars stays on 1 line, as the template writes it.
   */
  public static function scopeRegexManagers(): void {
    $file = 'renovate.json';
    $config = Json::read($file);

    if ($config === NULL) {
      return;
    }

    $root = (string) getcwd();
    $paths = array_map(static fn(string $path): string => substr($path, strlen($root) + 1), Files::all());
    $custom_managers = [];
    $dep_names = [];

    foreach ((array) ($config['customManagers'] ?? []) as $custom) {
      if (!is_array($custom) || ($custom['customType'] ?? NULL) !== 'regex') {
        $custom_managers[] = $custom;

        continue;
      }

      $pattern_paths = [];
      $contents = [];

      foreach ((array) ($custom['managerFilePatterns'] ?? []) as $pattern) {
        $matched = is_string($pattern) ? array_values(array_filter($paths, static fn(string $path): bool => self::filePatternMatches($pattern, $path))) : [];

        if ($matched === []) {
          continue;
        }

        $pattern_paths[] = [$pattern, $matched];

        foreach ($matched as $path) {
          $contents[$path] = (string) file_get_contents($path);
        }
      }

      $match_strings = [];
      $read_paths = [];

      foreach ((array) ($custom['matchStrings'] ?? []) as $match_string) {
        if (!is_string($match_string)) {
          continue;
        }

        $read = FALSE;

        foreach ($contents as $path => $content) {
          $matched_dep_names = self::matchStringDepNames($match_string, [$path => $content]);

          if ($matched_dep_names === NULL) {
            continue;
          }

          $read = TRUE;
          $read_paths[] = $path;
          $dep_names = array_merge($dep_names, $matched_dep_names);
        }

        if ($read) {
          $match_strings[] = $match_string;
        }
      }

      // A pattern stays only when a match string reads 1 of its files.
      $patterns = array_column(array_filter($pattern_paths, static fn(array $item): bool => array_intersect($item[1], $read_paths) !== []), 0);

      if ($patterns === []) {
        continue;
      }

      if (is_string($custom['depNameTemplate'] ?? NULL)) {
        $dep_names[] = $custom['depNameTemplate'];
      }

      $custom['managerFilePatterns'] = $patterns;
      $custom['matchStrings'] = $match_strings;
      $custom_managers[] = $custom;
    }

    $regex_managers = array_filter($custom_managers, static fn(mixed $custom): bool => is_array($custom) && ($custom['customType'] ?? NULL) === 'regex');

    if ($regex_managers === []) {
      self::removeManager('custom.regex');

      return;
    }

    $updated = $config;
    $updated['customManagers'] = $custom_managers;

    if (is_array($updated['packageRules'] ?? NULL)) {
      $rules = [];

      foreach ($updated['packageRules'] as $rule) {
        if (is_array($rule) && is_array($rule['matchManagers'] ?? NULL) && in_array('custom.regex', $rule['matchManagers'], TRUE) && is_array($rule['matchDepNames'] ?? NULL) && array_intersect(array_filter($rule['matchDepNames'], is_string(...)), $dep_names) === []) {
          $rule['matchManagers'] = array_values(array_filter($rule['matchManagers'], static fn(mixed $manager): bool => $manager !== 'custom.regex'));

          if ($rule['matchManagers'] === []) {
            continue;
          }
        }

        $rules[] = $rule;
      }

      $updated['packageRules'] = $rules;
    }

    if ($updated === $config) {
      return;
    }

    Json::write($file, $updated, inline_lists: TRUE);
  }

  /**
   * Check whether a Renovate 'managerFilePatterns' entry matches a path.
   *
   * Renovate reads an entry between slashes, such as '/^audit\.yml$/', as a
   * regular expression and any other entry as a glob, where '**' crosses
   * directories and '*' and '?' don't.
   *
   * @param string $pattern
   *   The entry.
   * @param string $path
   *   The path, relative to the project root.
   *
   * @return bool
   *   Whether the entry matches the path.
   */
  public static function filePatternMatches(string $pattern, string $path): bool {
    if (preg_match('#^/(.+)/([a-z]*)$#s', $pattern, $matches) !== 1) {
      $glob = strtr(preg_quote($pattern, '#'), ['\*\*/' => '(?:.*/)?', '\*\*' => '.*', '\*' => '[^/]*', '\?' => '[^/]']);

      return preg_match('#^' . $glob . '$#', $path) === 1;
    }

    // PCRE has no 'g' flag and the other JavaScript flags have no counterpart.
    $flags = (string) preg_replace('/[^imsu]/', '', $matches[2]);

    return @preg_match('#' . str_replace('#', '\#', $matches[1]) . '#' . $flags, $path) === 1;
  }

  /**
   * Read the dependencies that a Renovate regex match string finds.
   *
   * @param string $match_string
   *   The regular expression, without delimiters.
   * @param array<string, string> $contents
   *   The content of each file to search, keyed by path.
   *
   * @return list<string>|null
   *   The 'depName' captures, or NULL when the match string matches no file.
   */
  public static function matchStringDepNames(string $match_string, array $contents): ?array {
    $regex = '~' . str_replace('~', '\~', $match_string) . '~';
    $found = FALSE;
    $dep_names = [];

    foreach ($contents as $content) {
      if (!@preg_match_all($regex, $content, $matches)) {
        continue;
      }

      $found = TRUE;
      $dep_names = array_merge($dep_names, array_values(array_filter($matches['depName'] ?? [], static fn(string $name): bool => $name !== '')));
    }

    return $found ? $dep_names : NULL;
  }

  /**
   * Set the top-level 'automerge' of 'renovate.json'.
   *
   * @param bool $automerge
   *   Whether Renovate merges its updates automatically.
   */
  public static function setAutomerge(bool $automerge): void {
    self::setValue('automerge', $automerge);
  }

  /**
   * Set the top-level 'minimumReleaseAge' of 'renovate.json'.
   *
   * @param string $age
   *   How old a release is before Renovate offers it, such as '12 hours'.
   */
  public static function setMinimumReleaseAge(string $age): void {
    self::setValue('minimumReleaseAge', $age);
  }

  /**
   * Set a top-level value of 'renovate.json'.
   *
   * Each list of scalars stays on 1 line, as the template writes it, so the
   * file changes only on the line of the value.
   *
   * @param string $key
   *   The key.
   * @param bool|string $value
   *   The value.
   */
  protected static function setValue(string $key, bool|string $value): void {
    $file = 'renovate.json';
    $config = Json::read($file);

    if ($config === NULL || ($config[$key] ?? NULL) === $value) {
      return;
    }

    $config[$key] = $value;

    Json::write($file, $config, inline_lists: TRUE);
  }

  /**
   * Remove the configuration of a Renovate manager from 'renovate.json'.
   *
   * The manager goes from 'enabledManagers' and from the 'matchManagers' of
   * each package rule, and a rule left with no manager goes with it. A custom
   * manager, such as 'custom.regex', also takes the 'customManagers' entries
   * of its type, and the key goes once it's empty.
   *
   * The 'lockFileMaintenance' block goes once every manager left has no lock
   * file. An empty or missing 'enabledManagers' enables every manager, so the
   * block stays then.
   *
   * Each list of scalars stays on 1 line, as the template writes it, so the
   * file changes only where the manager goes.
   *
   * @param string $manager
   *   The manager, such as 'npm'.
   */
  public static function removeManager(string $manager): void {
    $file = 'renovate.json';
    $config = Json::read($file);

    if ($config === NULL) {
      return;
    }

    $managers_without_lock_file = ['custom.regex', 'devcontainer', 'dockerfile', 'github-actions'];
    $without_manager = static fn(array $managers): array => array_values(array_filter($managers, static fn(mixed $item): bool => $item !== $manager));
    $updated = $config;

    if (is_array($updated['enabledManagers'] ?? NULL)) {
      $updated['enabledManagers'] = $without_manager($updated['enabledManagers']);
    }

    if (str_starts_with($manager, 'custom.') && is_array($updated['customManagers'] ?? NULL)) {
      $type = substr($manager, strlen('custom.'));
      $updated['customManagers'] = array_values(array_filter($updated['customManagers'], static fn(mixed $custom): bool => !is_array($custom) || ($custom['customType'] ?? NULL) !== $type));

      if ($updated['customManagers'] === []) {
        unset($updated['customManagers']);
      }
    }

    if (is_array($updated['packageRules'] ?? NULL)) {
      $rules = [];

      foreach ($updated['packageRules'] as $rule) {
        if (is_array($rule) && is_array($rule['matchManagers'] ?? NULL) && in_array($manager, $rule['matchManagers'], TRUE)) {
          $rule['matchManagers'] = $without_manager($rule['matchManagers']);

          if ($rule['matchManagers'] === []) {
            continue;
          }
        }

        $rules[] = $rule;
      }

      $updated['packageRules'] = $rules;
    }

    $managers = is_array($updated['enabledManagers'] ?? NULL) ? $updated['enabledManagers'] : [];
    $managers_with_lock_file = array_filter($managers, static fn(mixed $manager): bool => !in_array($manager, $managers_without_lock_file, TRUE));

    if ($managers !== [] && $managers_with_lock_file === []) {
      unset($updated['lockFileMaintenance']);
    }

    if ($updated === $config) {
      return;
    }

    Json::write($file, $updated, inline_lists: TRUE);
  }

}
