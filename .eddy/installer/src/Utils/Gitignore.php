<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Utils;

/**
 * Reads the rules of a '.gitignore' file.
 */
class Gitignore {

  /**
   * Parse '.gitignore' content into rules.
   *
   * Handles comments, blank lines, backslash escapes, trailing spaces, '!'
   * negation, anchoring and directory-only patterns. 'globRegex()'
   * converts the wildcards.
   *
   * @param string $content
   *   The '.gitignore' content.
   *
   * @return list<array{regex: string, negate: bool, dir_only: bool}>
   *   The rules in file order, each with a regular expression that matches a
   *   whole path relative to the '.gitignore' directory.
   */
  public static function rules(string $content): array {
    $rules = [];

    foreach (preg_split('/\r?\n/', $content) ?: [] as $line) {
      // A trailing space belongs to the pattern only when it is escaped.
      $line = preg_replace('/(?<!\\\\) +$/', '', $line) ?? $line;

      if ($line === '' || str_starts_with($line, '#')) {
        continue;
      }

      $negate = str_starts_with($line, '!');
      $pattern = $negate ? substr($line, 1) : $line;
      $dir_only = str_ends_with($pattern, '/');
      $pattern = rtrim($pattern, '/');

      if ($pattern === '') {
        continue;
      }

      // A pattern without a '/' matches a name at any depth.
      $depth = str_contains($pattern, '/') ? '' : '(?:.*/)?';
      $regex = '#\A' . $depth . self::globRegex(ltrim($pattern, '/')) . '\z#s';
      $rules[] = ['regex' => $regex, 'negate' => $negate, 'dir_only' => $dir_only];
    }

    return $rules;
  }

  /**
   * Convert a '.gitignore' glob into the body of a regular expression.
   *
   * '*', '?' and a bracket expression, such as '[a-z]' or '[!0-9]', match
   * within 1 path segment. A '**' segment matches 0 or more directories, or
   * everything inside a directory when it ends the glob. A backslash makes the
   * next character literal.
   *
   * @param string $glob
   *   The glob, without a leading or trailing '/'.
   *
   * @return string
   *   The body of a regular expression delimited with '#'.
   */
  public static function globRegex(string $glob): string {
    $regex = '';
    $length = strlen($glob);

    for ($i = 0; $i < $length; $i++) {
      $char = $glob[$i];
      $segment_start = $i === 0 || $glob[$i - 1] === '/';

      if ($char === '\\' && $i + 1 < $length) {
        $regex .= preg_quote($glob[++$i], '#');
      }
      elseif ($segment_start && substr($glob, $i, 3) === '**/') {
        $regex .= '(?:.*/)?';
        $i += 2;
      }
      elseif ($segment_start && substr($glob, $i) === '**') {
        $regex .= '.+';
        $i++;
      }
      elseif ($char === '*') {
        $regex .= '[^/]*';
      }
      elseif ($char === '?') {
        $regex .= '[^/]';
      }
      elseif ($char === '[' && preg_match('/\G\[([!^]?)(\]?(?:\[:[a-z]+:\]|\\\\.|[^\]\\\\])*)\]/', $glob, $match, 0, $i) === 1) {
        $regex .= '[' . ($match[1] === '' ? '' : '^/') . self::classMembers($match[2]) . ']';
        $i += strlen($match[0]) - 1;
      }
      else {
        $regex .= preg_quote($char, '#');
      }
    }

    return $regex;
  }

  /**
   * Convert the members of a '.gitignore' bracket expression.
   *
   * A POSIX class, such as '[:digit:]', and a '-' range stay as written. Any
   * other character is literal, with or without a backslash.
   *
   * @param string $members
   *   The members, without the brackets and the '!' or '^' negation.
   *
   * @return string
   *   The members of a regular expression character class.
   */
  public static function classMembers(string $members): string {
    $class = '';
    $length = strlen($members);

    for ($i = 0; $i < $length; $i++) {
      $char = $members[$i];

      if ($char === '[' && preg_match('/\G\[:[a-z]+:\]/', $members, $match, 0, $i) === 1) {
        $class .= $match[0];
        $i += strlen($match[0]) - 1;
      }
      elseif ($char === '\\' && $i + 1 < $length) {
        $class .= preg_quote($members[++$i], '#');
      }
      else {
        $class .= $char === '-' ? '-' : preg_quote($char, '#');
      }
    }

    return $class;
  }

  /**
   * Check whether '.gitignore' rules ignore a path.
   *
   * The last rule that matches decides, so a '!' rule re-includes what an
   * earlier rule ignores. The path is checked alone: a walk skips the contents
   * of an ignored directory, the way git does.
   *
   * @param string $path
   *   The path, relative to the '.gitignore' directory and separated with '/'.
   * @param bool $is_dir
   *   Whether the path is a directory.
   * @param list<array{regex: string, negate: bool, dir_only: bool}> $rules
   *   The rules from 'rules()'.
   *
   * @return bool
   *   TRUE when the rules ignore the path, FALSE otherwise.
   */
  public static function isIgnored(string $path, bool $is_dir, array $rules): bool {
    $ignored = FALSE;

    foreach ($rules as $rule) {
      if ($rule['dir_only'] && !$is_dir) {
        continue;
      }

      if (preg_match($rule['regex'], $path) === 1) {
        $ignored = !$rule['negate'];
      }
    }

    return $ignored;
  }

}
