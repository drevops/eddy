<?php

/**
 * @file
 * The GitHub rulesets and their required checks.
 */

declare(strict_types=1);

/**
 * Define the tag ruleset.
 *
 * A tag push starts a deployment, so only the maintain and admin roles can
 * create, move or delete a tag.
 *
 * @return array{body: array, rule_types: list<string>, actor_ids: list<int>, managed_parameters: array<string, list<string>>, merged_lists: array<string, array{string, string}>}
 *   The ruleset body, and the rule types, role IDs, rule parameters and rule
 *   lists it manages.
 */
function github_tag_ruleset(): array {
  return [
    'body' => [
      'name' => 'tags',
      'target' => 'tag',
      'enforcement' => 'active',
      'conditions' => ['ref_name' => ['include' => ['~ALL'], 'exclude' => []]],
      'rules' => [['type' => 'creation'], ['type' => 'update'], ['type' => 'deletion']],
      'bypass_actors' => [github_role_actor(GITHUB_ROLE_MAINTAIN), github_role_actor(GITHUB_ROLE_ADMIN)],
    ],
    'rule_types' => ['creation', 'update', 'deletion'],
    'actor_ids' => [GITHUB_ROLE_MAINTAIN, GITHUB_ROLE_ADMIN],
    'managed_parameters' => [],
    'merged_lists' => [],
  ];
}

/**
 * Define the default branch ruleset.
 *
 * It protects the default branch and every major branch, such as '2.x', the
 * same way, since any of them can be the default branch.
 *
 * A project can have 1 developer, so the pull request rule requires no
 * approval other than a code owner's review of the paths that a CODEOWNERS
 * file assigns. An update keeps the other parameters of an existing pull
 * request rule, such as its required approvals.
 *
 * The code scanning rule blocks a merge on a CodeQL error or a security alert
 * of high severity or above. An update keeps the tools of an existing code
 * scanning rule with their thresholds, and adds the missing ones.
 *
 * @param list<string> $checks
 *   The required checks. Without any, the ruleset keeps the checks it has.
 * @param bool $major_branches
 *   Whether the ruleset covers the major branches too. A project whose
 *   workflows run only on the default branch covers that branch alone.
 * @param list<string> $tools
 *   The code scanning tools whose results are required. Without any, the
 *   ruleset keeps the code scanning rule it has.
 *
 * @return array{body: array, rule_types: list<string>, actor_ids: list<int>, managed_parameters: array<string, list<string>>, merged_lists: array<string, array{string, string}>}
 *   The ruleset body, and the rule types, role IDs, rule parameters and rule
 *   lists it manages.
 */
function github_branch_ruleset(array $checks, bool $major_branches = TRUE, array $tools = []): array {
  $major_refs = $major_branches ? array_map(static fn(string $pattern): string => 'refs/heads/' . $pattern, GITHUB_MAJOR_BRANCH_PATTERNS) : [];
  $refs = ['~DEFAULT_BRANCH', ...$major_refs];
  $pull_request = [
    'required_approving_review_count' => 0,
    'dismiss_stale_reviews_on_push' => FALSE,
    'require_code_owner_review' => TRUE,
    'require_last_push_approval' => FALSE,
    'required_review_thread_resolution' => FALSE,
  ];
  $rules = [
    ['type' => 'deletion'],
    ['type' => 'non_fast_forward'],
    ['type' => 'pull_request', 'parameters' => $pull_request],
  ];
  $rule_types = ['deletion', 'non_fast_forward', 'pull_request'];

  if ($checks !== []) {
    $rules[] = [
      'type' => 'required_status_checks',
      'parameters' => [
        'strict_required_status_checks_policy' => TRUE,
        'do_not_enforce_on_create' => FALSE,
        'required_status_checks' => array_map(static fn(string $check): array => [
          'context' => $check,
          'integration_id' => GITHUB_ACTIONS_APP_ID,
        ], $checks),
      ],
    ];
    $rule_types[] = 'required_status_checks';
  }

  if ($tools !== []) {
    $rules[] = [
      'type' => 'code_scanning',
      'parameters' => [
        'code_scanning_tools' => array_map(static fn(string $tool): array => [
          'tool' => $tool,
          'security_alerts_threshold' => 'high_or_higher',
          'alerts_threshold' => 'errors',
        ], $tools),
      ],
    ];
    $rule_types[] = 'code_scanning';
  }

  return [
    'body' => [
      'name' => 'default-branch',
      'target' => 'branch',
      'enforcement' => 'active',
      'conditions' => ['ref_name' => ['include' => $refs, 'exclude' => []]],
      'rules' => $rules,
      'bypass_actors' => [github_role_actor(GITHUB_ROLE_ADMIN)],
    ],
    'rule_types' => $rule_types,
    'actor_ids' => [GITHUB_ROLE_ADMIN],
    'managed_parameters' => ['pull_request' => ['require_code_owner_review']],
    'merged_lists' => ['code_scanning' => ['code_scanning_tools', 'tool']],
  ];
}

