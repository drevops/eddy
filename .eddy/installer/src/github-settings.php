<?php

/**
 * @file
 * The GitHub repository settings, labels and environments.
 */

declare(strict_types=1);

/**
 * Apply the general settings.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param array $state
 *   The repository, as GitHub returns it.
 * @param \Closure|null $plan
 *   Receives a plan line for each difference. Defaults to none.
 *
 * @return string
 *   What changed.
 */
function github_apply_general(\Closure $request, string $repository, array $state, ?\Closure $plan = NULL): string {
  $plan ??= github_no_plan(...);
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
    $plan(github_plan_set('SETTING', $key, '', $state[$key] ?? NULL, $value));
  }

  // GitHub validates the squash title and message as a pair.
  if (isset($changes['squash_merge_commit_title']) || isset($changes['squash_merge_commit_message'])) {
    $changes['squash_merge_commit_title'] = $desired['squash_merge_commit_title'];
    $changes['squash_merge_commit_message'] = $desired['squash_merge_commit_message'];
  }

  github_expect($request('PATCH', 'repos/' . $repository, $changes), 'Administration: write');

  return 'updated ' . implode(', ', array_keys($changes));
}

/**
 * Define the labels of the repository.
 *
 * @return array<string, array{string, string}>
 *   Map of label name to its color and description.
 */
function github_labels(): array {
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
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param bool $prune
 *   Whether to delete the labels that are not in the list.
 * @param \Closure|null $plan
 *   Receives a plan line for each difference and each label that stays as it
 *   is outside the list. Defaults to none.
 *
 * @return string
 *   The number of labels created, updated, unchanged and deleted.
 */
function github_apply_labels(\Closure $request, string $repository, bool $prune, ?\Closure $plan = NULL): string {
  $plan ??= github_no_plan(...);
  $existing = [];

  foreach (github_list($request, 'repos/' . $repository . '/labels', 'Issues: read') as $label) {
    $existing[strtolower(github_field($label, 'name'))] = $label;
  }

  $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0];

  foreach (github_labels() as $name => [$color, $description]) {
    $current = $existing[strtolower($name)] ?? NULL;
    unset($existing[strtolower($name)]);

    if ($current === NULL) {
      $label = ['name' => $name, 'color' => $color, 'description' => $description];
      $plan(github_plan_line('LABEL', $name, 'ADD', 'color=' . github_plan_value($color), 'description=' . github_plan_value($description)));
      github_expect($request('POST', 'repos/' . $repository . '/labels', $label), 'Issues: write', [201]);
      $counts['created']++;
      continue;
    }

    if (github_field($current, 'name') === $name && strcasecmp(github_field($current, 'color'), $color) === 0 && github_field($current, 'description') === $description) {
      $counts['unchanged']++;
      continue;
    }

    foreach (['name' => $name, 'color' => $color, 'description' => $description] as $field => $value) {
      // GitHub stores a color in either case.
      $differs = $field === 'color' ? strcasecmp(github_field($current, $field), $value) !== 0 : github_field($current, $field) !== $value;

      if ($differs) {
        $plan(github_plan_set('LABEL', github_field($current, 'name'), $field, github_field($current, $field), $value));
      }
    }

    $label = ['new_name' => $name, 'color' => $color, 'description' => $description];
    github_expect($request('PATCH', 'repos/' . $repository . '/labels/' . rawurlencode(github_field($current, 'name')), $label), 'Issues: write');
    $counts['updated']++;
  }

  foreach ($existing as $label) {
    $plan(github_plan_line('LABEL', github_field($label, 'name'), $prune ? 'REMOVE' : 'KEEP'));
  }

  if ($prune) {
    foreach ($existing as $label) {
      github_expect($request('DELETE', 'repos/' . $repository . '/labels/' . rawurlencode(github_field($label, 'name'))), 'Issues: write', [204]);
    }

    $counts['deleted'] = count($existing);
  }

  return implode(', ', array_map(static fn(string $key, int $count): string => $count . ' ' . $key, array_keys($counts), $counts));
}

