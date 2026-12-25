<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Github;

/**
 * Configures the GitHub repository of a project, or plans it.
 */
class GithubSetup {

  /**
   * The line that ends the report of a failed GitHub setup.
   */
  public const RETRY = 'To retry, run the github command of the installer: https://eddy.drevops.com/installation#configure-an-existing-project';

  /**
   * The repository of the last 'configure()' run.
   */
  protected ?Repository $repository = NULL;

  /**
   * The status of each repository that 'repositoryStatus()' has read.
   *
   * @var array<string, string>
   */
  protected array $statuses = [];

  /**
   * The default branch of each repository that holds commits.
   *
   * @var array<string, string>
   */
  protected array $defaultBranches = [];

  /**
   * Constructs the object.
   *
   * @param \DrevOps\Eddy\Installer\Github\Client $client
   *   Sends the requests.
   */
  public function __construct(
    protected Client $client,
  ) {}

  /**
   * Build the default repository from the login of the token.
   *
   * @param string $name
   *   The repository name.
   *
   * @return string
   *   The repository as 'login/name', or an empty string when the token can't
   *   read its login.
   */
  public function defaultRepository(string $name): string {
    try {
      $user = Client::expect($this->client->request('GET', 'user'), 'Metadata: read');
    }
    catch (\Exception) {
      return '';
    }

    return is_array($user) && is_string($user['login'] ?? NULL) ? $user['login'] . '/' . $name : '';
  }

  /**
   * Read whether a GitHub repository is missing, empty or ready.
   *
   * The question that offers to create the repository asks this on every
   * redraw, so the answer is kept per repository.
   *
   * @param string $repository
   *   The repository, as 'owner/name'.
   *
   * @return string
   *   'missing' when the token can't read the repository, 'empty' when it holds
   *   no commits, or 'ready'. A failed request counts as 'ready', so the setup
   *   step reports the error.
   */
  public function repositoryStatus(string $repository): string {
    return $this->statuses[$repository] ??= $this->readStatus($repository);
  }

  /**
   * Read the default branch of a GitHub repository.
   *
   * @param string $repository
   *   The repository, as 'owner/name'.
   *
   * @return string|null
   *   The branch, or NULL when the repository is missing, holds no commits or
   *   can't be read. GitHub names a default branch for an empty repository too,
   *   but its first push replaces that name.
   */
  public function defaultBranch(string $repository): ?string {
    return $this->repositoryStatus($repository) === 'ready' ? $this->defaultBranches[$repository] ?? NULL : NULL;
  }

  /**
   * Check whether a GitHub repository holds a branch.
   *
   * @param string $repository
   *   The repository, as 'owner/name'.
   * @param string $branch
   *   The branch.
   *
   * @return bool
   *   Whether it does. A failed request counts as no, so the setup step reports
   *   the error.
   */
  public function hasBranch(string $repository, string $branch): bool {
    try {
      return BranchRename::existsOnGithub($this->client, $repository, $branch);
    }
    catch (\RuntimeException) {
      return FALSE;
    }
  }

  /**
   * Check whether 'configure()' committed the project.
   *
   * @return bool
   *   Whether the project was committed, also when the setup then failed.
   */
  public function isCommitted(): bool {
    return $this->repository?->isCommitted() ?? FALSE;
  }