/**
 * Build the bypass actor of a repository role.
 *
 * @param int $id
 *   The role ID.
 *
 * @return array{actor_id: int, actor_type: string, bypass_mode: string}
 *   The bypass actor.
 */
function github_role_actor(int $id): array {
  return ['actor_id' => $id, 'actor_type' => 'RepositoryRole', 'bypass_mode' => 'always'];
}

/**
 * Create or update a ruleset.
 *
 * The ruleset is found by its name, so a ruleset of another name stays as it
 * is. An update keeps the rules and bypass actors that the ruleset doesn't
 * manage. For a rule type in 'managed_parameters', it also keeps the
 * parameters of the existing rule outside that list, such as the required
 * approvals of a pull request rule. It keeps the required checks that
 * 'github_kept_checks()' finds outside the ruleset's integrations too, such
 * as the 'codecov/patch' check of the Codecov app. For a rule type in
 * 'merged_lists', it keeps the items of the existing list and adds the items
 * whose key value it lacks.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param array{body: array, rule_types: list<string>, actor_ids: list<int>, managed_parameters: array<string, list<string>>, merged_lists: array<string, array{string, string}>} $ruleset
 *   The ruleset, as 'github_branch_ruleset()' defines it.
 * @param \Closure|null $plan
 *   Receives a plan line for each difference and each kept item that differs
 *   from the ruleset's own. Defaults to none.
 *
 * @return string
 *   What changed.
 */
