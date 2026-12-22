<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Workflow;

use DrevOps\Eddy\Installer\Utils\Filesystem;
use DrevOps\Eddy\Installer\Utils\Git;

/**
 * Sets the branches that the shipped workflows run on.
 */
class WorkflowBranches {

  /**
   * The branch filter that matches every major branch, such as '1.x' or '10.x'.
   *
   * GitHub reads '+' as 1 or more of the character before it, so the filter
   * matches only digits before '.x'.
   */
  public const MAJOR_BRANCHES = '[0-9]+.x';

  /**
   * The workflows that filter on branches.
   */
  public const FILES = [
    '.github/workflows/test.yml',
    '.github/workflows/draft-release-notes.yml',
    '.github/workflows/audit.yml',
  ];

  /**
   * Set the branches that the shipped workflows run on.
   *
   * The template's workflows filter on 'main', the template's own branch. They
   * take the branches of 'resolve()' instead.
   *
   * @param array<int, string> $branches
   *   The branches, unquoted, or an empty array to read them from the committed
   *   workflow.
   * @param bool $is_versioned
   *   Whether the project moves to a versioned default branch, so the defaults
   *   name no other branch.
   *
   * @return array<int, string>
   *   The branches the workflows run on.
   */
  public static function apply(array $branches, bool $is_versioned = FALSE): array {
    $branches = self::resolve($branches, $is_versioned);

    foreach (self::FILES as $file) {
      self::set($file, $branches);
    }

    return $branches;
  }

  /**
   * Resolve the branches that the shipped workflows run on.
   *
   * @param array<int, string> $branches
   *   The branches, unquoted, or an empty array to read them from the project.
   * @param bool $is_versioned
   *   Whether the project moves to a versioned default branch, so the defaults
   *   name no other branch.
   *
   * @return non-empty-array<int, string>
   *   The given branches. Without any, the 'push' branches of the committed
   *   'test.yml', or the branches of 'defaults()' when 'HEAD' holds no project
   *   copy of it.
   */
  public static function resolve(array $branches, bool $is_versioned = FALSE): array {
    return $branches ?: self::committed('.github/workflows/test.yml') ?: ($is_versioned ? [self::MAJOR_BRANCHES] : self::defaults());
  }

  /**
   * List the branches of the workflows of a new project.
   *
   * 'MAJOR_BRANCHES' matches every major branch, including one created
   * after the install. The default branch of 'origin' and the current branch go
   * first by name when it doesn't match them, such as 'main'. So pushes to the
   * default branch and the first push of the project run the workflows.
   *
   * @return non-empty-array<int, string>
   *   The branches, unquoted.
   */
  public static function defaults(): array {
    $names = array_filter([Git::originDefaultBranch(), Git::currentBranch()], static fn(?string $branch): bool => $branch !== NULL && !BranchFilter::matches([self::MAJOR_BRANCHES], $branch));

    return [...array_map(BranchFilter::escape(...), array_values(array_unique($names))), self::MAJOR_BRANCHES];
  }

  /**
   * Read the 'push' branches of the committed copy of a workflow.
   *
   * A copy that still holds '#;' markers is the template's own, not a
   * project's.
   *
   * @param string $file
   *   The workflow path, relative to the current directory.
   *
   * @return array<int, string>
   *   The branches, unquoted, or an empty array when the current directory has
   *   no commit that holds a project copy of the workflow.
   */
  public static function committed(string $file): array {
    $content = self::committedContent($file);

    return $content === NULL ? [] : array_values(array_filter(array_map(WorkflowReader::scalar(...), WorkflowReader::pushBranches($content)), static fn(string $branch): bool => $branch !== ''));
  }

  /**
   * Check whether the current directory holds a committed project.
   *
   * @return bool
   *   Whether 'HEAD' holds a project copy of the test workflow, as it does when
   *   the installer runs again in an existing project.
   */
  public static function isProject(): bool {
    return self::committedContent('.github/workflows/test.yml') !== NULL;
  }

  /**
   * Read the committed project copy of a workflow.
   *
   * @param string $file
   *   The workflow path, relative to the current directory.
   *
   * @return string|null
   *   The content, or NULL when the current directory has no commit that holds
   *   a project copy of the workflow.
   */
  protected static function committedContent(string $file): ?string {
    $output = [];
    $exit_code = 0;
    // './' resolves the path against the current directory rather than the
    // repository root.
    exec(sprintf('git show %s 2>%s', escapeshellarg('HEAD:./' . $file), Filesystem::nullDevice()), $output, $exit_code);

    if ($exit_code !== 0) {
      return NULL;
    }

    $content = implode("\n", $output);

    return str_contains($content, '#;') ? NULL : $content;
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
  public static function set(string $file, array $branches): void {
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

}
