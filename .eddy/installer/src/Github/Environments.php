<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Github;

use DrevOps\Eddy\Installer\Utils\Strings;
use DrevOps\Eddy\Installer\Workflow\BranchFilter;

/**
 * Applies the deployment environments of a repository.
 */
class Environments {

  /**
   * The environment that gates the deployment of a version tag.
   */
  public const RELEASE = 'release';

  /**
   * The environment of the default branch and '.x' branch deployments.
   */
  public const CANARY = 'canary';

  /**
   * The branch policy of an environment that allows only the branches it names.
   */
  public const CUSTOM_BRANCH_POLICY = ['protected_branches' => FALSE, 'custom_branch_policies' => TRUE];

  /**
   * The secrets that 'deploy.yml' reads from the deployment environments.
   */
  public const DEPLOY_SECRETS = ['DEPLOY_SSH_KEY', 'DEPLOY_REMOTE', 'DEPLOY_USER_NAME', 'DEPLOY_USER_EMAIL'];

  /**
   * The deploy switch that 'deploy.yml' reads from a repository variable.
   */
  public const PROCEED_SECRET = 'DEPLOY_PROCEED';

  /**
   * Constructs the object.
   *
   * @param \DrevOps\Eddy\Installer\Github\Client $client
   *   Sends the requests.
   * @param string $repository
   *   The repository, as 'owner/name'.
   * @param \DrevOps\Eddy\Installer\Github\Plan $plan
   *   Receives a line for each difference.
   * @param bool $majorBranches
   *   Whether the environments allow the major branches.
   */
  public function __construct(
    protected Client $client,
    protected string $repository,
    protected Plan $plan = new Plan(),
    protected bool $majorBranches = TRUE,
  ) {}

  /**
   * Create or update the environment that gates the deployment of a tag.
   *
   * It requires a review from the token's user, unless it already names
   * reviewers, and allows that user to approve their own deployment.
   *
   * @param string $default_branch
   *   The default branch of the repository.
   *
   * @return string
   *   What changed.
   */
  public function applyRelease(string $default_branch): string {
    $body = function (?array $environment): ?array {
      $user = (array) Client::expect($this->client->request('GET', 'user'), 'Metadata: read');

      return self::releaseBody($environment, (int) Client::field($user, 'id'));
    };

    return $this->apply(self::RELEASE, $default_branch, $body, ' with a required review');
  }

  /**
   * Create or update the environment of the branch deployments.
   *
   * It has no reviewers, and an existing one keeps its protection rules.
   *
   * @param string $default_branch
   *   The default branch of the repository.
   *
   * @return string
   *   What changed.
   */
  public function applyCanary(string $default_branch): string {
    return $this->apply(self::CANARY, $default_branch, self::canaryBody(...), '');
  }