function github_apply_ruleset(\Closure $request, string $repository, array $ruleset, ?\Closure $plan = NULL): string {
  $plan ??= github_no_plan(...);
  $body = $ruleset['body'];
  $path = 'repos/' . $repository . '/rulesets';
  $id = NULL;

  foreach (github_list($request, $path . '?includes_parents=false', 'Administration: read') as $item) {
    $own = in_array(github_field($item, 'source_type'), ['', 'Repository'], TRUE);

    if ($own && github_field($item, 'name') === $body['name'] && github_field($item, 'target') === $body['target']) {
      $id = (int) github_field($item, 'id');
      break;
    }
  }

  $parameters = array_column($body['rules'], 'parameters', 'type');
  $checks = array_column((array) ($parameters['required_status_checks']['required_status_checks'] ?? []), 'context');
  $tools = array_column((array) ($parameters['code_scanning']['code_scanning_tools'] ?? []), 'tool');
  $details = $body['name'] . ($checks === [] ? '' : sprintf(' with %d required checks: %s', count($checks), implode('; ', $checks)));
  $scanning = $tools === [] ? '' : sprintf(' and code scanning results from %s', implode(', ', $tools));

  if ($id === NULL) {
    $plan(github_plan_line('RULESET', $body['name'], 'ADD', 'target=' . github_plan_value($body['target']), 'enforcement=' . github_plan_value($body['enforcement'])));

    foreach (github_ruleset_changes([], $body) as $change) {
      $plan(github_plan_line('RULESET', $body['name'], ...$change));
    }

    github_expect($request('POST', $path, $body), 'Administration: write', [201]);

    return 'created ' . $details . $scanning;
  }

  $existing = (array) github_expect($request('GET', $path . '/' . $id), 'Administration: read');
  $existing_rules = github_items($existing['rules'] ?? []);
  $existing_parameters = array_column($existing_rules, 'parameters', 'type');

  $kept_checks = [];
  $name = $body['name'];
  $keep = static function (string ...$details) use ($plan, $name): void {
    $plan(github_plan_line('RULESET', $name, 'KEEP', ...$details));
  };

  foreach ($body['rules'] as $index => $rule) {
    $managed = $ruleset['managed_parameters'][$rule['type']] ?? NULL;
    $kept = $existing_parameters[$rule['type']] ?? NULL;

    if ($managed !== NULL && is_array($kept)) {
      $body['rules'][$index]['parameters'] = array_replace($rule['parameters'], $kept, array_intersect_key($rule['parameters'], array_flip($managed)));

      foreach (array_diff_key($kept, array_flip($managed)) as $parameter => $value) {
        if (array_key_exists($parameter, $rule['parameters']) && github_normalize($value) !== github_normalize($rule['parameters'][$parameter])) {
          $keep($rule['type'] . '.' . $parameter, github_plan_value($value));
        }
      }
    }

    if ($rule['type'] === 'required_status_checks' && is_array($kept)) {
      $managed_checks = $rule['parameters']['required_status_checks'];
      $kept_checks = github_kept_checks($managed_checks, github_items($kept['required_status_checks'] ?? []));
      $body['rules'][$index]['parameters']['required_status_checks'] = [...$managed_checks, ...$kept_checks];

      foreach ($kept_checks as $check) {
        $keep('required_status_check', github_plan_value(github_field($check, 'context')));
      }
    }

    [$list, $key] = $ruleset['merged_lists'][$rule['type']] ?? [NULL, NULL];

    if ($list !== NULL && is_array($kept)) {
      $kept_items = github_items($kept[$list] ?? []);
      $kept_keys = array_map(static fn(array $item): string => github_field($item, $key), $kept_items);
      $added = array_filter($rule['parameters'][$list], static fn(array $item): bool => !in_array($item[$key], $kept_keys, TRUE));
      $body['rules'][$index]['parameters'][$list] = [...$kept_items, ...array_values($added)];

      foreach ($kept_items as $item) {
        if (!in_array(github_normalize($item), array_map(github_normalize(...), $rule['parameters'][$list]), TRUE)) {
          $keep(github_plan_item($list), github_plan_value(github_field($item, $key)));
        }
      }
    }
  }

  if ($kept_checks !== []) {
    $details .= sprintf(', keeping other checks: %s', implode('; ', array_map(static fn(array $check): string => github_field($check, 'context'), $kept_checks)));
  }

  $details .= $scanning;

  $kept_rules = array_filter($existing_rules, static fn(array $rule): bool => !in_array(github_field($rule, 'type'), $ruleset['rule_types'], TRUE));
  $kept_actors = array_filter(github_items($existing['bypass_actors'] ?? []), static fn(array $actor): bool => github_field($actor, 'actor_type') !== 'RepositoryRole' || !in_array((int) github_field($actor, 'actor_id'), $ruleset['actor_ids'], TRUE));
  $body['rules'] = [...$body['rules'], ...array_values($kept_rules)];
  $body['bypass_actors'] = [...$body['bypass_actors'], ...array_values($kept_actors)];

  foreach ($kept_rules as $rule) {
    $keep('rule', github_plan_value(github_field($rule, 'type')));
  }

  foreach ($kept_actors as $actor) {
    $keep('bypass_actor', github_plan_actor($actor));
  }

  $current = array_intersect_key($existing, $body);

  if (github_normalize($current) === github_normalize($body)) {
    return 'unchanged';
  }

  // A body that differs only in order changes nothing that a line names.
  $changes = github_ruleset_changes($current, $body) ?: [['SET', 'order']];

  foreach ($changes as $change) {
    $plan(github_plan_line('RULESET', $body['name'], ...$change));
  }

  github_expect($request('PUT', $path . '/' . $id, $body), 'Administration: write');

  return 'updated ' . $details;
}