  /**
   * Configure the GitHub repository.
   *
   * Each setting reads the repository and changes only what differs, so a run
   * repeats safely. A setting that the token or the plan doesn't allow is
   * skipped, and the other settings still run.
   *
   * @param array{repository: string, create: bool, visibility: string|null, settings: list<string>, labels_prune: bool, branch_rename?: \DrevOps\Eddy\Installer\Github\BranchRename|null} $settings
   *   The settings that 'GithubPrompts::settings()' builds.
   *
   * @return list<string>
   *   The line that reports each setting.
   *
   * @throws \Exception
   *   When a setting failed, with every line as the message.
   */
  public function configure(array $settings): array {
    $name = $settings['repository'];
    $repository = new Repository($this->client, $name);
    $this->repository = $repository;

    $repository->checkOrigin();

    $lines = [];
    $failed = FALSE;
    $rename = $settings['branch_rename'] ?? NULL;
    $state = $repository->state();

    // A repository that a failed push left empty gets its first push on the
    // next run.
    if ($state === NULL || $repository->isEmpty()) {
      if (!$settings['create']) {
        throw new \Exception(sprintf("GitHub repository %s does not exist, holds no commits, or the token can't access it. Answer yes to 'Create the repository' to create it and push the project.", $name));
      }

      // Git rejects an invalid branch name, so the name is checked before the
      // repository exists.
      $branch = Repository::initialBranch();

      // An empty repository that was deleted after the questions asks no
      // visibility, so nothing decides the visibility of a new one.
      if ($state === NULL && $settings['visibility'] === NULL) {
        throw new \Exception(sprintf('GitHub repository %s no longer exists. Answer the questions again to choose the visibility of a new one.', $name));
      }

      if ($state === NULL) {
        $lines[] = 'Repository: ' . $repository->create($settings['visibility'] === 'private');
      }
      // A repository that appeared after the visibility answer can be public
      // when private was asked for, so nothing is pushed to it.
      elseif ($settings['visibility'] !== NULL && (($state['private'] ?? FALSE) === TRUE) !== ($settings['visibility'] === 'private')) {
        throw new \Exception(sprintf('GitHub repository %s already exists and is not %s. Change its visibility on GitHub or answer the questions again.', $name, $settings['visibility']));
      }

      // The first push names the default branch of the repository.
      if ($rename?->from === $branch) {
        $rename->local();
        $branch = $rename->to;
        $lines[] = sprintf('Default branch: renamed %s to %s before the first push', $rename->from, $rename->to);
      }

      $lines[] = 'Push: ' . $repository->push($branch);
      $state = $repository->state() ?? throw new \Exception(sprintf('GitHub repository %s was created but could not be read.', $name));
    }

    // The environments and the required checks are built from the default
    // branch, so the rename goes first.
    if ($rename instanceof BranchRename && !$rename->isDone()) {
      $lines[] = self::report('Default branch', fn(): string => $this->renameBranch($rename, $state, $name), $failed);

      if ($rename->isDone()) {
        $state['default_branch'] = $rename->to;

        foreach ($rename->followUps($this->client, $name) as $line) {
          $lines[] = 'Default branch: ' . $line;
        }
      }
    }

    foreach ($this->sections($this->client, $state, $settings) as $label => $apply) {
      $lines[] = self::report($label, $apply, $failed);
    }

    if ($failed) {
      throw new \Exception(implode("\n", $lines));
    }

    return $lines;
  }

  /**
   * Configure the GitHub repository as the last step of an installation.
   *
   * An installer in an empty directory removes the project when the install
   * fails, so a failure here reports its lines instead of failing the install.
   *
   * @param array{repository: string, create: bool, visibility: string|null, settings: list<string>, labels_prune: bool, branch_rename?: \DrevOps\Eddy\Installer\Github\BranchRename|null} $settings
   *   The settings that 'GithubPrompts::settings()' builds.
   *
   * @return list<string>
   *   The line that reports each setting, and the retry instruction after a
   *   failure.
   */
  public function installStep(array $settings): array {
    try {
      return $this->configure($settings);
    }
    catch (\Exception $exception) {
      return [...explode("\n", $exception->getMessage()), self::RETRY];
    }
  }

  /**
   * Check whether the lines of the GitHub setup report a failure.
   *
   * @param array<mixed> $lines
   *   The lines that 'installStep()' returns, as the flow passes them.
   *
   * @return bool
   *   Whether the setup failed.
   */
  public static function isFailed(array $lines): bool {
    return in_array(self::RETRY, $lines, TRUE);
  }

