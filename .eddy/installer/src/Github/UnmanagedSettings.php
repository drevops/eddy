<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Github;

use DrevOps\Eddy\Installer\Workflow\BranchFilter;

/**
 * Reports the settings of a repository that the setup leaves alone.
 */
class UnmanagedSettings {

  /**
   * Constructs the object.
   *
   * @param \DrevOps\Eddy\Installer\Github\Client $client
   *   Sends the requests.
   * @param string $repository
   *   The repository, as 'owner/name'.
   * @param \DrevOps\Eddy\Installer\Github\Plan $plan
   *   Receives a line for each setting.
   */
  public function __construct(
    protected Client $client,
    protected string $repository,
    protected Plan $plan,
  ) {}

  /**
   * Report what the setup doesn't manage but that overlaps what it manages.
   *
   * Rulesets of other names, classic branch protection on the branches that
   * the default branch ruleset covers, other environments that hold a deploy
   * secret and organization secrets named like a deploy secret are reported.
   * A read that fails reports an UNREADABLE line, because GitHub answers 404
   * for a token without access as for a missing setting.
   *
   * @param array $state
   *   The repository, as GitHub returns it.
   * @param list<string> $selected
   *   The selected settings, as keys of 'GithubPrompts::options()'.
   */
  public function report(array $state, array $selected): void {
    $path = 'repos/' . $this->repository;
    $reads = [];

    if (array_intersect(['tag_ruleset', 'version_branch_ruleset', 'branch_ruleset'], $selected) !== []) {
      $reads['rulesets'] = function () use ($path): void {
        $managed = [['tags', 'tag'], ['version-branches', 'branch'], ['default-branch', 'branch']];

        foreach ($this->client->list($path . '/rulesets?includes_parents=true', 'Administration: read') as $ruleset) {
          $source = Client::field($ruleset, 'source_type') === '' ? 'Repository' : Client::field($ruleset, 'source_type');

          if ($source === 'Repository' && in_array([Client::field($ruleset, 'name'), Client::field($ruleset, 'target')], $managed, TRUE)) {
            continue;
          }

          $this->plan->add(sprintf('UNMANAGED ruleset %s target=%s source=%s', Plan::value(Client::field($ruleset, 'name')), Plan::value(Client::field($ruleset, 'target')), Plan::value($source)));
        }
      };
    }

    if (in_array('branch_ruleset', $selected, TRUE)) {
      $reads['branch_protection'] = function () use ($path, $state): void {
        $default_branch = (string) ($state['default_branch'] ?? 'main');
        $admin = ($state['permissions']['admin'] ?? FALSE) === TRUE;

        foreach ($this->client->list($path . '/branches?protected=true', 'Metadata: read') as $branch) {
          $name = Client::field($branch, 'name');

          if ($name !== $default_branch && !BranchFilter::matches(Rulesets::MAJOR_BRANCH_PATTERNS, $name)) {
            continue;
          }

          $response = $this->client->request('GET', $path . '/branches/' . rawurlencode($name) . '/protection');

          try {
            Client::expect($response, 'Administration: read');
            $this->plan->add(sprintf('UNMANAGED branch_protection %s', Plan::value($name)));
          }
          catch (\RuntimeException $exception) {
            // Only an admin's 404 means that the branch has no protection.
            if ($response['status'] !== 404 || !$admin) {
              $this->plan->add(sprintf('UNREADABLE branch_protection %s (%s)', Plan::value($name), $exception->getMessage()));
            }
          }
        }
      };
    }

    if (in_array('release_environment', $selected, TRUE)) {
      $environments = new Environments($this->client, $this->repository, $this->plan);

      $reads['environments'] = function () use ($path, $environments): void {
        foreach ($this->client->list($path . '/environments', 'Actions: read', 'environments') as $environment) {
          $name = Client::field($environment, 'name');

          if (in_array(strtolower($name), [Environments::RELEASE, Environments::CANARY], TRUE)) {
            continue;
          }

          $secrets = array_intersect(Environments::DEPLOY_SECRETS, $environments->secretNames($path . '/environments/' . rawurlencode($name) . '/secrets', 'Environments: read'));

          if ($secrets !== []) {
            $this->plan->add(sprintf('UNMANAGED environment %s secrets=%s', Plan::value($name), implode(',', $secrets)));
          }
        }
      };

      $reads['organization_secrets'] = function () use ($path, $environments): void {
        foreach (array_intersect(Environments::DEPLOY_SECRETS, $environments->secretNames($path . '/actions/organization-secrets', 'Secrets: read')) as $name) {
          $this->plan->add(sprintf('UNMANAGED secret %s source=organization', $name));
        }
      };
    }

    foreach ($reads as $name => $read) {
      try {
        $read();
      }
      catch (\RuntimeException $exception) {
        $this->plan->add(sprintf('UNREADABLE %s (%s)', $name, $exception->getMessage()));
      }
    }
  }

}