/**
 * List the changes between a ruleset and the body that replaces it.
 *
 * A list is compared by the identity of its items: a required check by its
 * context, a code scanning tool by its name and a bypass actor by its type
 * and ID, so an item that only moves within its list names no change.
 *
 * @param array $current
 *   The ruleset, as GitHub returns it, limited to the keys of the body, or an
 *   empty array for a ruleset that doesn't exist.
 * @param array $body
 *   The body that replaces it.
 *
 * @return list<list<string>>
 *   The action and the formatted tokens of each change, such as
 *   ['SET', 'enforcement', 'evaluate', '->', 'active'].
 */
function github_ruleset_changes(array $current, array $body): array {
  $list_keys = ['required_status_checks' => 'context', 'code_scanning_tools' => 'tool'];
  $changes = [];

  if (array_key_exists('enforcement', $current) && $current['enforcement'] !== ($body['enforcement'] ?? NULL)) {
    $enforcement = github_plan_value($current['enforcement']);
    $changes[] = ['SET', 'enforcement', $enforcement, '->', github_plan_value($body['enforcement'] ?? NULL)];
  }

  foreach (['include', 'exclude'] as $list) {
    $old = array_map(strval(...), (array) ($current['conditions']['ref_name'][$list] ?? []));
    $new = array_map(strval(...), (array) ($body['conditions']['ref_name'][$list] ?? []));

    foreach (array_diff($new, $old) as $ref) {
      $changes[] = ['ADD', 'ref_name.' . $list, github_plan_value($ref)];
    }

    foreach (array_diff($old, $new) as $ref) {
      $changes[] = ['REMOVE', 'ref_name.' . $list, github_plan_value($ref)];
    }
  }

  $old_rules = array_column(github_items($current['rules'] ?? []), NULL, 'type');
  $new_rules = array_column(github_items($body['rules'] ?? []), NULL, 'type');

  foreach ($new_rules as $type => $rule) {
    $added = !isset($old_rules[$type]);
    $old_parameters = $added ? [] : (array) ($old_rules[$type]['parameters'] ?? []);
    $new_parameters = (array) ($rule['parameters'] ?? []);

    // A new rule names its scalar parameters on its own line.
    if ($added) {
      $scalars = array_filter($new_parameters, static fn(mixed $value): bool => !is_array($value));
      $assignments = array_map(static fn(string $key, mixed $value): string => $key . '=' . github_plan_value($value), array_keys($scalars), $scalars);
      $changes[] = ['ADD', 'rule', github_plan_value((string) $type), ...$assignments];
    }

    foreach (array_keys($new_parameters + $old_parameters) as $parameter) {
      $old = $old_parameters[$parameter] ?? NULL;
      $new = $new_parameters[$parameter] ?? NULL;

      if (isset($list_keys[$parameter])) {
        $key = $list_keys[$parameter];
        $keyed = static fn(mixed $items): array => array_column(github_items($items), NULL, $key);
        $changes = [...$changes, ...github_plan_list_changes(github_plan_item($parameter), $keyed($old), $keyed($new))];

        continue;
      }

      if (($added && !is_array($new)) || github_normalize($old) === github_normalize($new)) {
        continue;
      }

      $changes[] = ['SET', $type . '.' . $parameter, github_plan_value($old), '->', github_plan_value($new)];
    }
  }

  foreach (array_keys(array_diff_key($old_rules, $new_rules)) as $type) {
    $changes[] = ['REMOVE', 'rule', github_plan_value((string) $type)];
  }

  $actors = static function (mixed $items): array {
    $items = github_items($items);

    return array_combine(array_map(github_plan_actor(...), $items), $items);
  };

  $old_actors = $actors($current['bypass_actors'] ?? []);
  $new_actors = $actors($body['bypass_actors'] ?? []);

  return [...$changes, ...github_plan_list_changes('bypass_actor', $old_actors, $new_actors)];
}