  /**
   * Create or update a deployment environment that allows the major branches.
   *
   * The environment allows the branches of 'branches()',
   * and every other branch and tag policy goes, such as a '1.x' that an earlier
   * setup named. A pull request job runs on its merge ref, so it can't enter
   * the environment or read its secrets.
   *
   * @param string $name
   *   The environment.
   * @param string $default_branch
   *   The default branch of the repository.
   * @param \Closure $body
   *   Takes the environment, or NULL when it does not exist, and returns the
   *   body of the PUT that brings it up to date, or NULL when it needs none.
   * @param string $suffix
   *   The text that ends the report of a change.
   *
   * @return string
   *   What changed.
   */
  public function apply(string $name, string $default_branch, \Closure $body, string $suffix = ''): string {
    $path = 'repos/' . $this->repository . '/environments/' . $name;
    $response = $this->client->request('GET', $path);
    $environment = $response['status'] === 404 ? NULL : (array) Client::expect($response, 'Actions: read');
    $update = $body($environment);

    if ($environment === NULL) {
      $this->plan->add(Plan::line('ENVIRONMENT', $name, 'ADD'));
    }

    if ($update !== NULL) {
      $current = self::rules($environment);
      $current['deployment_branch_policy'] = $environment['deployment_branch_policy'] ?? NULL;
      $current['can_admins_bypass'] = $environment['can_admins_bypass'] ?? NULL;

      foreach ($update as $key => $value) {
        if (Rulesets::normalize($current[$key] ?? NULL) !== Rulesets::normalize($value)) {
          $this->plan->add(Plan::set('ENVIRONMENT', $name, $key, $current[$key] ?? NULL, $value));
        }
      }

      Client::expect($this->client->request('PUT', $path, $update), 'Administration: write');
    }

    // GitHub refuses a branch policy unless the environment uses custom ones.
    $policy = ($update ?? $environment)['deployment_branch_policy'] ?? NULL;
    $wanted = self::branches($default_branch, $this->majorBranches);
    $missing = $wanted;
    $obsolete = [];
    $removed = [];

    // A new environment has no policies to list.
    if ($environment !== NULL && ($policy['custom_branch_policies'] ?? FALSE) === TRUE) {
      foreach ($this->client->list($path . '/deployment-branch-policies', 'Actions: read', 'branch_policies') as $policy) {
        if (Client::field($policy, 'type') === 'branch' && in_array(Client::field($policy, 'name'), $wanted, TRUE)) {
          $missing = array_values(array_diff($missing, [Client::field($policy, 'name')]));

          continue;
        }

        $obsolete[] = $policy;
      }
    }

    // The new policies go first, so a failed request leaves the old ones in
    // place and the default branch can still deploy.
    foreach ($missing as $branch) {
      $this->plan->add(Plan::line('ENVIRONMENT', $name, 'ADD', 'deployment_branch_policy', Plan::value($branch)));
      $body = ['name' => $branch, 'type' => 'branch'];
      Client::expect($this->client->request('POST', $path . '/deployment-branch-policies', $body), 'Administration: write');
    }

    foreach ($obsolete as $policy) {
      $this->plan->add(Plan::line('ENVIRONMENT', $name, 'REMOVE', sprintf('deployment_%s_policy', Client::field($policy, 'type') === '' ? 'branch' : Client::field($policy, 'type')), Plan::value(Client::field($policy, 'name'))));
      Client::expect($this->client->request('DELETE', $path . '/deployment-branch-policies/' . Client::field($policy, 'id')), 'Administration: write', [204]);
      $removed[] = Client::field($policy, 'name');
    }

    $branches = Strings::joinList($wanted);
    $removed_note = $removed === [] ? '' : sprintf(', removing %s', Strings::joinList($removed));

    if ($environment === NULL) {
      return sprintf('created %s for %s%s', $name, $branches, $suffix);
    }

    return $update === NULL && $missing === [] && $removed === [] ? 'unchanged' : sprintf('updated %s for %s%s%s', $name, $branches, $suffix, $removed_note);
  }

  /**
   * List the branch policies of a deployment environment.
   *
   * A deployment job runs on 'workflow_run', whose ref is always the default
   * branch, so the default branch must match a policy. Every major branch, such
   * as '2.x', can be the default branch, so 'Rulesets::MAJOR_BRANCH_PATTERNS'
   * cover them, and a default branch they don't match, such as 'main', goes
   * first by name. When the ruleset covers the default branch alone, a policy
   * for the major branches would let an unprotected branch read the secrets.
   *
   * @param string $default_branch
   *   The default branch of the repository.
   * @param bool $major_branches
   *   Whether the ruleset covers the major branches.
   *
   * @return non-empty-list<string>
   *   The branch policy names.
   */
  public static function branches(string $default_branch, bool $major_branches = TRUE): array {
    if (!$major_branches) {
      return [$default_branch];
    }

    $policies = Rulesets::MAJOR_BRANCH_PATTERNS;

    // The workflow filter syntax reads '[0-9]' as 'fnmatch' does.
    if (!BranchFilter::matches($policies, $default_branch)) {
      array_unshift($policies, $default_branch);
    }

    return $policies;
  }

