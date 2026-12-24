<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Github;

/**
 * Applies the general, label and security settings of a repository.
 */
class RepositorySettings {

  /**
   * Constructs the object.
   *
   * @param \DrevOps\Eddy\Installer\Github\Client $client
   *   Sends the requests.
   * @param string $repository
   *   The repository, as 'owner/name'.
   * @param \DrevOps\Eddy\Installer\Github\Plan $plan
   *   Receives a line for each difference.
   */
  public function __construct(
    protected Client $client,
    protected string $repository,
    protected Plan $plan = new Plan(),
  ) {}

  /**
   * Apply the general settings.
   *
   * @param array $state
   *   The repository, as GitHub returns it.
   *
   * @return string
   *   What changed.
   */
  public function applyGeneral(array $state): string {
    $desired = [
      'allow_merge_commit' => FALSE,
      'allow_squash_merge' => TRUE,
      'allow_rebase_merge' => TRUE,
      'squash_merge_commit_title' => 'PR_TITLE',
      'squash_merge_commit_message' => 'BLANK',
      'allow_auto_merge' => TRUE,
      'allow_update_branch' => TRUE,
      'delete_branch_on_merge' => TRUE,
      'has_issues' => TRUE,
      'has_wiki' => FALSE,
      'has_projects' => FALSE,
      'has_discussions' => FALSE,
    ];

    $changes = array_filter($desired, static fn(mixed $value, string $key): bool => ($state[$key] ?? NULL) !== $value, ARRAY_FILTER_USE_BOTH);

    if ($changes === []) {
      return 'unchanged';
    }

    foreach ($changes as $key => $value) {
      $this->plan->add(Plan::set('SETTING', $key, '', $state[$key] ?? NULL, $value));
    }

    // GitHub validates the squash title and message as a pair.
    if (isset($changes['squash_merge_commit_title']) || isset($changes['squash_merge_commit_message'])) {
      $changes['squash_merge_commit_title'] = $desired['squash_merge_commit_title'];
      $changes['squash_merge_commit_message'] = $desired['squash_merge_commit_message'];
    }

    Client::expect($this->client->request('PATCH', 'repos/' . $this->repository, $changes), 'Administration: write');

    return 'updated ' . implode(', ', array_keys($changes));
  }

  /**
   * Define the labels of the repository.
   *
   * @return array<string, array{string, string}>
   *   Map of label name to its color and description.
   */
  public static function labels(): array {
    return [
      'AUTOMERGE' => ['934BF4', 'Pull request has been approved and set to automerge'],
      'BLOCKED' => ['D93F0B', 'Issue or pull request is blocked'],
      'CONFLICT' => ['BC143E', 'Pull request has a conflict that needs to be resolved before it can be merged'],
      'Dependencies' => ['62E795', 'Pull request was raised automatically by a dependency bot'],
      'DO NOT MERGE' => ['D93F0B', 'Do not merge this pull request'],
      'Do not review' => ['D93F0B', 'Do not review this pull request'],
      'Needs review' => ['5319E7', 'Pull request needs a review from assigned developers'],
      'Ready for test' => ['0E8A16', 'Pull request is ready for manual testing'],
      'Ready to be merged' => ['C2E0C6', 'Pull request is ready to be merged (assigned after testing is complete)'],
      'Requires more work' => [
        'B60205',
        'Pull request was reviewed and reviewer(s) asked to work further on the pull request',
      ],
      'UPSTREAM' => ['FBCA04', 'Issue or pull request is related to an upstream project'],
      'URGENT' => ['D93F0B', 'Pull request needs to be urgently reviewed'],
    ];
  }

  /**
   * Apply the labels.
   *
   * GitHub matches label names without regard to case, so a label that differs
   * only in case is renamed rather than duplicated.
   *
   * @param bool $prune
   *   Whether to delete the labels that are not in the list.
   *
   * @return string
   *   The number of labels created, updated, unchanged and deleted.
   */
  public function applyLabels(bool $prune): string {
    $existing = [];

    foreach ($this->client->list('repos/' . $this->repository . '/labels', 'Issues: read') as $label) {
      $existing[strtolower(Client::field($label, 'name'))] = $label;
    }

    $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0];

    foreach (self::labels() as $name => [$color, $description]) {
      $current = $existing[strtolower($name)] ?? NULL;
      unset($existing[strtolower($name)]);

      if ($current === NULL) {
        $label = ['name' => $name, 'color' => $color, 'description' => $description];
        $this->plan->add(Plan::line('LABEL', $name, 'ADD', 'color=' . Plan::value($color), 'description=' . Plan::value($description)));
        Client::expect($this->client->request('POST', 'repos/' . $this->repository . '/labels', $label), 'Issues: write', [201]);
        $counts['created']++;
        continue;
      }

      if (Client::field($current, 'name') === $name && strcasecmp(Client::field($current, 'color'), $color) === 0 && Client::field($current, 'description') === $description) {
        $counts['unchanged']++;
        continue;
      }

      foreach (['name' => $name, 'color' => $color, 'description' => $description] as $field => $value) {
        // GitHub stores a color in either case.
        $differs = $field === 'color' ? strcasecmp(Client::field($current, $field), $value) !== 0 : Client::field($current, $field) !== $value;

        if ($differs) {
          $this->plan->add(Plan::set('LABEL', Client::field($current, 'name'), $field, Client::field($current, $field), $value));
        }
      }

      $label = ['new_name' => $name, 'color' => $color, 'description' => $description];
      Client::expect($this->client->request('PATCH', 'repos/' . $this->repository . '/labels/' . rawurlencode(Client::field($current, 'name')), $label), 'Issues: write');
      $counts['updated']++;
    }