/**
 * List the changes between 2 lists of items keyed by their identity.
 *
 * @param string $item
 *   The name of an item, such as 'required_status_check'.
 * @param array<array-key, array<mixed>> $old
 *   The current items, keyed by identity.
 * @param array<array-key, array<mixed>> $new
 *   The items that replace them, keyed by identity.
 *
 * @return list<list<string>>
 *   An 'ADD' for each new identity, a 'SET' for each field that changes in
 *   an item of both lists and a 'REMOVE' for each identity that goes.
 */
function github_plan_list_changes(string $item, array $old, array $new): array {
  $changes = [];

  foreach ($new as $id => $value) {
    if (!array_key_exists($id, $old)) {
      $changes[] = ['ADD', $item, github_plan_value((string) $id)];

      continue;
    }

    foreach (array_keys($value + $old[$id]) as $field) {
      if (github_normalize($old[$id][$field] ?? NULL) === github_normalize($value[$field] ?? NULL)) {
        continue;
      }

      $old_value = github_plan_value($old[$id][$field] ?? NULL);
      $new_value = github_plan_value($value[$field] ?? NULL);
      $changes[] = ['SET', $item, github_plan_value((string) $id), (string) $field, $old_value, '->', $new_value];
    }
  }

  foreach (array_keys(array_diff_key($old, $new)) as $id) {
    $changes[] = ['REMOVE', $item, github_plan_value((string) $id)];
  }

  return $changes;
}

/**
 * Name an item of a list parameter of a rule.
 *
 * @param string $list
 *   The parameter, such as 'required_status_checks'.
 *
 * @return string
 *   The name of 1 item, such as 'required_status_check'.
 */
function github_plan_item(string $list): string {
  return (string) preg_replace('/s$/', '', $list);
}

/**
 * Name a bypass actor of a ruleset by its type and ID.
 *
 * @param array<mixed> $actor
 *   The bypass actor, as GitHub returns it.
 *
 * @return string
 *   The identity, such as 'RepositoryRole:5'.
 */
function github_plan_actor(array $actor): string {
  return github_field($actor, 'actor_type') . ':' . github_field($actor, 'actor_id');
}

/**
 * List the existing required checks that a ruleset doesn't manage.
 *
 * A ruleset manages the checks of the integrations its own checks are bound
 * to. A check of another integration, or of none, stays, unless a managed
 * check has the same context and replaces it.
 *
 * @param list<array<mixed>> $checks
 *   The required checks of the ruleset.
 * @param list<array<mixed>> $existing_checks
 *   The required checks of the existing rule.
 *
 * @return list<array<mixed>>
 *   The existing checks to keep, in their order.
 */
function github_kept_checks(array $checks, array $existing_checks): array {
  $integrations = array_column($checks, 'integration_id');
  $contexts = array_column($checks, 'context');

  return array_values(array_filter($existing_checks, static fn(array $check): bool => !in_array($check['integration_id'] ?? NULL, $integrations, TRUE) && !in_array($check['context'] ?? NULL, $contexts, TRUE)));
}

/**
 * Sort the keys of every map in a value, so equal values compare equal.
 *
 * @param mixed $value
 *   The value.
 *
 * @return mixed
 *   The value with sorted keys.
 */
