<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Github;

use DrevOps\Eddy\Installer\Utils\Git;
use DrevOps\Eddy\Installer\Workflow\BranchFilter;
use DrevOps\Eddy\Installer\Workflow\WorkflowBranches;
use DrevOps\Eddy\Installer\Workflow\WorkflowReader;

/**
 * Renames an unversioned default branch, such as 'main', to a versioned one.
 */
class BranchRename {

  /**
   * The versioned branch that a new project starts on.
   */
  public const FIRST_BRANCH = '1.x';

  /**
   * Whether the default branch has the new name.
   */
  protected bool $isDone = FALSE;

  /**
   * Whether 'origin' may hold the default branch, or NULL before the check.
   */
  protected ?bool $mayBeOnOrigin = NULL;

  /**
   * Constructs the object.
   *
   * @param string $from
   *   The default branch.
   * @param string $to
   *   The versioned branch, such as '1.x'.
   */
  public function __construct(
    public readonly string $from,
    public readonly string $to,
  ) {}

  /**
   * Check whether a branch is named like a release branch of Drupal.org.
   *
   * @param string $branch
   *   The branch.
   *
   * @return bool
   *   Whether the branch is a number followed by '.x', such as '1.x'.
   */
  public static function isVersioned(string $branch): bool {
    return BranchFilter::matches([WorkflowBranches::MAJOR_BRANCHES], $branch);
  }

  /**
   * Check whether the default branch has the new name.
   *
   * @return bool
   *   Whether 'local()' or 'remote()' renamed it.
   *
   * @phpstan-impure
   */
  public function isDone(): bool {
    return $this->isDone;
  }

  /**
   * Check whether 'origin' may hold the default branch.
   *
   * A remote that was added but not fetched has no refs in the clone, so the
   * remote itself is asked.
   *
   * @return bool
   *   Whether the branch is on 'origin' or 'origin' can't be read, so a local
   *   rename alone could leave 'origin' behind.
   */
  public function mayBeOnOrigin(): bool {
    return $this->mayBeOnOrigin ??= $this->isOnOrigin() || $this->isListedByOrigin();
  }

  /**
   * Check whether 'origin' holds the default branch, as the clone records it.
   *
   * @return bool
   *   Whether the clone has a ref of the branch on 'origin'.
   */
  public function isOnOrigin(): bool {
    return Git::rootIsCwd() && Git::hasRef('refs/remotes/origin/' . $this->from);
  }

  /**
   * Check whether the clone holds a branch of the new name.
   *
   * @return bool
   *   Whether a local branch or a branch of 'origin' has the name.
   */
  public function isTaken(): bool {
    return Git::rootIsCwd() && (Git::hasRef('refs/heads/' . $this->to) || Git::hasRef('refs/remotes/origin/' . $this->to));
  }

  /**
   * Rename the default branch on GitHub.
   *
   * GitHub moves the default branch setting and the pull requests that target
   * the branch. It finishes the rename in the background, so a read right after
   * it can still return the old name.
   *
   * @param \DrevOps\Eddy\Installer\Github\Client $client
   *   Sends the requests, or only reads for a dry run.
   * @param string $repository
   *   The repository, as 'owner/name'.
   * @param \DrevOps\Eddy\Installer\Github\Plan $plan
   *   Receives the plan line of the rename.
   *
   * @throws \RuntimeException
   *   When the new name is taken or GitHub refuses the rename.
   */
  public function remote(Client $client, string $repository, Plan $plan = new Plan()): void {
    if (self::existsOnGithub($client, $repository, $this->to)) {
      throw new \RuntimeException(sprintf('branch %s already exists, so pick another name or change the default branch by hand', $this->to));
    }

    $plan->add(Plan::set('SETTING', 'default_branch', '', $this->from, $this->to));
    $response = $client->request('POST', sprintf('repos/%s/branches/%s/rename', $repository, rawurlencode($this->from)), ['new_name' => $this->to]);
    Client::expect($response, 'Administration: write and Contents: write', [201]);
    $this->isDone = $response['status'] !== Client::DRY_RUN;
  }

  /**
   * Check whether a GitHub repository holds a branch.
   *
   * @param \DrevOps\Eddy\Installer\Github\Client $client
   *   Sends the request.
   * @param string $repository
   *   The repository, as 'owner/name'.
   * @param string $branch
   *   The branch.
   *
   * @return bool
   *   Whether the repository holds it.
   *
   * @throws \RuntimeException
   *   When the branch can't be read.
   */
  public static function existsOnGithub(Client $client, string $repository, string $branch): bool {
    $response = $client->request('GET', sprintf('repos/%s/branches/%s', $repository, rawurlencode($branch)));

    if ($response['status'] === 404) {
      return FALSE;
    }

    // GitHub redirects the old name of a renamed branch to the new one.
    return Client::field((array) Client::expect($response, 'Contents: read'), 'name') === $branch;
  }