/**
 * Turn on secret scanning and push protection.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param array $state
 *   The repository, as GitHub returns it.
 * @param \Closure|null $plan
 *   Receives a plan line for each difference. Defaults to none.
 *
 * @return string
 *   What changed.
 */
function github_apply_secret_scanning(\Closure $request, string $repository, array $state, ?\Closure $plan = NULL): string {
  $plan ??= github_no_plan(...);

  // Secret scanning on a private repository needs GitHub Secret Protection.
  if (($state['private'] ?? FALSE) === TRUE) {
    throw new \RuntimeException('needs a public repository', GITHUB_SKIPPED);
  }

  $features = array_filter(['secret_scanning', 'secret_scanning_push_protection'], static fn(string $feature): bool => ($state['security_and_analysis'][$feature]['status'] ?? '') !== 'enabled');

  if ($features === []) {
    return 'unchanged';
  }

  foreach ($features as $feature) {
    $plan(github_plan_set('SETTING', $feature, '', $state['security_and_analysis'][$feature]['status'] ?? NULL, 'enabled'));
  }

  github_expect($request('PATCH', 'repos/' . $repository, ['security_and_analysis' => array_fill_keys($features, ['status' => 'enabled'])]), 'Administration: write');

  return 'enabled ' . implode(', ', $features);
}

/**
 * Turn on Dependabot alerts.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param \Closure|null $plan
 *   Receives a plan line for the difference. Defaults to none.
 *
 * @return string
 *   What changed.
 */
function github_apply_dependabot_alerts(\Closure $request, string $repository, ?\Closure $plan = NULL): string {
  $plan ??= github_no_plan(...);
  $path = 'repos/' . $repository . '/vulnerability-alerts';
  $response = $request('GET', $path);

  // GitHub answers 204 when the alerts are on and 404 when they are off.
  if ($response['status'] !== 404) {
    github_expect($response, 'Administration: read', [204]);

    return 'unchanged';
  }

  $plan(github_plan_set('SETTING', 'vulnerability_alerts', '', FALSE, TRUE));
  github_expect($request('PUT', $path), 'Administration: write', [204]);

  return 'enabled';
}

/**
 * Turn on private vulnerability reporting.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param bool $private
 *   Whether the repository is private.
 * @param \Closure|null $plan
 *   Receives a plan line for the difference. Defaults to none.
 *
 * @return string
 *   What changed.
 */
function github_apply_vulnerability_reporting(\Closure $request, string $repository, bool $private, ?\Closure $plan = NULL): string {
  $plan ??= github_no_plan(...);

  if ($private) {
    throw new \RuntimeException('needs a public repository', GITHUB_SKIPPED);
  }

  $path = 'repos/' . $repository . '/private-vulnerability-reporting';

  if ((((array) github_expect($request('GET', $path), 'Administration: read'))['enabled'] ?? FALSE) === TRUE) {
    return 'unchanged';
  }

  $plan(github_plan_set('SETTING', 'private_vulnerability_reporting', '', FALSE, TRUE));
  github_expect($request('PUT', $path), 'Administration: write', [204]);

  return 'enabled';
}

/**
 * Make the default workflow token read-only.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param \Closure|null $plan
 *   Receives a plan line for the difference. Defaults to none.
 *
 * @return string
 *   What changed.
 */
function github_apply_workflow_token(\Closure $request, string $repository, ?\Closure $plan = NULL): string {
  $plan ??= github_no_plan(...);
  $path = 'repos/' . $repository . '/actions/permissions/workflow';
  $current = ((array) github_expect($request('GET', $path), 'Administration: read'))['default_workflow_permissions'] ?? NULL;

  if ($current === 'read') {
    return 'unchanged';
  }

  $plan(github_plan_set('SETTING', 'default_workflow_permissions', '', $current, 'read'));
  github_expect($request('PUT', $path, ['default_workflow_permissions' => 'read']), 'Administration: write', [204]);

  return 'set to read-only';
}

