<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Github;

/**
 * Applies the rulesets of a repository.
 */
class Rulesets {

  /**
   * The ID of the GitHub Actions app, which reports the checks of a workflow.
   */
  public const ACTIONS_APP_ID = 15368;

  /**
   * The ID of the GitHub Advanced Security app.
   *
   * It reports a check named after each tool whose results code scanning
   * receives.
   */
  public const CODE_SCANNING_APP_ID = 57789;

  /**
   * The IDs of the maintain and admin repository roles in a bypass list.
   */
  public const ROLE_MAINTAIN = 2;

  public const ROLE_ADMIN = 5;

  /**
   * The GitHub patterns that match the major branches, such as '2.x'.
   *
   * Environment policies and rulesets use 'fnmatch' patterns, which have no
   * '+', and '*' there also matches letters, so each pattern names a count of
   * digits, up to 999.
   */
  public const MAJOR_BRANCH_PATTERNS = ['[0-9].x', '[0-9][0-9].x', '[0-9][0-9][0-9].x'];

  /**
   * The ref patterns of every branch whose name ends in '.x'.
   *
   * A '*' doesn't match a '/', so the second pattern covers names such as
   * 'feature/2.x'. The patterns are case-sensitive, and 'endsWith()' in a
   * workflow expression isn't, so they match '.X' too.
   */
  public const VERSION_BRANCH_REFS = ['refs/heads/*.[xX]', 'refs/heads/**/*.[xX]'];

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
   * Define the tag ruleset.
   *
   * A tag push starts a deployment, so only the maintain and admin roles can
   * create, move or delete a tag.
   *
   * @return array{body: array, rule_types: list<string>, actor_ids: list<int>, managed_parameters: array<string, list<string>>, merged_lists: array<string, array{string, string}>}
   *   The ruleset body, and the rule types, role IDs, rule parameters and rule
   *   lists it manages.
   */
  public static function tag(): array {
    return [
      'body' => [
        'name' => 'tags',
        'target' => 'tag',
        'enforcement' => 'active',
        'conditions' => ['ref_name' => ['include' => ['~ALL'], 'exclude' => []]],
        'rules' => [['type' => 'creation'], ['type' => 'update'], ['type' => 'deletion']],
        'bypass_actors' => [self::roleActor(self::ROLE_MAINTAIN), self::roleActor(self::ROLE_ADMIN)],
      ],
      'rule_types' => ['creation', 'update', 'deletion'],
      'actor_ids' => [self::ROLE_MAINTAIN, self::ROLE_ADMIN],
      'managed_parameters' => [],
      'merged_lists' => [],
    ];
  }