  /**
   * Rename the default branch in the clone.
   *
   * @param bool $is_remote_renamed
   *   Whether 'remote()' renamed the branch on 'origin'. The refs and the
   *   upstream of the clone then take the new name without a fetch, because
   *   GitHub can still be renaming the branch.
   *
   * @return bool
   *   Whether the clone held anything to rename.
   *
   * @throws \Exception
   *   When the new name is taken or git fails.
   */
  public function local(bool $is_remote_renamed = FALSE): bool {
    if (!Git::rootIsCwd()) {
      return FALSE;
    }

    $is_unborn = Git::currentBranch() === $this->from && !Git::hasRef('HEAD');
    $has_branch = $is_unborn || Git::hasRef('refs/heads/' . $this->from);

    if ($has_branch && Git::hasRef('refs/heads/' . $this->to)) {
      throw new \Exception(sprintf('The local branch %s already exists.', $this->to));
    }

    if ($is_unborn) {
      Git::run(['symbolic-ref', 'HEAD', 'refs/heads/' . $this->to]);
    }
    elseif ($has_branch) {
      Git::run(['branch', '-m', $this->from, $this->to]);
    }

    if ($is_remote_renamed && $this->isFetchedByName()) {
      $refspecs = [self::refspec($this->to), self::refspec($this->from)];
      Git::run(['config', '--fixed-value', '--replace-all', 'remote.origin.fetch', ...$refspecs]);
    }

    $is_on_origin = $is_remote_renamed && $this->isOnOrigin();

    if ($is_on_origin) {
      Git::run(['update-ref', 'refs/remotes/origin/' . $this->to, 'refs/remotes/origin/' . $this->from]);
      Git::run(['symbolic-ref', 'refs/remotes/origin/HEAD', 'refs/remotes/origin/' . $this->to]);
      Git::run(['update-ref', '-d', 'refs/remotes/origin/' . $this->from]);
    }

    if ($is_on_origin && $has_branch) {
      Git::run(['config', 'branch.' . $this->to . '.remote', 'origin']);
      Git::run(['config', 'branch.' . $this->to . '.merge', 'refs/heads/' . $this->to]);
    }

    $this->isDone = $this->isDone || $has_branch;

    return $has_branch || $is_on_origin;
  }

  /**
   * List what to check after the branch was renamed on GitHub.
   *
   * @param \DrevOps\Eddy\Installer\Github\Client $client
   *   Sends the requests.
   * @param string $repository
   *   The repository, as 'owner/name'.
   *
   * @return list<string>
   *   The checks, 1 per line.
   */
  public function followUps(Client $client, string $repository): array {
    $lines = [];
    $response = $client->request('GET', 'repos/' . $repository . '/actions/variables/DEPLOY_BRANCH');

    if ($response['status'] === 200) {
      $lines[] = sprintf('Review the DEPLOY_BRANCH repository variable: it deploys the default branch as %s. Delete it to deploy %s under its own name', Plan::value(Client::field((array) $response['body'], 'value')), $this->to);
    }
    elseif ($response['status'] !== 404) {
      $lines[] = 'Review the DEPLOY_BRANCH repository variable, if you set it: it renames the default branch when it deploys';
    }

    if (!self::workflowsRunOn($this->to)) {
      $lines[] = sprintf('Add %s to the branch filters in .github/workflows, or CI does not run on it', $this->to);
    }
    elseif ($this->isInWorkflows()) {
      $lines[] = sprintf('Remove %s from the branch filters in .github/workflows', $this->from);
    }

    $lines[] = sprintf('In every other clone, run: %s', implode(' && ', $this->commands(TRUE)));
    $lines[] = sprintf('Check the rulesets, the deployment environments and the external services that name %s', $this->from);

    return $lines;
  }