/**
 * Turn on immutable releases.
 *
 * GitHub can still report the setting as off right after turning it on, so
 * it is read back and turned on 1 more time.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param \Closure|null $plan
 *   Receives a plan line for the difference. Defaults to none.
 *
 * @return string
 *   What changed.
 */
function github_apply_immutable_releases(\Closure $request, string $repository, ?\Closure $plan = NULL): string {
  $plan ??= github_no_plan(...);
  $path = 'repos/' . $repository . '/immutable-releases';
  $read = static function () use ($request, $path): array {
    $response = $request('GET', $path);

    return $response['status'] === 404 ? [] : (array) github_expect($response, 'Administration: read');
  };

  $current = $read();

  if (($current['enforced_by_owner'] ?? FALSE) === TRUE) {
    return 'unchanged (enforced by the owner)';
  }

  if (($current['enabled'] ?? FALSE) === TRUE) {
    return 'unchanged';
  }

  $plan(github_plan_set('SETTING', 'immutable_releases', '', FALSE, TRUE));

  for ($attempt = 1; $attempt <= 2; $attempt++) {
    $response = $request('PUT', $path);
    github_expect($response, 'Administration: write', [204]);

    // A dry run sent nothing, so reading the setting back would find it off.
    if ($response['status'] === GITHUB_DRY_RUN || ($read()['enabled'] ?? FALSE) === TRUE) {
      return 'enabled';
    }
  }

  throw new \RuntimeException('still disabled after 2 attempts');
}

/**
 * Create or update the environment that gates the deployment of a tag.
 *
 * It requires a review from the token's user, unless it already names
 * reviewers, and allows that user to approve their own deployment.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param string $default_branch
 *   The default branch of the repository.
 * @param \Closure|null $plan
 *   Receives a plan line for each difference. Defaults to none.
 *
 * @return string
 *   What changed.
 */
function github_apply_release_environment(\Closure $request, string $repository, string $default_branch, ?\Closure $plan = NULL): string {
  $body = static function (?array $environment) use ($request): ?array {
    $user = (array) github_expect($request('GET', 'user'), 'Metadata: read');

    return github_release_environment_body($environment, (int) github_field($user, 'id'));
  };

  return github_apply_environment($request, $repository, GITHUB_RELEASE_ENVIRONMENT, $default_branch, $body, ' with a required review', $plan);
}

/**
 * Create or update the environment of the branch deployments.
 *
 * It has no reviewers, and an existing one keeps its protection rules.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param string $default_branch
 *   The default branch of the repository.
 * @param \Closure|null $plan
 *   Receives a plan line for each difference. Defaults to none.
 *
 * @return string
 *   What changed.
 */
function github_apply_canary_environment(\Closure $request, string $repository, string $default_branch, ?\Closure $plan = NULL): string {
  return github_apply_environment($request, $repository, GITHUB_CANARY_ENVIRONMENT, $default_branch, github_canary_environment_body(...), '', $plan);
}

/**
 * Create or update a deployment environment that allows the major branches.
 *
 * The environment allows the branches of 'github_environment_branches()',
 * and every other branch and tag policy goes, such as a '1.x' that an earlier
 * setup named. A pull request job runs on its merge ref, so it can't enter
 * the environment or read its secrets.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param string $name
 *   The environment.
 * @param string $default_branch
 *   The default branch of the repository.
 * @param \Closure $body
 *   Takes the environment, or NULL when it does not exist, and returns the
 *   body of the PUT that brings it up to date, or NULL when it needs none.
 * @param string $suffix
 *   The text that ends the report of a change.
 * @param \Closure|null $plan
 *   Receives a plan line for each difference. Defaults to none.
 *
 * @return string
 *   What changed.
 */