  /**
   * List what the setup would change in the GitHub repository.
   *
   * Every write is answered without being sent, so each setting runs the steps
   * of 'configure()' and reports each difference it acts on as a plan
   * line. A setting that can't be read reports an UNREADABLE line, and one that
   * the plan or the visibility rules out a SKIPPED line. The rulesets, branch
   * protection, environments and secrets that the setup doesn't manage, but
   * that cover the same branches or deploy secrets, follow as UNMANAGED lines.
   *
   * @param array{repository: string, create: bool, visibility: string|null, settings: list<string>, labels_prune: bool, branch_rename?: \DrevOps\Eddy\Installer\Github\BranchRename|null} $settings
   *   The settings that 'GithubPrompts::settings()' builds.
   *
   * @return list<string>
   *   The plan lines, in the order of the settings.
   *
   * @throws \Exception
   *   When the repository doesn't exist, holds no commits or can't be read.
   */
  public function plan(array $settings): array {
    $client = $this->client->readOnly();
    $name = $settings['repository'];
    $repository = new Repository($client, $name);

    $repository->checkOrigin();

    $state = $repository->state();

    if ($state === NULL || $repository->isEmpty()) {
      throw new \Exception(sprintf("GitHub repository %s does not exist, holds no commits, or the token can't access it, so it has no settings to compare.", $name));
    }

    $plan = new Plan();
    $rename = $settings['branch_rename'] ?? NULL;
    $default_branch = Client::field($state, 'default_branch');
    $sections = [];

    if ($rename instanceof BranchRename) {
      $sections['Default branch'] = fn(): string => $this->renameBranch($rename, $state, $name, $client, $plan);
      $state['default_branch'] = $rename->to;
    }
    elseif ($default_branch !== '' && !BranchRename::isVersioned($default_branch)) {
      $plan->add(Plan::line('SETTING', 'default_branch', 'KEEP', Plan::value($default_branch)));
    }

    foreach ([...$sections, ...$this->sections($client, $state, $settings, $plan)] as $label => $apply) {
      try {
        $apply();
      }
      catch (\RuntimeException $exception) {
        $status = $exception->getCode() === Client::SKIPPED ? 'SKIPPED' : 'UNREADABLE';
        $plan->add(sprintf('%s %s (%s)', $status, str_replace(' ', '_', strtolower($label)), $exception->getMessage()));
      }
    }

    (new UnmanagedSettings($client, $name, $plan))->report($state, $settings['settings']);

    return $plan->lines();
  }

  /**
   * Rename the default branch on GitHub and in the clone.
   *
   * @param \DrevOps\Eddy\Installer\Github\BranchRename $rename
   *   The rename.
   * @param array $state
   *   The repository, as GitHub returns it.
   * @param string $repository
   *   The repository, as 'owner/name'.
   * @param \DrevOps\Eddy\Installer\Github\Client|null $client
   *   Sends the requests in place of the client of the setup, such as a client
   *   that only reads for a dry run.
   * @param \DrevOps\Eddy\Installer\Github\Plan $plan
   *   Receives the plan line.
   *
   * @return string
   *   What changed.
   *
   * @throws \RuntimeException
   *   When the branch can't be renamed on GitHub.
   */
  protected function renameBranch(BranchRename $rename, array $state, string $repository, ?Client $client = NULL, Plan $plan = new Plan()): string {
    $default_branch = Client::field($state, 'default_branch');

    if ($default_branch !== $rename->from) {
      throw new \RuntimeException(sprintf('the default branch on GitHub is %s, not %s', Plan::value($default_branch), Plan::value($rename->from)));
    }

    $rename->remote($client ?? $this->client, $repository, $plan);

    if (!$rename->isDone()) {
      return 'unchanged';
    }

    // GitHub has the new name at this point, so a clone that git can't update
    // changes the report only.
    try {
      $where = $rename->local(TRUE) ? 'on GitHub and in this clone' : 'on GitHub';
    }
    catch (\Exception $exception) {
      $where = sprintf('on GitHub only, so rename it in this clone by hand. %s', $exception->getMessage());
    }

    return sprintf('renamed %s to %s %s', $rename->from, $rename->to, $where);
  }

  /**
   * Apply a setting and build the line that reports it.
   *
   * @param string $label
   *   The label of the setting.
   * @param \Closure $apply
   *   Applies the setting and returns the change.
   * @param bool $failed
   *   Set to TRUE when the setting failed rather than being skipped.
   *
   * @return string
   *   The line.
   */
  protected static function report(string $label, \Closure $apply, bool &$failed): string {
    try {
      return $label . ': ' . $apply();
    }
    catch (\RuntimeException $exception) {
      $skipped = in_array($exception->getCode(), [Client::SKIPPED, Client::FORBIDDEN], TRUE);
      $failed = $failed || !$skipped;

      return sprintf('%s: %s (%s)', $label, $skipped ? 'skipped' : 'failed', $exception->getMessage());
    }
  }