  /**
   * List the steps that rename the branch by hand.
   *
   * @param bool $is_remote
   *   Whether the branch exists on the remote.
   * @param string|null $repository
   *   The GitHub repository, as 'owner/name', or NULL when it isn't known.
   *
   * @return list<string>
   *   The steps, in order.
   */
  public function steps(bool $is_remote, ?string $repository): array {
    $steps = [];

    if ($is_remote) {
      $place = $repository === NULL ? 'on your git host' : sprintf('under Default branch at %s/%s/settings', Client::gitUrl(), $repository);
      $steps[] = sprintf('Rename %s to %s %s', $this->from, $this->to, $place);
    }

    if (Git::rootIsCwd()) {
      // A terminal wraps a long line, so each command is a step of its own.
      foreach ($this->commands($is_remote) as $command) {
        $steps[] = 'Run: ' . $command;
      }
    }

    if ($this->isInWorkflows()) {
      $steps[] = sprintf("Replace %s with '%s' in the branch filters in .github/workflows", $this->from, WorkflowBranches::MAJOR_BRANCHES);
    }

    if ($is_remote) {
      $steps[] = 'Review the DEPLOY_BRANCH repository variable, and the rulesets, the deployment environments and the external services that name the old branch';
    }

    if (!self::workflowsRunOn($this->from)) {
      $steps[] = sprintf('Until the rename, CI does not run on %s, because the branch filters in .github/workflows leave it out', $this->from);
    }

    return $steps;
  }

  /**
   * List the git commands that rename the branch in a clone.
   *
   * @param bool $is_remote
   *   Whether the branch was renamed on 'origin' too.
   *
   * @return list<string>
   *   The commands.
   */
  protected function commands(bool $is_remote): array {
    // Git allows shell operators in a branch name, and the user pastes these.
    $from = preg_match('#^[\w./-]+$#D', $this->from) === 1 ? $this->from : escapeshellarg($this->from);
    $commands = [sprintf('git branch -m %s %s', $from, $this->to)];

    if ($is_remote && $this->isFetchedByName()) {
      $commands[] = sprintf('git config --fixed-value --replace-all remote.origin.fetch %s %s', escapeshellarg(self::refspec($this->to)), escapeshellarg(self::refspec($this->from)));
    }

    if ($is_remote) {
      $commands[] = 'git fetch origin';
      $commands[] = sprintf('git branch -u origin/%1$s %1$s', $this->to);
      $commands[] = 'git remote set-head origin -a';
    }

    return $commands;
  }

  /**
   * Ask 'origin' whether it holds the default branch.
   *
   * @return bool
   *   Whether it does or can't be read. FALSE without an 'origin'.
   */
  protected function isListedByOrigin(): bool {
    if (!Git::rootIsCwd() || Git::run(['config', '--get', 'remote.origin.url'], FALSE)[0] !== 0) {
      return FALSE;
    }

    // With '--exit-code', 2 means that no ref matches.
    return Git::run(['ls-remote', '--exit-code', 'origin', 'refs/heads/' . $this->from], FALSE, ['GIT_TERMINAL_PROMPT' => '0'])[0] !== 2;
  }

  /**
   * Check whether the clone fetches the default branch by its name.
   *
   * @return bool
   *   Whether it does, as after 'git clone --single-branch'. A fetch then fails
   *   when 'origin' no longer holds the name.
   */
  protected function isFetchedByName(): bool {
    $refspecs = Git::rootIsCwd() ? Git::run(['config', '--get-all', 'remote.origin.fetch'], FALSE)[1] : '';

    return in_array(self::refspec($this->from), explode("\n", $refspecs), TRUE);
  }

  /**
   * Build the refspec that fetches 1 branch of 'origin'.
   *
   * @param string $branch
   *   The branch.
   *
   * @return string
   *   The refspec, as 'git clone --single-branch' writes it.
   */
  protected static function refspec(string $branch): string {
    return sprintf('+refs/heads/%1$s:refs/remotes/origin/%1$s', $branch);
  }

  /**
   * Check whether the branch filter of a workflow names the default branch.
   *
   * @return bool
   *   Whether any workflow does.
   */
  protected function isInWorkflows(): bool {
    return in_array(BranchFilter::escape($this->from), array_merge(...self::workflowFilters()), TRUE);
  }

  /**
   * Check whether every workflow runs on pushes to a branch.
   *
   * @param string $branch
   *   The branch.
   *
   * @return bool
   *   Whether each branch filter matches it.
   */
  protected static function workflowsRunOn(string $branch): bool {
    foreach (self::workflowFilters() as $filter) {
      if (!BranchFilter::matches($filter, $branch)) {
        return FALSE;
      }
    }

    return TRUE;
  }

  /**
   * Read the 'push' branch filters of the workflows that the installer sets.
   *
   * @return list<array<int, string>>
   *   The filter of each workflow that has one.
   */
  protected static function workflowFilters(): array {
    $filters = [];

    foreach (WorkflowBranches::FILES as $file) {
      $filters[] = is_file($file) ? array_map(WorkflowReader::scalar(...), WorkflowReader::pushBranches((string) file_get_contents($file))) : [];
    }

    return array_values(array_filter($filters));
  }

}