function github_apply_environment(\Closure $request, string $repository, string $name, string $default_branch, \Closure $body, string $suffix = '', ?\Closure $plan = NULL): string {
  $plan ??= github_no_plan(...);
  $path = 'repos/' . $repository . '/environments/' . $name;
  $response = $request('GET', $path);
  $environment = $response['status'] === 404 ? NULL : (array) github_expect($response, 'Actions: read');
  $update = $body($environment);

  if ($environment === NULL) {
    $plan(github_plan_line('ENVIRONMENT', $name, 'ADD'));
  }

  if ($update !== NULL) {
    $current = github_environment_rules($environment);
    $current['deployment_branch_policy'] = $environment['deployment_branch_policy'] ?? NULL;
    $current['can_admins_bypass'] = $environment['can_admins_bypass'] ?? NULL;

    foreach ($update as $key => $value) {
      if (github_normalize($current[$key] ?? NULL) !== github_normalize($value)) {
        $plan(github_plan_set('ENVIRONMENT', $name, $key, $current[$key] ?? NULL, $value));
      }
    }

    github_expect($request('PUT', $path, $update), 'Administration: write');
  }

  // GitHub refuses a branch policy unless the environment uses custom ones.
  $policy = ($update ?? $environment)['deployment_branch_policy'] ?? NULL;
  $wanted = github_environment_branches($default_branch);
  $missing = $wanted;
  $obsolete = [];
  $removed = [];

  // A new environment has no policies to list.
  if ($environment !== NULL && ($policy['custom_branch_policies'] ?? FALSE) === TRUE) {
    foreach (github_list($request, $path . '/deployment-branch-policies', 'Actions: read', 'branch_policies') as $policy) {
      if (github_field($policy, 'type') === 'branch' && in_array(github_field($policy, 'name'), $wanted, TRUE)) {
        $missing = array_values(array_diff($missing, [github_field($policy, 'name')]));

        continue;
      }

      $obsolete[] = $policy;
    }
  }

  // The new policies go first, so a failed request leaves the old ones in
  // place and the default branch can still deploy.
  foreach ($missing as $branch) {
    $plan(github_plan_line('ENVIRONMENT', $name, 'ADD', 'deployment_branch_policy', github_plan_value($branch)));
    github_expect($request('POST', $path . '/deployment-branch-policies', ['name' => $branch, 'type' => 'branch']), 'Administration: write');
  }

  foreach ($obsolete as $policy) {
    $plan(github_plan_line('ENVIRONMENT', $name, 'REMOVE', sprintf('deployment_%s_policy', github_field($policy, 'type') === '' ? 'branch' : github_field($policy, 'type')), github_plan_value(github_field($policy, 'name'))));
    github_expect($request('DELETE', $path . '/deployment-branch-policies/' . github_field($policy, 'id')), 'Administration: write', [204]);
    $removed[] = github_field($policy, 'name');
  }

  $branches = join_list($wanted);
  $removed_note = $removed === [] ? '' : sprintf(', removing %s', join_list($removed));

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
 * as '2.x', can be the default branch, so 'GITHUB_MAJOR_BRANCH_PATTERNS'
 * cover them, and a default branch they don't match, such as 'main', goes
 * first by name.
 *
 * @param string $default_branch
 *   The default branch of the repository.
 *
 * @return non-empty-list<string>
 *   The branch policy names.
 */
function github_environment_branches(string $default_branch): array {
  $policies = GITHUB_MAJOR_BRANCH_PATTERNS;

  // The workflow filter syntax reads '[0-9]' as 'fnmatch' does.
  if (!workflow_branches_match($policies, $default_branch)) {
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
function github_environment_rules(?array $environment): array {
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
function github_release_environment_body(?array $environment, int $reviewer_id): ?array {
  $custom = ($environment['deployment_branch_policy']['custom_branch_policies'] ?? FALSE) === TRUE;
  $body = ['deployment_branch_policy' => GITHUB_CUSTOM_BRANCH_POLICY, ...github_environment_rules($environment)];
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
function github_canary_environment_body(?array $environment): ?array {
  if (($environment['deployment_branch_policy']['custom_branch_policies'] ?? FALSE) === TRUE) {
    return NULL;
  }

  $body = ['deployment_branch_policy' => GITHUB_CUSTOM_BRANCH_POLICY, ...github_environment_rules($environment)];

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
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param \Closure|null $plan
 *   Receives a plan line for each secret to move or add, and for each deploy
 *   secret that stays in the repository. Defaults to none.
 * @param list<string> $planned_environments
 *   The environments that count as present with no secrets, such as the ones
 *   a dry run would create.
 *
 * @return string
 *   What to change, or 'unchanged'.
 */
function github_apply_deploy_secrets(\Closure $request, string $repository, ?\Closure $plan = NULL, array $planned_environments = []): string {
  $plan ??= github_no_plan(...);
  $path = 'repos/' . $repository;
  // GitHub matches environment names without regard to case.
  $environments = array_map(static fn(array $environment): string => strtolower(github_field($environment, 'name')), github_list($request, $path . '/environments', 'Actions: read', 'environments'));
  $names = [GITHUB_RELEASE_ENVIRONMENT, GITHUB_CANARY_ENVIRONMENT];
  $repository_secrets = github_secret_names($request, $path . '/actions/secrets', 'Secrets: read');
  $in_repository = array_values(array_intersect(GITHUB_DEPLOY_SECRETS, $repository_secrets));
  $proceed = [];

  if (in_array(GITHUB_PROCEED_SECRET, $repository_secrets, TRUE)) {
    $plan(github_plan_line('SECRET', GITHUB_PROCEED_SECRET, 'MOVE', 'secret', '->', 'variable'));
    $proceed[] = sprintf('move %s into a repository variable, then delete the secret', GITHUB_PROCEED_SECRET);
  }

  // A private repository has no environments without a paid plan.
  if (array_diff($names, $environments, $planned_environments) !== []) {
    foreach ($in_repository as $secret) {
      $plan(github_plan_line('SECRET', $secret, 'KEEP', 'repository'));
    }

    $stay = sprintf('stay in the repository, which has no %s and %s environments', ...$names);

    return implode('; ', [$stay, ...$proceed]);
  }

  foreach ($in_repository as $secret) {
    $plan(github_plan_line('SECRET', $secret, 'MOVE', 'repository', '->', implode(',', $names)));
  }

  $parts = $in_repository === [] ? [] : [sprintf('move %s into %s and %s, then delete them from the repository', join_list($in_repository), ...$names)];
  $missing = [];

  // The move above covers the repository copies, so only the other secrets
  // count as missing.
  foreach ($names as $name) {
    $present = in_array($name, $environments, TRUE) ? github_secret_names($request, $path . '/environments/' . $name . '/secrets', 'Environments: read') : [];
    $missing[$name] = array_values(array_diff(GITHUB_DEPLOY_SECRETS, $present, $in_repository));
  }

  foreach (GITHUB_DEPLOY_SECRETS as $secret) {
    $targets = array_keys(array_filter($missing, static fn(array $secrets): bool => in_array($secret, $secrets, TRUE)));

    if ($targets !== []) {
      $plan(github_plan_line('SECRET', $secret, 'ADD', implode(',', $targets)));
    }
  }

  if ($missing[GITHUB_RELEASE_ENVIRONMENT] === $missing[GITHUB_CANARY_ENVIRONMENT]) {
    $missing = $missing[GITHUB_RELEASE_ENVIRONMENT] === [] ? [] : [implode(' and ', $names) => $missing[GITHUB_RELEASE_ENVIRONMENT]];
  }

  foreach (array_filter($missing) as $name => $secrets) {
    $parts[] = sprintf('add %s to %s', join_list($secrets), $name);
  }

  $parts = [...$parts, ...$proceed];

  return $parts === [] ? 'unchanged' : implode('; ', $parts);
}

/**
 * List the names in a list of secrets.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $path
 *   The path of the list of secrets.
 * @param string $permission
 *   The token permission the request needs.
 *
 * @return list<string>
 *   The names of the secrets.
 */
function github_secret_names(\Closure $request, string $path, string $permission): array {
  return array_map(static fn(array $secret): string => github_field($secret, 'name'), github_list($request, $path, $permission, 'secrets'));
}
