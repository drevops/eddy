<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Workflow;

/**
 * Reads GitHub Actions workflow files.
 */
class WorkflowReader {

  /**
   * List the check names that a workflow reports on a pull request.
   *
   * It reads the subset of YAML that the shipped workflows use: a job's 'name'
   * and 'if' on 1 line, and a matrix as an 'include' list of flat entries. A
   * job whose name uses a matrix value it can't resolve, whose 'if' rules out a
   * pull request, or that calls a reusable workflow, reports no name.
   *
   * @param string $content
   *   The workflow file.
   *
   * @return list<string>
   *   The check names, or an empty list when the workflow has no
   *   'pull_request' trigger.
   */
  public static function checkNames(string $content): array {
    if (!self::hasPullRequestTrigger($content)) {
      return [];
    }

    // Each job's name template, its 'if' condition and its matrix entries.
    $templates = [];
    $conditions = [];
    $matrices = [];
    $callers = [];
    $job = NULL;
    $in_jobs = FALSE;
    $include_indent = NULL;

    foreach (preg_split('/\R/', $content) ?: [] as $line) {
      $trimmed = trim($line);

      if ($trimmed === '' || str_starts_with($trimmed, '#')) {
        continue;
      }

      $indent = strlen($line) - strlen(ltrim($line));

      if ($indent === 0) {
        $in_jobs = $trimmed === 'jobs:';
        continue;
      }

      if (!$in_jobs) {
        continue;
      }

      if ($indent === 2 && preg_match('/^([A-Za-z0-9_-]+):$/', $trimmed, $matches) === 1) {
        $job = $matches[1];
        $templates[$job] = NULL;
        $conditions[$job] = '';
        $matrices[$job] = [];
        $include_indent = NULL;
        continue;
      }

      if ($job === NULL) {
        continue;
      }

      if ($include_indent !== NULL && $indent <= $include_indent) {
        $include_indent = NULL;
      }

      if ($include_indent !== NULL) {
        if (str_starts_with($trimmed, '- ')) {
          $matrices[$job][] = [];
          $trimmed = substr($trimmed, 2);
        }

        $entry = array_key_last($matrices[$job]);

        if ($entry !== NULL && preg_match('/^([A-Za-z0-9_-]+):\s*(.*)$/', $trimmed, $matches) === 1) {
          $matrices[$job][$entry][$matches[1]] = self::scalar($matches[2]);
        }

        continue;
      }

      if ($trimmed === 'include:') {
        $include_indent = $indent;
        continue;
      }

      if ($indent === 4 && preg_match('/^name:\s*(.*)$/', $trimmed, $matches) === 1) {
        $templates[$job] = self::scalar($matches[1]);
      }

      if ($indent === 4 && preg_match('/^if:\s*(.*)$/', $trimmed, $matches) === 1) {
        $conditions[$job] = self::scalar($matches[1]);
      }

      if ($indent === 4 && str_starts_with($trimmed, 'uses:')) {
        $callers[$job] = TRUE;
      }
    }

    $names = [];

    foreach ($templates as $id => $template) {
      // GitHub names the checks of a called workflow '<caller> / <job>', and
      // the called job is in another file.
      if (isset($callers[$id])) {
        continue;
      }

      // GitHub names an unnamed matrix job after its matrix values, in a form
      // this reader doesn't render.
      if (self::conditionSkipsPullRequest($conditions[$id]) || ($template === NULL && $matrices[$id] !== [])) {
        continue;
      }

      foreach ($matrices[$id] === [] ? [[]] : $matrices[$id] as $matrix) {
        $name = self::jobName($template ?? $id, $matrix);

        if ($name !== NULL) {
          $names[] = $name;
        }
      }
    }

    return array_values(array_unique($names));
  }

  /**
   * Check whether an 'if' condition of a workflow rules out a pull request.
   *
   * @param string $condition
   *   The condition, or an empty string for none.
   *
   * @return bool
   *   Whether the condition is a literal 'false' or compares the event name as
   *   not 'pull_request'.
   */
  public static function conditionSkipsPullRequest(string $condition): bool {
    return preg_match("/^(?:false|\\\$\{\{\s*false\s*\}\})$|github\.event_name\s*!=\s*'pull_request'/", $condition) === 1;
  }