  /**
   * Define the version branch ruleset.
   *
   * A push to a branch whose name ends in '.x' can deploy without a review, so
   * only the maintain and admin roles can create one.
   *
   * @return array{body: array, rule_types: list<string>, actor_ids: list<int>, managed_parameters: array<string, list<string>>, merged_lists: array<string, array{string, string}>}
   *   The ruleset body, and the rule types, role IDs, rule parameters and rule
   *   lists it manages.
   */
  public static function versionBranch(): array {
    return [
      'body' => [
        'name' => 'version-branches',
        'target' => 'branch',
        'enforcement' => 'active',
        'conditions' => ['ref_name' => ['include' => self::VERSION_BRANCH_REFS, 'exclude' => []]],
        'rules' => [['type' => 'creation']],
        'bypass_actors' => [self::roleActor(self::ROLE_MAINTAIN), self::roleActor(self::ROLE_ADMIN)],
      ],
      'rule_types' => ['creation'],
      'actor_ids' => [self::ROLE_MAINTAIN, self::ROLE_ADMIN],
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
   * file assigns. A new commit dismisses the approvals of a pull request. An
   * update keeps the other parameters of an existing pull request rule, such as
   * its required approvals and its stale review dismissal.
   *
   * The code scanning rule blocks a merge on an error or a security alert of
   * high severity or above from any of its tools. An update keeps the tools of
   * an existing code scanning rule with their thresholds, and adds the missing
   * ones. The check that code scanning reports for each tool is required too,
   * since GitHub marks only a required status check as required on a pull
   * request.
   *
   * @param list<string> $checks
   *   The required checks of the workflows. Without any, the ruleset keeps the
   *   workflow checks it has.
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
  public static function branch(array $checks, bool $major_branches = TRUE, array $tools = []): array {
    $major_refs = $major_branches ? array_map(static fn(string $pattern): string => 'refs/heads/' . $pattern, self::MAJOR_BRANCH_PATTERNS) : [];
    $refs = ['~DEFAULT_BRANCH', ...$major_refs];
    $pull_request = [
      'required_approving_review_count' => 0,
      'dismiss_stale_reviews_on_push' => TRUE,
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

    $bind = static fn(string $check, int $app_id): array => ['context' => $check, 'integration_id' => $app_id];
    $required_checks = [
      ...array_map(static fn(string $check): array => $bind($check, self::ACTIONS_APP_ID), $checks),
      ...array_map(static fn(string $tool): array => $bind($tool, self::CODE_SCANNING_APP_ID), $tools),
    ];

    if ($required_checks !== []) {
      $rules[] = [
        'type' => 'required_status_checks',
        'parameters' => [
          'strict_required_status_checks_policy' => TRUE,
          'do_not_enforce_on_create' => FALSE,
          'required_status_checks' => $required_checks,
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
        'bypass_actors' => [self::roleActor(self::ROLE_ADMIN)],
      ],
      'rule_types' => $rule_types,
      'actor_ids' => [self::ROLE_ADMIN],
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
  public static function roleActor(int $id): array {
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
   * 'keptChecks()' lists too, such as the 'codecov/patch' check of the Codecov
   * app. For a rule type in 'merged_lists', it keeps the items of the existing
   * list and adds the items whose key value it lacks.
   *
   * @param array{body: array, rule_types: list<string>, actor_ids: list<int>, managed_parameters: array<string, list<string>>, merged_lists: array<string, array{string, string}>} $ruleset
   *   The ruleset, as 'branch()' defines it.
   * @param list<string> $other_checks
   *   The names of the workflow checks to keep when the ruleset already
   *   requires them.
   *
   * @return string
   *   What changed.
   */
  public function apply(array $ruleset, array $other_checks = []): string {
    $body = $ruleset['body'];
    $path = 'repos/' . $this->repository . '/rulesets';
    $id = NULL;

    foreach ($this->client->list($path . '?includes_parents=false', 'Administration: read') as $item) {
      $own = in_array(Client::field($item, 'source_type'), ['', 'Repository'], TRUE);

      if ($own && Client::field($item, 'name') === $body['name'] && Client::field($item, 'target') === $body['target']) {
        $id = (int) Client::field($item, 'id');
        break;
      }
    }

    $parameters = array_column($body['rules'], 'parameters', 'type');
    $checks = array_column((array) ($parameters['required_status_checks']['required_status_checks'] ?? []), 'context');
    $tools = array_column((array) ($parameters['code_scanning']['code_scanning_tools'] ?? []), 'tool');
    $details = $body['name'] . ($checks === [] ? '' : sprintf(' with %d required checks: %s', count($checks), implode('; ', $checks)));
    $scanning = $tools === [] ? '' : sprintf(' and code scanning results from %s', implode(', ', $tools));

    if ($id === NULL) {
      $this->plan->add(Plan::line('RULESET', $body['name'], 'ADD', 'target=' . Plan::value($body['target']), 'enforcement=' . Plan::value($body['enforcement'])));

      foreach (self::changes([], $body) as $change) {
        $this->plan->add(Plan::line('RULESET', $body['name'], ...$change));
      }

      Client::expect($this->client->request('POST', $path, $body), 'Administration: write', [201]);

      return 'created ' . $details . $scanning;
    }

    $existing = (array) Client::expect($this->client->request('GET', $path . '/' . $id), 'Administration: read');
    $existing_rules = Client::items($existing['rules'] ?? []);
    $existing_parameters = array_column($existing_rules, 'parameters', 'type');

    $kept_checks = [];
    $name = $body['name'];
    $keep = function (string ...$details) use ($name): void {
      $this->plan->add(Plan::line('RULESET', $name, 'KEEP', ...$details));
    };

    foreach ($body['rules'] as $index => $rule) {
      $managed = $ruleset['managed_parameters'][$rule['type']] ?? NULL;
      $kept = $existing_parameters[$rule['type']] ?? NULL;

      if ($managed !== NULL && is_array($kept)) {
        $body['rules'][$index]['parameters'] = array_replace($rule['parameters'], $kept, array_intersect_key($rule['parameters'], array_flip($managed)));

        foreach (array_diff_key($kept, array_flip($managed)) as $parameter => $value) {
          if (array_key_exists($parameter, $rule['parameters']) && self::normalize($value) !== self::normalize($rule['parameters'][$parameter])) {
            $keep($rule['type'] . '.' . $parameter, Plan::value($value));
          }
        }
      }

      if ($rule['type'] === 'required_status_checks' && is_array($kept)) {
        $managed_checks = $rule['parameters']['required_status_checks'];
        $kept_checks = self::keptChecks($managed_checks, Client::items($kept['required_status_checks'] ?? []), $other_checks);
        $body['rules'][$index]['parameters']['required_status_checks'] = [...$managed_checks, ...$kept_checks];

        foreach ($kept_checks as $check) {
          $keep('required_status_check', Plan::value(Client::field($check, 'context')));
        }
      }

      [$list, $key] = $ruleset['merged_lists'][$rule['type']] ?? [NULL, NULL];

      if ($list !== NULL && is_array($kept)) {
        $kept_items = Client::items($kept[$list] ?? []);
        $kept_keys = array_map(static fn(array $item): string => Client::field($item, $key), $kept_items);
        $added = array_filter($rule['parameters'][$list], static fn(array $item): bool => !in_array($item[$key], $kept_keys, TRUE));
        $body['rules'][$index]['parameters'][$list] = [...$kept_items, ...array_values($added)];

        foreach ($kept_items as $item) {
          if (!in_array(self::normalize($item), array_map(self::normalize(...), $rule['parameters'][$list]), TRUE)) {
            $keep(self::itemName($list), Plan::value(Client::field($item, $key)));
          }
        }
      }
    }

    if ($kept_checks !== []) {
      $details .= sprintf(', keeping other checks: %s', implode('; ', array_map(static fn(array $check): string => Client::field($check, 'context'), $kept_checks)));
    }

    $details .= $scanning;

    $kept_rules = array_filter($existing_rules, static fn(array $rule): bool => !in_array(Client::field($rule, 'type'), $ruleset['rule_types'], TRUE));
    $kept_actors = array_filter(Client::items($existing['bypass_actors'] ?? []), static fn(array $actor): bool => Client::field($actor, 'actor_type') !== 'RepositoryRole' || !in_array((int) Client::field($actor, 'actor_id'), $ruleset['actor_ids'], TRUE));
    $body['rules'] = [...$body['rules'], ...array_values($kept_rules)];
    $body['bypass_actors'] = [...$body['bypass_actors'], ...array_values($kept_actors)];

    foreach ($kept_rules as $rule) {
      $keep('rule', Plan::value(Client::field($rule, 'type')));
    }

    foreach ($kept_actors as $actor) {
      $keep('bypass_actor', self::actorName($actor));
    }

    $current = array_intersect_key($existing, $body);

    // GitHub returns the rules in its own order, not in the order of an update.
    if (self::normalize(self::sortRules($current)) === self::normalize(self::sortRules($body))) {
      return 'unchanged';
    }

    // A body that differs only in order changes nothing that a line names.
    $changes = self::changes($current, $body) ?: [['SET', 'order']];

    foreach ($changes as $change) {
      $this->plan->add(Plan::line('RULESET', $body['name'], ...$change));
    }

    Client::expect($this->client->request('PUT', $path . '/' . $id, $body), 'Administration: write');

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
  public static function changes(array $current, array $body): array {
    $list_keys = ['required_status_checks' => 'context', 'code_scanning_tools' => 'tool'];
    $changes = [];

    if (array_key_exists('enforcement', $current) && $current['enforcement'] !== ($body['enforcement'] ?? NULL)) {
      $enforcement = Plan::value($current['enforcement']);
      $changes[] = ['SET', 'enforcement', $enforcement, '->', Plan::value($body['enforcement'] ?? NULL)];
    }

    foreach (['include', 'exclude'] as $list) {
      $old = array_map(strval(...), (array) ($current['conditions']['ref_name'][$list] ?? []));
      $new = array_map(strval(...), (array) ($body['conditions']['ref_name'][$list] ?? []));

      foreach (array_diff($new, $old) as $ref) {
        $changes[] = ['ADD', 'ref_name.' . $list, Plan::value($ref)];
      }

      foreach (array_diff($old, $new) as $ref) {
        $changes[] = ['REMOVE', 'ref_name.' . $list, Plan::value($ref)];
      }
    }

    $old_rules = array_column(Client::items($current['rules'] ?? []), NULL, 'type');
    $new_rules = array_column(Client::items($body['rules'] ?? []), NULL, 'type');

    foreach ($new_rules as $type => $rule) {
      $added = !isset($old_rules[$type]);
      $old_parameters = $added ? [] : (array) ($old_rules[$type]['parameters'] ?? []);
      $new_parameters = (array) ($rule['parameters'] ?? []);

      // A new rule names its scalar parameters on its own line.
      if ($added) {
        $scalars = array_filter($new_parameters, static fn(mixed $value): bool => !is_array($value));
        $assignments = array_map(static fn(string $key, mixed $value): string => $key . '=' . Plan::value($value), array_keys($scalars), $scalars);
        $changes[] = ['ADD', 'rule', Plan::value((string) $type), ...$assignments];
      }

      foreach (array_keys($new_parameters + $old_parameters) as $parameter) {
        $old = $old_parameters[$parameter] ?? NULL;
        $new = $new_parameters[$parameter] ?? NULL;

        if (isset($list_keys[$parameter])) {
          $key = $list_keys[$parameter];
          $keyed = static fn(mixed $items): array => array_column(Client::items($items), NULL, $key);
          $changes = [...$changes, ...self::listChanges(self::itemName($parameter), $keyed($old), $keyed($new))];

          continue;
        }

        if (($added && !is_array($new)) || self::normalize($old) === self::normalize($new)) {
          continue;
        }

        $changes[] = ['SET', $type . '.' . $parameter, Plan::value($old), '->', Plan::value($new)];
      }
    }

    foreach (array_keys(array_diff_key($old_rules, $new_rules)) as $type) {
      $changes[] = ['REMOVE', 'rule', Plan::value((string) $type)];
    }

    $actors = static function (mixed $items): array {
      $items = Client::items($items);

      return array_combine(array_map(self::actorName(...), $items), $items);
    };

    $old_actors = $actors($current['bypass_actors'] ?? []);
    $new_actors = $actors($body['bypass_actors'] ?? []);

    return [...$changes, ...self::listChanges('bypass_actor', $old_actors, $new_actors)];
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
  public static function listChanges(string $item, array $old, array $new): array {
    $changes = [];

    foreach ($new as $id => $value) {
      if (!array_key_exists($id, $old)) {
        $changes[] = ['ADD', $item, Plan::value((string) $id)];

        continue;
      }

      foreach (array_keys($value + $old[$id]) as $field) {
        if (self::normalize($old[$id][$field] ?? NULL) === self::normalize($value[$field] ?? NULL)) {
          continue;
        }

        $old_value = Plan::value($old[$id][$field] ?? NULL);
        $new_value = Plan::value($value[$field] ?? NULL);
        $changes[] = ['SET', $item, Plan::value((string) $id), (string) $field, $old_value, '->', $new_value];
      }
    }

    foreach (array_keys(array_diff_key($old, $new)) as $id) {
      $changes[] = ['REMOVE', $item, Plan::value((string) $id)];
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
  public static function itemName(string $list): string {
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
  public static function actorName(array $actor): string {
    return Client::field($actor, 'actor_type') . ':' . Client::field($actor, 'actor_id');
  }

  /**
   * List the existing required checks that a ruleset doesn't manage.
   *
   * A ruleset with checks of GitHub Actions manages every check of GitHub
   * Actions other than '$other_checks'. A check of another integration, or of
   * none, stays, unless a managed check has the same context and replaces it.
   * That covers code scanning too, which also reports the checks of tools that
   * the ruleset doesn't manage.
   *
   * @param list<array<mixed>> $checks
   *   The required checks of the ruleset.
   * @param list<array<mixed>> $existing_checks
   *   The required checks of the existing rule.
   * @param list<string> $other_checks
   *   The names of the GitHub Actions checks that the ruleset doesn't manage.
   *
   * @return list<array<mixed>>
   *   The existing checks to keep, in their order.
   */
  public static function keptChecks(array $checks, array $existing_checks, array $other_checks = []): array {
    $manages_actions = in_array(self::ACTIONS_APP_ID, array_column($checks, 'integration_id'), TRUE);
    $contexts = array_column($checks, 'context');

    return array_values(array_filter($existing_checks, static function (array $check) use ($manages_actions, $contexts, $other_checks): bool {
      $context = $check['context'] ?? NULL;

      if (in_array($context, $contexts, TRUE)) {
        return FALSE;
      }

      return !$manages_actions || ($check['integration_id'] ?? NULL) !== self::ACTIONS_APP_ID || in_array($context, $other_checks, TRUE);
    }));
  }

  /**
   * Sort the rules of a ruleset by their type.
   *
   * @param array<mixed> $ruleset
   *   The ruleset.
   *
   * @return array<mixed>
   *   The ruleset with sorted rules.
   */
  public static function sortRules(array $ruleset): array {
    $rules = Client::items($ruleset['rules'] ?? []);
    usort($rules, static fn(array $a, array $b): int => strcmp(Client::field($a, 'type'), Client::field($b, 'type')));
    $ruleset['rules'] = $rules;

    return $ruleset;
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
  public static function normalize(mixed $value): mixed {
    if (!is_array($value)) {
      return $value;
    }

    $value = array_map(self::normalize(...), $value);

    if (!array_is_list($value)) {
      ksort($value);
    }

    return $value;
  }

}
