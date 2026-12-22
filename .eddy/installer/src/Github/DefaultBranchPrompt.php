<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Github;

use AlexSkrypnyk\Prompty\Prompty;
use AlexSkrypnyk\Prompty\PromptyFlow;
use DrevOps\Eddy\Installer\Utils\Git;
use DrevOps\Eddy\Installer\Workflow\BranchFilter;
use DrevOps\Eddy\Installer\Workflow\WorkflowBranches;

/**
 * The question that moves an unversioned default branch to a versioned one.
 */
class DefaultBranchPrompt {

  /**
   * The unversioned default branch found for each repository answer, or NULL.
   *
   * The rename changes what git returns, so the first result is kept.
   *
   * @var array<string, string|null>
   */
  protected array $current = [];

  /**
   * The rename that the answers ask for.
   */
  protected ?BranchRename $rename = NULL;

  /**
   * Constructs the question.
   *
   * @param \DrevOps\Eddy\Installer\Github\GithubSetup $github
   *   Reads the default branch of the repository of an answer.
   * @param array<int, string> $branches
   *   The branches that the workflows are set to run on, or an empty array.
   * @param bool $isOptional
   *   Whether the answer can keep the branch, as it can in an existing project.
   */
  public function __construct(
    protected GithubSetup $github,
    protected array $branches = [],
    protected bool $isOptional = FALSE,
  ) {}

  /**
   * Add the question to a flow.
   *
   * @param \AlexSkrypnyk\Prompty\PromptyFlow $flow
   *   The flow, after the GitHub questions.
   *
   * @return \AlexSkrypnyk\Prompty\PromptyFlow
   *   The flow.
   */
  public function addTo(PromptyFlow $flow): PromptyFlow {
    return $flow
      ->text(
        'default_branch',
        'Default branch',
        default: fn(array $answers): string => $this->isOptional ? (string) $this->current($answers) : $this->suggestion(),
        description: fn(array $answers): string => sprintf('Drupal.org publishes releases from versioned branches, such as 1.x and 2.x, so develop on one of them. The branch %s is renamed to the name you enter.%s', $this->current($answers), $this->isOptional ? ' Leave it as it is to keep it.' : ''),
        transform: trim(...),
        validate: $this->error(...),
      )
      ->when($this->isAsked(...));
  }

  /**
   * Read the default branch that the question asks to rename.
   *
   * @param array $answers
   *   The answers, keyed by prompt.
   *
   * @return string|null
   *   The branch, or NULL when it is versioned, not known or chosen in
   *   'INSTALL_BRANCHES', or when the installer updates an existing project.
   */
  public function current(array $answers): ?string {
    $repository = self::repository($answers) ?? '';

    if (!array_key_exists($repository, $this->current)) {
      $this->current[$repository] = $this->detect($repository);
    }

    return $this->current[$repository];
  }

  /**
   * Get the rename that the answers ask for.
   *
   * @param array $answers
   *   The answers, keyed by prompt.
   *
   * @return \DrevOps\Eddy\Installer\Github\BranchRename|null
   *   The rename, the same object for the same answers, or NULL for none.
   */
  public function rename(array $answers): ?BranchRename {
    $from = $this->current($answers);
    $to = (string) ($answers['default_branch'] ?? '');

    if ($from === NULL || $to === '' || $to === $from) {
      return NULL;
    }

    if ($this->rename?->from !== $from || $this->rename->to !== $to) {
      $this->rename = new BranchRename($from, $to);
    }

    return $this->rename;
  }

  /**
   * Check whether the default branch still has its unversioned name.
   *
   * @param array $answers
   *   The answers, keyed by prompt.
   *
   * @return bool
   *   Whether the user has to rename it by hand.
   */
  public function isPending(array $answers): bool {
    return $this->current($answers) !== NULL && $this->rename($answers)?->isDone() !== TRUE;
  }

