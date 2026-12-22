<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Workflow;

/**
 * The branch filter of a GitHub Actions workflow trigger.
 */
class BranchFilter {

  /**
   * Check whether a branch filter of a workflow trigger includes a branch.
   *
   * GitHub applies the patterns in order: a pattern that starts with '!'
   * excludes the branches it matches, and a later pattern can include them
   * again.
   *
   * @param array<int, string> $patterns
   *   The filter, as glob patterns, or an empty array for no filter.
   * @param string $branch
   *   The branch.
   *
   * @return bool
   *   Whether the filter includes the branch, or TRUE for no filter.
   */
  public static function matches(array $patterns, string $branch): bool {
    if ($patterns === []) {
      return TRUE;
    }

    $included = FALSE;

    foreach ($patterns as $pattern) {
      $negated = str_starts_with($pattern, '!');
      $regex = self::globRegex($negated ? substr($pattern, 1) : $pattern);

      if (@preg_match('#^' . $regex . '$#', $branch) === 1) {
        $included = !$negated;
      }
    }

    return $included;
  }

  /**
   * Convert a branch filter pattern of a workflow trigger to a regex.
   *
   * GitHub reads '*' as any characters but '/', '**' as any characters, '?' as
   * 0 or 1 and '+' as 1 or more of the character before it, and '[...]' as 1
   * character of a set or range. A backslash makes the character after it
   * literal.
   *
   * @param string $pattern
   *   The pattern, without a leading '!'.
   *
   * @return string
   *   The regex, without delimiters, for the '#' delimiter.
   */
  public static function globRegex(string $pattern): string {
    $regex = '';
    $length = strlen($pattern);

    for ($index = 0; $index < $length; $index++) {
      $char = $pattern[$index];

      if ($char === '\\' && $index + 1 < $length) {
        $index++;
        $regex .= preg_quote($pattern[$index], '#');
        continue;
      }

      if ($char === '*') {
        $double = ($pattern[$index + 1] ?? '') === '*';
        $regex .= $double ? '.*' : '[^/]*';
        $index += $double ? 1 : 0;
        continue;
      }

      // A quantifier with nothing before it matches itself.
      if (($char === '?' || $char === '+') && $regex !== '') {
        $regex .= $char;
        continue;
      }

      $end = $char === '[' ? strpos($pattern, ']', $index + 1) : FALSE;

      if ($end !== FALSE) {
        $regex .= '[' . addcslashes(substr($pattern, $index + 1, $end - $index - 1), '\\#') . ']';
        $index = $end;
        continue;
      }

      $regex .= preg_quote($char, '#');
    }

    return $regex;
  }

  /**
   * Escape a branch name for a branch filter of a workflow trigger.
   *
   * Git allows '+', '!' and '\' in a branch name, which GitHub reads as
   * filter operators.
   *
   * @param string $branch
   *   The branch name.
   *
   * @return string
   *   The filter pattern that matches only the branch.
   */
  public static function escape(string $branch): string {
    return (string) preg_replace('/[\\\\*?+\[\]!]/', '\\\\$0', $branch);
  }

  /**
   * Parse a comma-separated list of workflow branches.
   *
   * Each branch is unquoted as a YAML scalar, so '[0-9]+.x' and [0-9]+.x are
   * the same branch.
   *
   * @param string $list
   *   The list, such as '1.x,2.x' or 'main,[0-9]+.x'.
   *
   * @return array<int, string>
   *   The branches, unquoted, or an empty array when the list holds none.
   *
   * @throws \Exception
   *   When a branch holds whitespace or a control character.
   */
  public static function parseList(string $list): array {
    $branches = array_values(array_filter(array_map(WorkflowReader::scalar(...), explode(',', $list)), static fn(string $branch): bool => $branch !== ''));

    foreach ($branches as $branch) {
      // Each branch is written as 1 line of a YAML sequence.
      if (preg_match('/[\s[:cntrl:]]/', $branch) === 1) {
        throw new \Exception(sprintf('Invalid branch: "%s". Separate branches with commas.', $branch));
      }
    }

    return $branches;
  }

}
