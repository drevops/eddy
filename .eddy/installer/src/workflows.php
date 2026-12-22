<?php

/**
 * @file
 * The reader of the GitHub Actions workflow files.
 */

declare(strict_types=1);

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
function workflow_branches_match(array $patterns, string $branch): bool {
  if ($patterns === []) {
    return TRUE;
  }

  $included = FALSE;

  foreach ($patterns as $pattern) {
    $negated = str_starts_with($pattern, '!');
    $regex = workflow_glob_regex($negated ? substr($pattern, 1) : $pattern);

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
function workflow_glob_regex(string $pattern): string {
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
 * List the check names that a workflow reports on a pull request.
 *
 * It reads the subset of YAML that the shipped workflows use: a job's 'name'
 * and 'if' on 1 line, and a matrix as an 'include' list of flat entries. A
 * job whose name uses a matrix value it can't resolve, or whose 'if' rules
 * out a pull request, reports no name.
 *
 * @param string $content
 *   The workflow file.
 *
 * @return list<string>
 *   The check names, or an empty list when the workflow has no
 *   'pull_request' trigger.
 */
function workflow_check_names(string $content): array {
  if (!workflow_has_pull_request_trigger($content)) {
    return [];
  }

  // Each job's name template, its 'if' condition and its matrix entries.
  $templates = [];
  $conditions = [];
  $matrices = [];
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
        $matrices[$job][$entry][$matches[1]] = workflow_scalar($matches[2]);
      }

      continue;
    }

    if ($trimmed === 'include:') {
      $include_indent = $indent;
      continue;
    }

    if ($indent === 4 && preg_match('/^name:\s*(.*)$/', $trimmed, $matches) === 1) {
      $templates[$job] = workflow_scalar($matches[1]);
    }

    if ($indent === 4 && preg_match('/^if:\s*(.*)$/', $trimmed, $matches) === 1) {
      $conditions[$job] = workflow_scalar($matches[1]);
    }
  }

  $names = [];

  foreach ($templates as $id => $template) {
    // GitHub names an unnamed matrix job after its matrix values, in a form
    // this reader doesn't render.
    if (workflow_condition_skips_pull_request($conditions[$id]) || ($template === NULL && $matrices[$id] !== [])) {
      continue;
    }

    foreach ($matrices[$id] === [] ? [[]] : $matrices[$id] as $matrix) {
      $name = workflow_job_name($template ?? $id, $matrix);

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
 *   Whether the condition compares the event name as not 'pull_request'.
 */
function workflow_condition_skips_pull_request(string $condition): bool {
  return preg_match("/github\.event_name\s*!=\s*'pull_request'/", $condition) === 1;
}

/**
 * Check whether a workflow runs an action on a pull request.
 *
 * The action counts only in a step of a job that reports a check on a pull
 * request, as 'workflow_check_names()' reads it, and only when the step's own
 * 'if' doesn't rule out a pull request.
 *
 * @param string $content
 *   The workflow file.
 * @param string $action
 *   The action, as 'owner/repository/path' without a version.
 *
 * @return bool
 *   Whether a pull request runs the action.
 */
function workflow_runs_action_on_pull_request(string $content, string $action): bool {
  $head = preg_match('/^jobs:\s*$/m', $content, $matches, PREG_OFFSET_CAPTURE) === 1 ? substr($content, 0, $matches[0][1]) : $content;
  $uses = '#^\s*(?:-\s+)?uses:\s*[\'"]?' . preg_quote($action, '#') . '@#m';
  $if = '/^\s*(?:-\s+)?if:\s*(.*)$/m';

  foreach (workflow_job_blocks($content) as $block) {
    if (workflow_check_names($head . "jobs:\n" . $block) === []) {
      continue;
    }

    foreach (workflow_steps($block) as $step) {
      $condition = preg_match($if, $step, $matches) === 1 ? workflow_scalar($matches[1]) : '';

      if (preg_match($uses, $step) === 1 && !workflow_condition_skips_pull_request($condition)) {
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
function workflow_job_blocks(string $content): array {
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
 *   The job, as 'workflow_job_blocks()' returns it.
 *
 * @return list<string>
 *   The lines of each step.
 */
function workflow_steps(string $block): array {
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
function workflow_has_pull_request_trigger(string $content): bool {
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
function workflow_event_value(string $content, string $event): string {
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
function workflow_scalar(string $value): string {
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
function workflow_job_name(string $template, array $matrix): ?string {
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
