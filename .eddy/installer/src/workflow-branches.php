<?php

/**
 * @file
 * The branches that the shipped workflows run on.
 */

declare(strict_types=1);

/**
 * Set the branches that the shipped workflows run on.
 *
 * The template's workflows filter on 'main', the template's own branch. They
 * take the given branches instead. Without any, they take the 'push' branches
 * of the committed 'test.yml', or the defaults of
 * 'default_workflow_branches()' when 'HEAD' holds no project copy of it.
 *
 * @param array<int, string> $branches
 *   The branches, unquoted, or an empty array to read them from the committed
 *   workflow.
 *
 * @return array<int, string>
 *   The branches the workflows run on.
 */
function process_workflow_branches(array $branches): array {
  $branches = $branches ?: committed_workflow_branches('.github/workflows/test.yml') ?: default_workflow_branches();

  set_workflow_branches('.github/workflows/test.yml', $branches);
  set_workflow_branches('.github/workflows/draft-release-notes.yml', $branches);
  set_workflow_branches('.github/workflows/audit.yml', $branches);

  return $branches;
}

/**
 * List the branches of the workflows of a new project.
 *
 * 'WORKFLOW_MAJOR_BRANCHES' matches every major branch, including one created
 * after the install. The default branch of 'origin' and the current branch go
 * first by name when it doesn't match them, such as 'main'. So pushes to the
 * default branch and the first push of the project run the workflows.
 *
 * @return non-empty-array<int, string>
 *   The branches, unquoted.
 */
function default_workflow_branches(): array {
  $names = array_filter([origin_default_branch(), current_git_branch()], static fn(?string $branch): bool => $branch !== NULL && !workflow_branches_match([WORKFLOW_MAJOR_BRANCHES], $branch));

  return [...array_map(workflow_glob_escape(...), array_values(array_unique($names))), WORKFLOW_MAJOR_BRANCHES];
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
function workflow_glob_escape(string $branch): string {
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
function parse_branch_list(string $list): array {
  $branches = array_values(array_filter(array_map(workflow_scalar(...), explode(',', $list)), static fn(string $branch): bool => $branch !== ''));

  foreach ($branches as $branch) {
    // Each branch is written as 1 line of a YAML sequence.
    if (preg_match('/[\s[:cntrl:]]/', $branch) === 1) {
      throw new \Exception(sprintf('Invalid branch: "%s". Separate branches with commas.', $branch));
    }
  }

  return $branches;
}

/**
 * Read the 'push' branches of the committed copy of a workflow.
 *
 * A copy that still holds '#;' markers is the template's own, not a project's.
 *
 * @param string $file
 *   The workflow path, relative to the current directory.
 *
 * @return array<int, string>
 *   The branches, unquoted, or an empty array when the current directory has
 *   no commit that holds a project copy of the workflow.
 */
function committed_workflow_branches(string $file): array {
  $output = [];
  $exit_code = 0;
  // './' resolves the path against the current directory rather than the
  // repository root.
  exec(sprintf('git show %s 2>%s', escapeshellarg('HEAD:./' . $file), null_device()), $output, $exit_code);

  if ($exit_code !== 0) {
    return [];
  }

  $content = implode("\n", $output);

  if (str_contains($content, '#;')) {
    return [];
  }

  return array_values(array_filter(array_map(workflow_scalar(...), workflow_push_branches($content)), static fn(string $branch): bool => $branch !== ''));
}

/**
 * Read the branches that the 'push' trigger of a workflow filters on.
 *
 * @param string $content
 *   The workflow YAML.
 *
 * @return array<int, string>
 *   The branches, as 'workflow_event_branches()' reads them.
 */
function workflow_push_branches(string $content): array {
  return workflow_event_branches($content, 'push');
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
function workflow_event_branches(string $content, string $event, string $filter = 'branches'): array {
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
 * Replace the 'main' branch filters of a workflow.
 *
 * Each branch is written single-quoted, because YAML reads a leading '[' of
 * an unquoted pattern such as '[0-9]+.x' as a sequence, and a leading '*' as
 * an alias.
 *
 * @param string $file
 *   The workflow path.
 * @param non-empty-array<int, string> $branches
 *   The branches to filter on instead, unquoted.
 */
function set_workflow_branches(string $file, array $branches): void {
  if (!file_exists($file)) {
    return;
  }

  $content = file_get_contents($file);

  if ($content === FALSE) {
    // @codeCoverageIgnoreStart
    return;
    // @codeCoverageIgnoreEnd
  }

  // Each replacement line keeps the indentation and the line ending of the
  // line it replaces.
  $content = preg_replace_callback('/^( +)- main(\r?)$/m', static function (array $matches) use ($branches): string {
    $lines = array_map(static fn(string $branch): string => $matches[1] . "- '" . str_replace("'", "''", $branch) . "'" . $matches[2], $branches);

    return implode("\n", $lines);
  }, $content) ?? $content;

  file_put_contents($file, $content);
}