  /**
   * Read the protection rules of an environment as the body of a PUT.
   *
   * A PUT replaces the protection rules, so a body that changes the branch
   * policy carries the rules the environment already has.
   *
   * @param array|null $environment
   *   The environment, as GitHub returns it, or NULL when it does not exist.
   *
   * @return array{wait_timer?: int, prevent_self_review?: bool, reviewers?: list<array{type: string, id: int}>}
   *   The wait timer and the reviewers of the environment.
   */
  public static function rules(?array $environment): array {
    $rules = [];

    foreach ((array) ($environment['protection_rules'] ?? []) as $rule) {
      if (($rule['type'] ?? '') === 'wait_timer') {
        $rules['wait_timer'] = (int) $rule['wait_timer'];
      }

      if (($rule['type'] ?? '') === 'required_reviewers') {
        $rules['prevent_self_review'] = ($rule['prevent_self_review'] ?? FALSE) === TRUE;
        $rules['reviewers'] = [];

        foreach ((array) ($rule['reviewers'] ?? []) as $reviewer) {
          $rules['reviewers'][] = ['type' => (string) $reviewer['type'], 'id' => (int) $reviewer['reviewer']['id']];
        }
      }
    }

    return $rules;
  }

  /**
   * Build the body that brings the release environment up to date.
   *
   * @param array|null $environment
   *   The environment, as GitHub returns it, or NULL when it does not exist.
   * @param int $reviewer_id
   *   The user to require a review from when the environment names none.
   *
   * @return array|null
   *   The body, or NULL when the environment needs no change.
   */
  public static function releaseBody(?array $environment, int $reviewer_id): ?array {
    $custom = ($environment['deployment_branch_policy']['custom_branch_policies'] ?? FALSE) === TRUE;
    $body = ['deployment_branch_policy' => self::CUSTOM_BRANCH_POLICY, ...self::rules($environment)];
    $reviewers = $body['reviewers'] ?? [];

    // GitHub lets administrators bypass the reviewers unless this is off.
    $bypass = ($environment['can_admins_bypass'] ?? TRUE) !== FALSE;

    if ($environment !== NULL && $custom && $reviewers !== [] && !$bypass) {
      return NULL;
    }

    $body['prevent_self_review'] ??= FALSE;
    $body['reviewers'] = $reviewers === [] ? [['type' => 'User', 'id' => $reviewer_id]] : $reviewers;
    $body['can_admins_bypass'] = FALSE;

    return $body;
  }

  /**
   * Build the body that brings the canary environment up to date.
   *
   * GitHub creates a missing environment with no branch restriction on its
   * first deployment, and protected branches can include other branches, so
   * both switch to custom policies. The protection rules stay as they are.
   *
   * @param array|null $environment
   *   The environment, as GitHub returns it, or NULL when it does not exist.
   *
   * @return array|null
   *   The body, or NULL when the environment needs no change.
   */
  public static function canaryBody(?array $environment): ?array {
    if (($environment['deployment_branch_policy']['custom_branch_policies'] ?? FALSE) === TRUE) {
      return NULL;
    }

    $body = ['deployment_branch_policy' => self::CUSTOM_BRANCH_POLICY, ...self::rules($environment)];

    if (is_bool($environment['can_admins_bypass'] ?? NULL)) {
      $body['can_admins_bypass'] = $environment['can_admins_bypass'];
    }

    return $body;
  }

