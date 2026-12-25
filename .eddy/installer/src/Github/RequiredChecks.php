<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Github;

use DrevOps\Eddy\Installer\Workflow\BranchFilter;
use DrevOps\Eddy\Installer\Workflow\WorkflowReader;

/**
 * Reads the checks that a ruleset requires from the project's workflows.
 */
class RequiredChecks {

  /**
   * The workflows whose pull request jobs the default branch ruleset requires.
   */
  public const WORKFLOWS = ['.github/workflows/test.yml', '.github/workflows/audit.yml'];

  /**
   * The step that uploads the results of each code scanning tool.
   *
   * Each tool name maps to the action of the step and the inputs it sets.
   */
  public const CODE_SCANNING_STEPS = [
    'CodeQL' => ['github/codeql-action/analyze', []],
    'Semgrep OSS' => ['github/codeql-action/upload-sarif', ['category' => 'semgrep']],
  ];

  /**
   * List the checks that the default branch ruleset requires.
   *
   * They are the jobs that the project's workflows run on a pull request to the
   * default branch, read from the workflow files, so they match the jobs of the
   * project as it is.
   *
   * @param bool $private
   *   Whether the repository is private.
   * @param string $default_branch
   *   The default branch, which the ruleset protects.
   *
   * @return list<string>
   *   The check names.
   */
  public static function names(bool $private, string $default_branch): array {
    $checks = [];

    foreach (self::WORKFLOWS as $file) {
      $checks = [...$checks, ...self::workflowChecks($file, $private, $default_branch)];
    }

    return array_values(array_unique($checks));
  }

  /**
   * List the checks that the workflows outside 'WORKFLOWS' report.
   *
   * The ruleset doesn't require these checks by itself, but keeps the ones that
   * it already requires.
   *
   * @param bool $private
   *   Whether the repository is private.
   * @param string $default_branch
   *   The default branch, which the ruleset protects.
   * @param bool $major_branches
   *   Whether the ruleset covers the major branches too.
   *
   * @return list<string>
   *   The names of the checks that a pull request to any branch of the ruleset
   *   reports.
   */
  public static function otherNames(bool $private, string $default_branch, bool $major_branches): array {
    $branches = [$default_branch, ...($major_branches ? self::majorBranches() : [])];
    $files = [...(glob('.github/workflows/*.yml') ?: []), ...(glob('.github/workflows/*.yaml') ?: [])];
    $checks = [];

    foreach (array_diff($files, self::WORKFLOWS) as $file) {
      $reported = array_map(static fn(string $branch): array => self::workflowChecks($file, $private, $branch), $branches);
      $checks = [...$checks, ...array_intersect(...$reported)];
    }

    return array_values(array_unique($checks));
  }

  /**
   * List the code scanning tools that the default branch ruleset requires.
   *
   * A workflow that reports required checks and runs a step of
   * 'CODE_SCANNING_STEPS' in a job of those checks uploads the results of that
   * tool on every pull request to the default branch. A private repository
   * needs GitHub Advanced Security for the upload, so it requires no tool.
   *
   * @param bool $private
   *   Whether the repository is private.
   * @param string $default_branch
   *   The default branch, which the ruleset protects.
   *
   * @return list<string>
   *   The tool names, as code scanning reports them.
   */
  public static function codeScanningTools(bool $private, string $default_branch): array {
    if ($private) {
      return [];
    }

    $tools = [];

    foreach (self::WORKFLOWS as $file) {
      if (self::workflowChecks($file, $private, $default_branch) === []) {
        continue;
      }

      $content = (string) file_get_contents($file);

      foreach (self::CODE_SCANNING_STEPS as $tool => [$action, $inputs]) {
        if (WorkflowReader::runsActionOnPullRequest($content, $action, $inputs)) {
          $tools[] = $tool;
        }
      }
    }

    return array_values(array_unique($tools));
  }

  /**
   * List the checks that a workflow reports on a pull request to a branch.
   *
   * @param string $file
   *   The workflow file.
   * @param bool $private
   *   Whether the repository is private.
   * @param string $branch
   *   The branch that the pull request targets.
   *
   * @return list<string>
   *   The check names, or an empty list when the workflow can't be shown to
   *   report them on every such pull request.
   */
  public static function workflowChecks(string $file, bool $private, string $branch): array {
    // The code scanning upload on a private repository needs GitHub Advanced
    // Security, so its job would fail and block every merge.
    if (!is_file($file) || ($private && $file === '.github/workflows/audit.yml')) {
      return [];
    }

    $content = (string) file_get_contents($file);

    // A required check that never runs on a pull request to the branch blocks
    // every merge.
    $included = array_map(WorkflowReader::scalar(...), WorkflowReader::eventBranches($content, 'pull_request'));
    $ignored = array_map(WorkflowReader::scalar(...), WorkflowReader::eventBranches($content, 'pull_request', 'branches-ignore'));

    if (!BranchFilter::matches($included, $branch) || ($ignored !== [] && BranchFilter::matches($ignored, $branch))) {
      return [];
    }

    // A path filter skips the workflow on a pull request that changes no
    // matching file, so its checks would never report there.
    if (WorkflowReader::eventBranches($content, 'pull_request', 'paths') !== [] || WorkflowReader::eventBranches($content, 'pull_request', 'paths-ignore') !== []) {
      return [];
    }

    // A trigger written as an inline mapping holds filters that this reader
    // doesn't parse, so its checks can't be shown to run.
    if (!in_array(WorkflowReader::eventValue($content, 'pull_request'), ['', '{}', 'null', '~'], TRUE)) {
      return [];
    }

    // A check reports on the head of a pull request only when the workflow
    // runs on both its opening and every push to it.
    $types = array_map(WorkflowReader::scalar(...), WorkflowReader::eventBranches($content, 'pull_request', 'types'));

    if ($types !== [] && array_diff(['opened', 'synchronize'], $types) !== []) {
      return [];
    }

    return WorkflowReader::checkNames($content);
  }

  /**
   * Check whether a pull request to a major branch reports the required checks.
   *
   * A ruleset requires its checks on every branch it covers, so a major branch
   * whose pull requests run no 'test.yml' would never merge. 1 branch of each
   * of 'Rulesets::MAJOR_BRANCH_PATTERNS' stands in for the rest, such as
   * '11.x'.
   *
   * @param bool $private
   *   Whether the repository is private.
   * @param list<string> $checks
   *   The checks of the default branch, as 'names()' lists
   *   them.
   *
   * @return bool
   *   Whether every major branch reports the same checks.
   */
  public static function coverMajorBranches(bool $private, array $checks): bool {
    foreach (Rulesets::MAJOR_BRANCH_PATTERNS as $pattern) {
      if (self::names($private, str_replace('[0-9]', '1', $pattern)) !== $checks) {
        return FALSE;
      }
    }

    return TRUE;
  }

  /**
   * List the branches that stand in for every major branch.
   *
   * A workflow can exclude a single major branch, such as '2.x', so the list
   * holds every major branch of 1 digit.
   *
   * @return list<string>
   *   The branches of each of 'Rulesets::MAJOR_BRANCH_PATTERNS' that repeat 1
   *   digit from 1 to 9, such as '2.x' and '11.x'.
   */
  protected static function majorBranches(): array {
    $branches = [];

    foreach (Rulesets::MAJOR_BRANCH_PATTERNS as $pattern) {
      foreach (range(1, 9) as $digit) {
        $branches[] = str_replace('[0-9]', (string) $digit, $pattern);
      }
    }

    return $branches;
  }

}