  /**
   * Check whether a workflow runs an action on a pull request.
   *
   * The action counts only in a step of a job that reports a check on a pull
   * request, as 'checkNames()' reads it, and only when the step's own
   * 'if' doesn't rule out a pull request.
   *
   * @param string $content
   *   The workflow file.
   * @param string $action
   *   The action, as 'owner/repository/path' without a version.
   * @param array<string, string> $inputs
   *   The inputs that the step has to set, each to a value on 1 line.
   *
   * @return bool
   *   Whether a pull request runs the action with those inputs.
   */
  public static function runsActionOnPullRequest(string $content, string $action, array $inputs = []): bool {
    $head = preg_match('/^jobs:\s*$/m', $content, $matches, PREG_OFFSET_CAPTURE) === 1 ? substr($content, 0, $matches[0][1]) : $content;
    $uses = '#^\s*(?:-\s+)?uses:\s*[\'"]?' . preg_quote($action, '#') . '@#m';
    $if = '/^\s*(?:-\s+)?if:\s*(.*)$/m';

    foreach (self::jobBlocks($content) as $block) {
      if (self::checkNames($head . "jobs:\n" . $block) === []) {
        continue;
      }

      foreach (self::steps($block) as $step) {
        $condition = preg_match($if, $step, $matches) === 1 ? self::scalar($matches[1]) : '';

        if (preg_match($uses, $step) !== 1 || self::conditionSkipsPullRequest($condition)) {
          continue;
        }

        $values = [];

        foreach (array_keys($inputs) as $input) {
          $values[$input] = preg_match('/^\s*' . preg_quote($input, '/') . ':\s*(.*)$/m', $step, $matches) === 1 ? self::scalar($matches[1]) : NULL;
        }

        if ($values === $inputs) {
          return TRUE;
        }
      }
    }

    return FALSE;
  }

  /**
   * Split the jobs of a workflow into blocks.
   *
   * @param string $content
   *   The workflow file.
   *
   * @return array<string, string>
   *   Map of each job ID to its lines, with their indentation and without
   *   comment lines.
   */
  public static function jobBlocks(string $content): array {
    $blocks = [];
    $job = NULL;
    $in_jobs = FALSE;

    foreach (preg_split('/\R/', $content) ?: [] as $line) {
      $trimmed = trim($line);

      if ($trimmed === '' || str_starts_with($trimmed, '#')) {
        continue;
      }

      $indent = strlen($line) - strlen(ltrim($line));

      if ($indent === 0) {
        $in_jobs = $trimmed === 'jobs:';
        $job = NULL;
        continue;
      }

      if (!$in_jobs) {
        continue;
      }

      if ($indent === 2 && preg_match('/^([A-Za-z0-9_-]+):$/', $trimmed, $matches) === 1) {
        $job = $matches[1];
        $blocks[$job] = '';
      }

      if ($job !== NULL) {
        $blocks[$job] .= $line . "\n";
      }
    }

    return $blocks;
  }

  /**
   * Split the steps of a workflow job into blocks.
   *
   * @param string $block
   *   The job, as 'jobBlocks()' returns it.
   *
   * @return list<string>
   *   The lines of each step.
   */
  public static function steps(string $block): array {
    $steps = [];
    $steps_indent = NULL;
    $step_indent = NULL;

    foreach (preg_split('/\R/', $block) ?: [] as $line) {
      $trimmed = trim($line);

      if ($trimmed === '') {
        continue;
      }

      $indent = strlen($line) - strlen(ltrim($line));

      if ($trimmed === 'steps:') {
        $steps_indent = $indent;
        $step_indent = NULL;
        continue;
      }

      $is_item = str_starts_with($trimmed, '- ');

      // A key at the indentation of 'steps', or less, ends the list. A list
      // can sit at that same indentation.
      if ($steps_indent === NULL || $indent < $steps_indent || ($indent === $steps_indent && !$is_item)) {
        $steps_indent = NULL;
        continue;
      }

      if ($is_item && ($step_indent === NULL || $indent === $step_indent)) {
        $step_indent = $indent;
        $steps[] = '';
      }

      if ($steps !== []) {
        $steps[array_key_last($steps)] .= $line . "\n";
      }
    }

    return $steps;
  }