  /**
   * Report where the deploy secrets live, and where they should.
   *
   * The installer can't write a secret value, so this reads only the names. A
   * job reads a repository secret when its environment has none, so a pull
   * request can read the repository copies. 'deploy.yml' reads the deploy
   * switch from a repository variable, so a repository secret of that name is
   * reported with or without the environments.
   *
   * @param list<string> $planned_environments
   *   The environments that count as present with no secrets, such as the ones
   *   a dry run would create.
   *
   * @return string
   *   What to change, or 'unchanged'.
   */
  public function applyDeploySecrets(array $planned_environments = []): string {
    $path = 'repos/' . $this->repository;
    // GitHub matches environment names without regard to case.
    $environments = array_map(static fn(array $environment): string => strtolower(Client::field($environment, 'name')), $this->client->list($path . '/environments', 'Actions: read', 'environments'));
    $names = [self::RELEASE, self::CANARY];
    $repository_secrets = $this->secretNames($path . '/actions/secrets', 'Secrets: read');
    $in_repository = array_values(array_intersect(self::DEPLOY_SECRETS, $repository_secrets));
    $proceed = [];

    if (in_array(self::PROCEED_SECRET, $repository_secrets, TRUE)) {
      $this->plan->add(Plan::line('SECRET', self::PROCEED_SECRET, 'MOVE', 'secret', '->', 'variable'));
      $proceed[] = sprintf('move %s into a repository variable, then delete the secret', self::PROCEED_SECRET);
    }

    // A private repository has no environments without a paid plan.
    if (array_diff($names, $environments, $planned_environments) !== []) {
      foreach ($in_repository as $secret) {
        $this->plan->add(Plan::line('SECRET', $secret, 'KEEP', 'repository'));
      }

      $stay = sprintf('stay in the repository, which has no %s and %s environments', ...$names);

      return implode('; ', [$stay, ...$proceed]);
    }

    foreach ($in_repository as $secret) {
      $this->plan->add(Plan::line('SECRET', $secret, 'MOVE', 'repository', '->', implode(',', $names)));
    }

    $parts = $in_repository === [] ? [] : [sprintf('move %s into %s and %s, then delete them from the repository', Strings::joinList($in_repository), ...$names)];
    $missing = [];

    // The move above covers the repository copies, so only the other secrets
    // count as missing.
    foreach ($names as $name) {
      $present = in_array($name, $environments, TRUE) ? $this->secretNames($path . '/environments/' . $name . '/secrets', 'Environments: read') : [];
      $missing[$name] = array_values(array_diff(self::DEPLOY_SECRETS, $present, $in_repository));
    }

    foreach (self::DEPLOY_SECRETS as $secret) {
      $targets = array_keys(array_filter($missing, static fn(array $secrets): bool => in_array($secret, $secrets, TRUE)));

      if ($targets !== []) {
        $this->plan->add(Plan::line('SECRET', $secret, 'ADD', implode(',', $targets)));
      }
    }

    if ($missing[self::RELEASE] === $missing[self::CANARY]) {
      $missing = $missing[self::RELEASE] === [] ? [] : [implode(' and ', $names) => $missing[self::RELEASE]];
    }

    foreach (array_filter($missing) as $name => $secrets) {
      $parts[] = sprintf('add %s to %s', Strings::joinList($secrets), $name);
    }

    $parts = [...$parts, ...$proceed];

    return $parts === [] ? 'unchanged' : implode('; ', $parts);
  }

  /**
   * List the names in a list of secrets.
   *
   * @param string $path
   *   The path of the list of secrets.
   * @param string $permission
   *   The token permission the request needs.
   *
   * @return list<string>
   *   The names of the secrets.
   */
  public function secretNames(string $path, string $permission): array {
    return array_map(static fn(array $secret): string => Client::field($secret, 'name'), $this->client->list($path, $permission, 'secrets'));
  }

  /**
   * List the names of the organization secrets that the repository can read.
   *
   * @return list<string>
   *   The names of the secrets.
   */
  public function organizationSecretNames(): array {
    return array_map(static fn(array $secret): string => Client::field($secret, 'name'), $this->client->listOrganization($this->repository, 'secrets'));
  }

}