function github_normalize(mixed $value): mixed {
  if (!is_array($value)) {
    return $value;
  }

  $value = array_map(github_normalize(...), $value);

  if (!array_is_list($value)) {
    ksort($value);
  }

  return $value;
}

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
function github_required_checks(bool $private, string $default_branch): array {
  $checks = [];

  foreach (GITHUB_REQUIRED_CHECK_WORKFLOWS as $file) {
    $checks = [...$checks, ...github_workflow_checks($file, $private, $default_branch)];
  }

  return array_values(array_unique($checks));
}

/**
 * List the code scanning tools that the default branch ruleset requires.
 *
 * A workflow that reports required checks and runs the CodeQL analysis in a
 * job of those checks uploads CodeQL results on every pull request to the
 * default branch. A private repository needs GitHub Advanced Security for the
 * upload, so it requires no tool.
 *
 * @param bool $private
 *   Whether the repository is private.
 * @param string $default_branch
 *   The default branch, which the ruleset protects.
 *
 * @return list<string>
 *   The tool names, as code scanning reports them.
 */
function github_code_scanning_tools(bool $private, string $default_branch): array {
  if ($private) {
    return [];
  }

  foreach (GITHUB_REQUIRED_CHECK_WORKFLOWS as $file) {
    if (github_workflow_checks($file, $private, $default_branch) === []) {
      continue;
    }

    if (workflow_runs_action_on_pull_request((string) file_get_contents($file), 'github/codeql-action/analyze')) {
      return ['CodeQL'];
    }
  }

  return [];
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
function github_workflow_checks(string $file, bool $private, string $branch): array {
  // The code scanning upload on a private repository needs GitHub Advanced
  // Security, so its job would fail and block every merge.
  if (!is_file($file) || ($private && $file === '.github/workflows/audit.yml')) {
    return [];
  }

  $content = (string) file_get_contents($file);

  // A required check that never runs on a pull request to the branch blocks
  // every merge.
  $included = array_map(workflow_scalar(...), workflow_event_branches($content, 'pull_request'));
  $ignored = array_map(workflow_scalar(...), workflow_event_branches($content, 'pull_request', 'branches-ignore'));

  if (!workflow_branches_match($included, $branch) || ($ignored !== [] && workflow_branches_match($ignored, $branch))) {
    return [];
  }

  // A path filter skips the workflow on a pull request that changes no
  // matching file, so its checks would never report there.
  if (workflow_event_branches($content, 'pull_request', 'paths') !== [] || workflow_event_branches($content, 'pull_request', 'paths-ignore') !== []) {
    return [];
  }

  // A trigger written as an inline mapping holds filters that this reader
  // doesn't parse, so its checks can't be shown to run.
  if (!in_array(workflow_event_value($content, 'pull_request'), ['', '{}', 'null', '~'], TRUE)) {
    return [];
  }

  // A check reports on the head of a pull request only when the workflow
  // runs on both its opening and every push to it.
  $types = array_map(workflow_scalar(...), workflow_event_branches($content, 'pull_request', 'types'));

  if ($types !== [] && array_diff(['opened', 'synchronize'], $types) !== []) {
    return [];
  }

  return workflow_check_names($content);
}

/**
 * Check whether a pull request to a major branch reports the required checks.
 *
 * A ruleset requires its checks on every branch it covers, so a major branch
 * whose pull requests run no 'test.yml' would never merge. 1 branch of each
 * of 'GITHUB_MAJOR_BRANCH_PATTERNS' stands in for the rest, such as '11.x'.
 *
 * @param bool $private
 *   Whether the repository is private.
 * @param list<string> $checks
 *   The checks of the default branch, as 'github_required_checks()' lists
 *   them.
 *
 * @return bool
 *   Whether every major branch reports the same checks.
 */
function github_major_branches_checked(bool $private, array $checks): bool {
  foreach (GITHUB_MAJOR_BRANCH_PATTERNS as $pattern) {
    if (github_required_checks($private, str_replace('[0-9]', '1', $pattern)) !== $checks) {
      return FALSE;
    }
  }

  return TRUE;
}