  /**
   * List the settings to apply, in order.
   *
   * @param \DrevOps\Eddy\Installer\Github\Client $client
   *   Sends the requests, or only reads for a dry run.
   * @param array $state
   *   The repository, as GitHub returns it.
   * @param array{repository: string, create: bool, visibility: string|null, settings: list<string>, labels_prune: bool, branch_rename?: \DrevOps\Eddy\Installer\Github\BranchRename|null} $settings
   *   The settings that 'GithubPrompts::settings()' builds.
   * @param \DrevOps\Eddy\Installer\Github\Plan|null $plan
   *   Receives each plan line in a dry run, or NULL when the settings apply.
   *
   * @return array<string, \Closure(): string>
   *   Map of the label of each selected setting to the function that applies it
   *   and reports the change.
   */
  protected function sections(Client $client, array $state, array $settings, ?Plan $plan = NULL): array {
    $name = $settings['repository'];
    $private = ($state['private'] ?? FALSE) === TRUE;
    $default_branch = (string) ($state['default_branch'] ?? 'main');
    $selected = array_flip($settings['settings']);
    $sections = [];
    // A dry run creates no environment, so the deploy secrets are compared with
    // the environments that the environment settings would create.
    $planned_environments = $plan instanceof Plan ? [Environments::RELEASE, Environments::CANARY] : [];
    $plan ??= new Plan();
    $repository_settings = new RepositorySettings($client, $name, $plan);
    $checks = RequiredChecks::names($private, $default_branch);
    $major_branches = RequiredChecks::coverMajorBranches($private, $checks);
    $environments = new Environments($client, $name, $plan, $major_branches);
    $rulesets = new Rulesets($client, $name, $plan);

    if (isset($selected['general'])) {
      $sections['General settings'] = static fn(): string => $repository_settings->applyGeneral($state);
    }

    if (isset($selected['labels'])) {
      $sections['Labels'] = static fn(): string => $repository_settings->applyLabels($settings['labels_prune']);
    }

    if (isset($selected['security'])) {
      $sections['Secret scanning'] = static fn(): string => $repository_settings->applySecretScanning($state);
      $sections['Dependabot alerts'] = $repository_settings->applyDependabotAlerts(...);
      $sections['Private vulnerability reporting'] = static fn(): string => $repository_settings->applyVulnerabilityReporting($private);
      $sections['Workflow token'] = $repository_settings->applyWorkflowToken(...);
    }

    if (isset($selected['immutable_releases'])) {
      $sections['Immutable releases'] = $repository_settings->applyImmutableReleases(...);
    }

    if (isset($selected['release_environment'])) {
      $sections['Release environment'] = static fn(): string => $environments->applyRelease($default_branch);
      $sections['Canary environment'] = static fn(): string => $environments->applyCanary($default_branch);
      $sections['Deploy secrets'] = static fn(): string => $environments->applyDeploySecrets($planned_environments);
    }

    if (isset($selected['tag_ruleset'])) {
      $sections['Tag ruleset'] = static fn(): string => $rulesets->apply(Rulesets::tag());
    }

    if (isset($selected['version_branch_ruleset'])) {
      $sections['Version branch ruleset'] = static fn(): string => $rulesets->apply(Rulesets::versionBranch());
    }

    if (isset($selected['branch_ruleset'])) {
      $sections['Default branch ruleset'] = static function () use ($rulesets, $private, $default_branch, $checks, $major_branches): string {
        $tools = RequiredChecks::codeScanningTools($private, $default_branch);
        $other_checks = RequiredChecks::otherNames($private, $default_branch, $major_branches);

        return $rulesets->apply(Rulesets::branch($checks, $major_branches, $tools), $other_checks);
      };

      // A required test job fails on an upload that Codecov rejects.
      if (Codecov::isGated()) {
        $codecov = new Codecov($client, $name, $plan);
        $sections['Codecov upload'] = $codecov->apply(...);
      }
    }

    return $sections;
  }

  /**
   * Read whether a repository is missing, empty or ready.
   *
   * @param string $name
   *   The repository, as 'owner/name'.
   *
   * @return string
   *   The status that 'repositoryStatus()' returns.
   */
  protected function readStatus(string $name): string {
    $repository = new Repository($this->client, $name);

    try {
      $state = $repository->state();

      if ($state === NULL) {
        return 'missing';
      }

      if ($repository->isEmpty()) {
        return 'empty';
      }

      $default_branch = Client::field($state, 'default_branch');

      if ($default_branch !== '') {
        $this->defaultBranches[$name] = $default_branch;
      }

      return 'ready';
    }
    catch (\RuntimeException) {
      return 'ready';
    }
  }

}