  /**
   * Describe how to rename the default branch by hand.
   *
   * @param array $answers
   *   The answers, keyed by prompt.
   *
   * @return string
   *   The reason and the steps, 1 per line.
   */
  public function manualSteps(array $answers): string {
    $rename = $this->rename($answers) ?? new BranchRename((string) $this->current($answers), $this->suggestion());
    $repository = self::repository($answers);
    $is_remote = $rename->mayBeOnOrigin() || ($repository !== NULL && $this->github->defaultBranch($repository) !== NULL);
    $lines = [sprintf('The default branch %s is not versioned. Drupal.org publishes releases from branches such as 1.x. To rename it to %s:', $rename->from, $rename->to)];

    foreach ($rename->steps($is_remote, $repository ?? RepositoryName::fromOrigin()) as $index => $step) {
      $lines[] = sprintf('  %d. %s', $index + 1, $step);
    }

    return implode("\n", $lines);
  }

  /**
   * Check whether the flow asks the question.
   *
   * @param array $answers
   *   The answers, keyed by prompt.
   *
   * @return bool
   *   Whether it does. Without a terminal, a question takes its default, which
   *   would rename the branch, so an install then asks only with the variable.
   */
  protected function isAsked(array $answers): bool {
    if ($this->current($answers) === NULL) {
      return FALSE;
    }

    return $this->isOptional || Prompty::config()['interactive'] || trim((string) getenv('INSTALL_DEFAULT_BRANCH')) !== '';
  }

  /**
   * Check an answer.
   *
   * @param string $branch
   *   The branch.
   * @param array $answers
   *   The answers so far, keyed by prompt.
   *
   * @return string|null
   *   The reason the branch can't be used, or NULL when it can.
   */
  protected function error(string $branch, array $answers): ?string {
    $from = (string) $this->current($answers);

    if ($this->isOptional && $branch === $from) {
      return NULL;
    }

    if (!BranchRename::isVersioned($branch)) {
      return 'Default branch must be a number followed by .x, such as 1.x.';
    }

    if (!BranchFilter::matches($this->branches, $branch)) {
      return sprintf('INSTALL_BRANCHES does not include %s, so the workflows would not run on it.', $branch);
    }

    $repository = self::repository($answers);

    if ((new BranchRename($from, $branch))->isTaken() || ($repository !== NULL && $this->github->hasBranch($repository, $branch))) {
      return sprintf('Branch %s already exists. Pick another name, or change the default branch by hand.', $branch);
    }

    return NULL;
  }

  /**
   * Pick the versioned branch to suggest.
   *
   * @return string
   *   The first versioned branch that the workflows are set to run on, or the
   *   first branch of a new project.
   */
  protected function suggestion(): string {
    return array_values(array_filter($this->branches, BranchRename::isVersioned(...)))[0] ?? BranchRename::FIRST_BRANCH;
  }

  /**
   * Find the default branch, when it needs a versioned name.
   *
   * @param string $repository
   *   The GitHub repository, as 'owner/name', or an empty string for none.
   *
   * @return string|null
   *   The branch, or NULL when there is nothing to rename.
   */
  protected function detect(string $repository): ?string {
    if (!$this->isOptional && WorkflowBranches::isProject()) {
      return NULL;
    }

    $branch = ($repository === '' ? NULL : $this->github->defaultBranch($repository)) ?? Git::originDefaultBranch() ?? Git::currentBranch();

    if ($branch === NULL || BranchRename::isVersioned($branch)) {
      return NULL;
    }

    return $this->branches !== [] && BranchFilter::matches($this->branches, $branch) ? NULL : $branch;
  }

  /**
   * Read the GitHub repository that the answers configure.
   *
   * @param array $answers
   *   The answers, keyed by prompt.
   *
   * @return string|null
   *   The repository, as 'owner/name', or NULL when the GitHub setup is off.
   */
  protected static function repository(array $answers): ?string {
    $repository = (string) ($answers['github_repository'] ?? '');

    return $repository === '' ? NULL : $repository;
  }

}