    // A server resolves a '.' or '..' path segment, even percent-encoded, so a
    // DELETE of such a label can reach another resource of the repository.
    $is_removable = static fn(array $label): bool => !in_array(Client::field($label, 'name'), ['.', '..'], TRUE);
    $removable = $prune ? array_filter($existing, $is_removable) : [];

    foreach ($existing as $key => $label) {
      $this->plan->add(Plan::line('LABEL', Client::field($label, 'name'), isset($removable[$key]) ? 'REMOVE' : 'KEEP'));
    }

    if ($prune) {
      foreach ($removable as $label) {
        Client::expect($this->client->request('DELETE', 'repos/' . $this->repository . '/labels/' . rawurlencode(Client::field($label, 'name'))), 'Issues: write', [204]);
      }

      $counts['deleted'] = count($removable);
    }

    return implode(', ', array_map(static fn(string $key, int $count): string => $count . ' ' . $key, array_keys($counts), $counts));
  }

  /**
   * Turn on secret scanning and push protection.
   *
   * @param array $state
   *   The repository, as GitHub returns it.
   *
   * @return string
   *   What changed.
   */
  public function applySecretScanning(array $state): string {
    // Secret scanning on a private repository needs GitHub Secret Protection.
    if (($state['private'] ?? FALSE) === TRUE) {
      throw new \RuntimeException('needs a public repository', Client::SKIPPED);
    }

    $features = array_filter(['secret_scanning', 'secret_scanning_push_protection'], static fn(string $feature): bool => ($state['security_and_analysis'][$feature]['status'] ?? '') !== 'enabled');

    if ($features === []) {
      return 'unchanged';
    }

    foreach ($features as $feature) {
      $this->plan->add(Plan::set('SETTING', $feature, '', $state['security_and_analysis'][$feature]['status'] ?? NULL, 'enabled'));
    }

    Client::expect($this->client->request('PATCH', 'repos/' . $this->repository, ['security_and_analysis' => array_fill_keys($features, ['status' => 'enabled'])]), 'Administration: write');

    return 'enabled ' . implode(', ', $features);
  }

  /**
   * Turn on Dependabot alerts.
   *
   * @return string
   *   What changed.
   */
  public function applyDependabotAlerts(): string {
    $path = 'repos/' . $this->repository . '/vulnerability-alerts';
    $response = $this->client->request('GET', $path);

    // GitHub answers 204 when the alerts are on and 404 when they are off.
    if ($response['status'] !== 404) {
      Client::expect($response, 'Administration: read', [204]);

      return 'unchanged';
    }

    $this->plan->add(Plan::set('SETTING', 'vulnerability_alerts', '', FALSE, TRUE));
    Client::expect($this->client->request('PUT', $path), 'Administration: write', [204]);

    return 'enabled';
  }

  /**
   * Turn on private vulnerability reporting.
   *
   * @param bool $private
   *   Whether the repository is private.
   *
   * @return string
   *   What changed.
   */
  public function applyVulnerabilityReporting(bool $private): string {
    if ($private) {
      throw new \RuntimeException('needs a public repository', Client::SKIPPED);
    }

    $path = 'repos/' . $this->repository . '/private-vulnerability-reporting';

    if ((((array) Client::expect($this->client->request('GET', $path), 'Administration: read'))['enabled'] ?? FALSE) === TRUE) {
      return 'unchanged';
    }

    $this->plan->add(Plan::set('SETTING', 'private_vulnerability_reporting', '', FALSE, TRUE));
    Client::expect($this->client->request('PUT', $path), 'Administration: write', [204]);

    return 'enabled';
  }

  /**
   * Make the default workflow token read-only.
   *
   * @return string
   *   What changed.
   */
  public function applyWorkflowToken(): string {
    $path = 'repos/' . $this->repository . '/actions/permissions/workflow';
    $current = ((array) Client::expect($this->client->request('GET', $path), 'Administration: read'))['default_workflow_permissions'] ?? NULL;

    if ($current === 'read') {
      return 'unchanged';
    }

    $this->plan->add(Plan::set('SETTING', 'default_workflow_permissions', '', $current, 'read'));
    Client::expect($this->client->request('PUT', $path, ['default_workflow_permissions' => 'read']), 'Administration: write', [204]);

    return 'set to read-only';
  }

  /**
   * Turn on immutable releases.
   *
   * GitHub can still report the setting as off right after turning it on, so
   * it is read back and turned on 1 more time.
   *
   * @return string
   *   What changed.
   */
  public function applyImmutableReleases(): string {
    $path = 'repos/' . $this->repository . '/immutable-releases';
    $read = function () use ($path): array {
      $response = $this->client->request('GET', $path);

      return $response['status'] === 404 ? [] : (array) Client::expect($response, 'Administration: read');
    };

    $current = $read();

    if (($current['enforced_by_owner'] ?? FALSE) === TRUE) {
      return 'unchanged (enforced by the owner)';
    }

    if (($current['enabled'] ?? FALSE) === TRUE) {
      return 'unchanged';
    }

    $this->plan->add(Plan::set('SETTING', 'immutable_releases', '', FALSE, TRUE));

    for ($attempt = 1; $attempt <= 2; $attempt++) {
      $response = $this->client->request('PUT', $path);
      Client::expect($response, 'Administration: write', [204]);

      // A dry run sent nothing, so reading the setting back would find it off.
      if ($response['status'] === Client::DRY_RUN || ($read()['enabled'] ?? FALSE) === TRUE) {
        return 'enabled';
      }
    }

    throw new \RuntimeException('still disabled after 2 attempts');
  }

}