  /**
   * Check whether a workflow runs on a pull request.
   *
   * @param string $content
   *   The workflow file.
   *
   * @return bool
   *   Whether the top-level 'on' key lists the 'pull_request' event, as a map
   *   key, a list item or the only event. 'pull_request_target' doesn't count.
   */
  public static function hasPullRequestTrigger(string $content): bool {
    $in_on = FALSE;

    foreach (preg_split('/\R/', $content) ?: [] as $line) {
      if (trim($line) === '' || str_starts_with(trim($line), '#')) {
        continue;
      }

      if (!str_starts_with($line, ' ')) {
        if (preg_match('/^[\'"]?on[\'"]?:\s*(.*)$/', $line, $matches) !== 1) {
          $in_on = FALSE;
          continue;
        }

        $value = (string) preg_replace('/(^|\s)#.*$/', '', $matches[1]);

        if (preg_match('/(?:^|[\s\[,])pull_request(?:$|[\s\],])/', $value) === 1) {
          return TRUE;
        }

        $in_on = TRUE;
        continue;
      }

      if ($in_on && preg_match('/^  (?:- )?pull_request(?::.*)?$/', $line) === 1) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Read the value written after an event key of the top-level 'on' key.
   *
   * @param string $content
   *   The workflow YAML.
   * @param string $event
   *   The event, such as 'pull_request'.
   *
   * @return string
   *   The text after '<event>:' on its own line, the inline 'on' mapping when
   *   'on' holds one, or an empty string for a block value, a list item or an
   *   event that isn't there.
   */
  public static function eventValue(string $content, string $event): string {
    $in_on = FALSE;

    foreach (preg_split('/\R/', $content) ?: [] as $line) {
      if (trim($line) === '' || str_starts_with(trim($line), '#')) {
        continue;
      }

      if (!str_starts_with($line, ' ')) {
        $in_on = preg_match('/^[\'"]?on[\'"]?:\s*(.*)$/', $line, $matches) === 1;
        $value = $in_on ? trim((string) preg_replace('/(^|\s)#.*$/', '', $matches[1])) : '';

        if (str_starts_with($value, '{')) {
          return $value;
        }

        continue;
      }

      if ($in_on && preg_match('/^  ' . preg_quote($event, '/') . ':\s*(.*)$/', $line, $matches) === 1) {
        return trim((string) preg_replace('/(^|\s)#.*$/', '', $matches[1]));
      }
    }

    return '';
  }

  /**
   * Read a YAML scalar from a workflow file.
   *
   * @param string $value
   *   The text after the key.
   *
   * @return string
   *   The value without its quotes or trailing comment.
   */
  public static function scalar(string $value): string {
    $value = trim($value);

    if (preg_match("/^'((?:[^']|'')*)'/", $value, $matches) === 1) {
      return str_replace("''", "'", $matches[1]);
    }

    if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"/', $value, $matches) === 1) {
      // 1 pass decodes each escape once, so an escaped backslash can't start
      // another escape. 'stripcslashes()' knows no '\u' or '\U'.
      return (string) preg_replace_callback('/\\\\(?:u([0-9a-fA-F]{4})|U([0-9a-fA-F]{8})|x[0-9a-fA-F]{2}|.)/s', static function (array $escape): string {
        $code = ($escape[1] ?? '') !== '' ? $escape[1] : ($escape[2] ?? '');

        return $code === '' ? stripcslashes($escape[0]) : html_entity_decode('&#x' . $code . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8');
      }, $matches[1]);
    }

    return trim((string) preg_replace('/\s+#.*$/', '', $value));
  }

  /**
   * Render the name of a job for 1 matrix entry.
   *
   * @param string $template
   *   The job name, with '${{ matrix.<key> }}' and
   *   '${{ matrix.<key> || '<default>' }}' expressions.
   * @param array<string, string> $matrix
   *   The matrix entry.
   *
   * @return string|null
   *   The name, or NULL when it holds an expression that can't be resolved.
   */
  public static function jobName(string $template, array $matrix): ?string {
    $resolved = TRUE;

    $name = preg_replace_callback('/\$\{\{\s*(.+?)\s*\}\}/', static function (array $matches) use ($matrix, &$resolved): string {
      if (preg_match("/^matrix\.([A-Za-z0-9_-]+)(?:\s*\|\|\s*'([^']*)')?$/", $matches[1], $parts) !== 1) {
        $resolved = FALSE;

        return '';
      }

      $value = $matrix[$parts[1]] ?? '';

      if ($value === '' && !isset($parts[2])) {
        $resolved = FALSE;
      }

      return $value === '' ? ($parts[2] ?? '') : $value;
    }, $template);

    return $resolved ? (string) $name : NULL;
  }

  /**
   * Read the branches that the 'push' trigger of a workflow filters on.
   *
   * @param string $content
   *   The workflow YAML.
   *
   * @return array<int, string>
   *   The branches, as 'eventBranches()' reads them.
   */
  public static function pushBranches(string $content): array {
    return self::eventBranches($content, 'push');
  }

  /**
   * Read the branches that a trigger of a workflow filters on.
   *
   * Reads a block or a single-line flow sequence under 'on.<event>.<filter>'
   * and keeps each branch as written, quotes included.
   *
   * @param string $content
   *   The workflow YAML.
   * @param string $event
   *   The trigger, such as 'push' or 'pull_request'.
   * @param string $filter
   *   The filter key: 'branches' or 'branches-ignore'.
   *
   * @return array<int, string>
   *   The branches, or an empty array when the trigger has no such filter.
   */
  public static function eventBranches(string $content, string $event, string $filter = 'branches'): array {
    $branches = [];
    $keys = [];
    $list_indent = NULL;

    foreach (explode("\n", $content) as $line) {
      // YAML opens a comment only at a '#' that starts the line or follows
      // whitespace.
      $line = rtrim(preg_replace('/(^|\s)#.*$/', '', $line) ?? $line);
      $text = ltrim($line);

      if ($text === '') {
        continue;
      }

      $indent = strlen($line) - strlen($text);

      // YAML allows the items of a sequence at the indentation of its key.
      if ($list_indent !== NULL && $indent >= $list_indent && str_starts_with($text, '-')) {
        $branches[] = trim(substr($text, 1));

        continue;
      }

      $list_indent = NULL;

      // $keys maps the indentation of each enclosing key to its name.
      $keys = array_filter($keys, static fn(int $key_indent): bool => $key_indent < $indent, ARRAY_FILTER_USE_KEY);

      if (preg_match('/^([\'"]?)([\w-]+)\1:\s*(.*)$/', $text, $matches) !== 1) {
        continue;
      }

      [, , $key, $value] = $matches;

      if ($key === $filter && array_values($keys) === ['on', $event]) {
        if ($value === '') {
          $list_indent = $indent;
        }
        elseif (preg_match('/^\[(.*)\]$/', $value, $flow) === 1) {
          $branches = array_values(array_filter(array_map(trim(...), explode(',', $flow[1])), static fn(string $branch): bool => $branch !== ''));
        }
      }

      $keys[$indent] = $key;
    }

    return $branches;
  }

  /**
   * Check whether a trigger has a filter that 'eventBranches()' can't read.
   *
   * @param string $content
   *   The workflow YAML.
   * @param string $event
   *   The trigger, such as 'pull_request'.
   *
   * @return bool
   *   Whether a filter of the trigger holds a value other than a block or a
   *   single-line flow sequence, such as an alias or a scalar.
   */
  public static function hasUnreadFilter(string $content, string $event): bool {
    $filters = ['branches', 'branches-ignore', 'paths', 'paths-ignore', 'types'];
    $keys = [];

    foreach (explode("\n", $content) as $line) {
      $line = rtrim(preg_replace('/(^|\s)#.*$/', '', $line) ?? $line);
      $text = ltrim($line);

      if (preg_match('/^([\'"]?)([\w-]+)\1:\s*(.*)$/', $text, $matches) !== 1) {
        continue;
      }

      [, , $key, $value] = $matches;
      $indent = strlen($line) - strlen($text);
      $keys = array_filter($keys, static fn(int $key_indent): bool => $key_indent < $indent, ARRAY_FILTER_USE_KEY);

      if (array_values($keys) === ['on', $event] && in_array($key, $filters, TRUE) && $value !== '' && preg_match('/^\[.*\]$/', $value) !== 1) {
        return TRUE;
      }

      $keys[$indent] = $key;
    }

    return FALSE;
  }

}
