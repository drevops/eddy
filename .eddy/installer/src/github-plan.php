<?php

/**
 * @file
 * The GitHub setup and its dry-run plan.
 */

declare(strict_types=1);

/**
 * Configure the GitHub repository.
 *
 * Each setting reads the repository and changes only what differs, so a run
 * repeats safely. A setting that the token or the plan doesn't allow is
 * skipped, and the other settings still run.
 *
 * @param array{repository: string, create: bool, visibility: string|null, settings: list<string>, labels_prune: bool} $settings
 *   The settings that 'github_settings()' builds.
 * @param \Closure|null $request
 *   Sends a request, as 'github_request()' does. Defaults to that function.
 *
 * @return list<string>
 *   The line that reports each setting.
 *
 * @throws \Exception
 *   When a setting failed, with every line as the message.
 */
function github_configure(array $settings, ?\Closure $request = NULL): array {
  $request ??= github_request(...);
  $repository = $settings['repository'];

  github_check_origin($repository);

  $lines = [];
  $state = github_repository_state($request, $repository);

  // A repository that a failed push left empty gets its first push on the
  // next run.
  if ($state === NULL || github_repository_empty($request, $repository)) {
    if (!$settings['create']) {
      throw new \Exception(sprintf("GitHub repository %s does not exist, holds no commits, or the token can't access it. Answer yes to 'Create the repository' to create it and push the project.", $repository));
    }

    // Git rejects an invalid branch name, so the name is checked before the
    // repository exists.
    $branch = github_initial_branch();

    // An empty repository that was deleted after the questions asks no
    // visibility, so nothing decides the visibility of a new one.
    if ($state === NULL && $settings['visibility'] === NULL) {
      throw new \Exception(sprintf('GitHub repository %s no longer exists. Answer the questions again to choose the visibility of a new one.', $repository));
    }

    if ($state === NULL) {
      $lines[] = 'Repository: ' . github_create_repository($request, $repository, $settings['visibility'] === 'private');
    }
    // A repository that appeared after the visibility answer can be public
    // when private was asked for, so nothing is pushed to it.
    elseif ($settings['visibility'] !== NULL && (($state['private'] ?? FALSE) === TRUE) !== ($settings['visibility'] === 'private')) {
      throw new \Exception(sprintf('GitHub repository %s already exists and is not %s. Change its visibility on GitHub or answer the questions again.', $repository, $settings['visibility']));
    }

    $lines[] = 'Push: ' . github_push($repository, $branch);
    $state = github_repository_state($request, $repository) ?? throw new \Exception(sprintf('GitHub repository %s was created but could not be read.', $repository));
  }

  $failed = FALSE;

  foreach (github_sections($request, $repository, $state, $settings) as $label => $apply) {
    try {
      $lines[] = $label . ': ' . $apply();
    }
    catch (\RuntimeException $exception) {
      $skipped = in_array($exception->getCode(), [GITHUB_SKIPPED, GITHUB_FORBIDDEN], TRUE);
      $failed = $failed || !$skipped;
      $lines[] = sprintf('%s: %s (%s)', $label, $skipped ? 'skipped' : 'failed', $exception->getMessage());
    }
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
 * @param array{repository: string, create: bool, visibility: string|null, settings: list<string>, labels_prune: bool} $settings
 *   The settings that 'github_settings()' builds.
 *
 * @return list<string>
 *   The line that reports each setting, and the retry instruction after a
 *   failure.
 */
function github_install_step(array $settings): array {
  try {
    return github_configure($settings);
  }
  catch (\Exception $exception) {
    return [...explode("\n", $exception->getMessage()), GITHUB_RETRY];
  }
}

/**
 * Check whether the lines of the GitHub setup report a failure.
 *
 * @param array<mixed> $lines
 *   The lines that 'github_install_step()' returns, as the flow passes them.
 *
 * @return bool
 *   Whether the setup failed.
 */
function github_lines_failed(array $lines): bool {
  return in_array(GITHUB_RETRY, $lines, TRUE);
}

/**
 * List what the setup would change in the GitHub repository.
 *
 * Every write is answered without being sent, so each setting runs the steps
 * of 'github_configure()' and reports each difference it acts on as a plan
 * line. A setting that can't be read reports an UNREADABLE line, and one that
 * the plan or the visibility rules out a SKIPPED line. The rulesets, branch
 * protection, environments and secrets that the setup doesn't manage, but
 * that cover the same branches or deploy secrets, follow as UNMANAGED lines.
 *
 * @param array{repository: string, create: bool, visibility: string|null, settings: list<string>, labels_prune: bool} $settings
 *   The settings that 'github_settings()' builds.
 * @param \Closure|null $request
 *   Sends a request, as 'github_request()' does. Defaults to that function.
 *
 * @return list<string>
 *   The plan lines, in the order of the settings.
 *
 * @throws \Exception
 *   When the repository doesn't exist, holds no commits or can't be read.
 */
function github_plan(array $settings, ?\Closure $request = NULL): array {
  $read = github_read_only($request ?? github_request(...));
  $repository = $settings['repository'];

  github_check_origin($repository);

  $state = github_repository_state($read, $repository);

  if ($state === NULL || github_repository_empty($read, $repository)) {
    throw new \Exception(sprintf("GitHub repository %s does not exist, holds no commits, or the token can't access it, so it has no settings to compare.", $repository));
  }

  $lines = [];
  $plan = static function (string $line) use (&$lines): void {
    $lines[] = $line;
  };

  foreach (github_sections($read, $repository, $state, $settings, $plan) as $label => $apply) {
    try {
      $apply();
    }
    catch (\RuntimeException $exception) {
      $status = $exception->getCode() === GITHUB_SKIPPED ? 'SKIPPED' : 'UNREADABLE';
      $plan(sprintf('%s %s (%s)', $status, str_replace(' ', '_', strtolower($label)), $exception->getMessage()));
    }
  }

  github_plan_unmanaged($read, $repository, $state, $settings['settings'], $plan);

  return $lines;
}

/**
 * Wrap a request function so that it sends only reads.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 *
 * @return \Closure
 *   Sends a GET through the wrapped function, and answers any other request
 *   with 'GITHUB_DRY_RUN' without sending it.
 */
function github_read_only(\Closure $request): \Closure {
  $unsent = ['status' => GITHUB_DRY_RUN, 'body' => NULL, 'message' => ''];

  return static fn(string $method, string $path, ?array $body = NULL): array => $method === 'GET' ? $request($method, $path, $body) : $unsent;
}

/**
 * Report what the setup doesn't manage but that overlaps what it manages.
 *
 * Rulesets of other names, classic branch protection on the branches that
 * the default branch ruleset covers, other environments that hold a deploy
 * secret and organization secrets named like a deploy secret are reported.
 * A read that fails reports an UNREADABLE line, because GitHub answers 404
 * for a token without access as for a missing setting.
 *
 * @param \Closure $request
 *   Sends a read, as 'github_read_only()' returns it.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param array $state
 *   The repository, as GitHub returns it.
 * @param list<string> $selected
 *   The selected settings, as keys of 'github_settings_options()'.
 * @param \Closure $plan
 *   Receives each plan line.
 */
function github_plan_unmanaged(\Closure $request, string $repository, array $state, array $selected, \Closure $plan): void {
  $path = 'repos/' . $repository;
  $reads = [];

  if (array_intersect(['tag_ruleset', 'branch_ruleset'], $selected) !== []) {
    $reads['rulesets'] = static function () use ($request, $path, $plan): void {
      $managed = [['tags', 'tag'], ['default-branch', 'branch']];

      foreach (github_list($request, $path . '/rulesets?includes_parents=true', 'Administration: read') as $ruleset) {
        $source = github_field($ruleset, 'source_type') === '' ? 'Repository' : github_field($ruleset, 'source_type');

        if ($source === 'Repository' && in_array([github_field($ruleset, 'name'), github_field($ruleset, 'target')], $managed, TRUE)) {
          continue;
        }

        $plan(sprintf('UNMANAGED ruleset %s target=%s source=%s', github_plan_value(github_field($ruleset, 'name')), github_plan_value(github_field($ruleset, 'target')), github_plan_value($source)));
      }
    };
  }

  if (in_array('branch_ruleset', $selected, TRUE)) {
    $reads['branch_protection'] = static function () use ($request, $path, $state, $plan): void {
      $default_branch = (string) ($state['default_branch'] ?? 'main');
      $admin = ($state['permissions']['admin'] ?? FALSE) === TRUE;

      foreach (github_list($request, $path . '/branches?protected=true', 'Metadata: read') as $branch) {
        $name = github_field($branch, 'name');

        if ($name !== $default_branch && !workflow_branches_match(GITHUB_MAJOR_BRANCH_PATTERNS, $name)) {
          continue;
        }

        $response = $request('GET', $path . '/branches/' . rawurlencode($name) . '/protection');

        try {
          github_expect($response, 'Administration: read');
          $plan(sprintf('UNMANAGED branch_protection %s', github_plan_value($name)));
        }
        catch (\RuntimeException $exception) {
          // Only an admin's 404 means that the branch has no protection.
          if ($response['status'] !== 404 || !$admin) {
            $plan(sprintf('UNREADABLE branch_protection %s (%s)', github_plan_value($name), $exception->getMessage()));
          }
        }
      }
    };
  }

  if (in_array('release_environment', $selected, TRUE)) {
    $reads['environments'] = static function () use ($request, $path, $plan): void {
      foreach (github_list($request, $path . '/environments', 'Actions: read', 'environments') as $environment) {
        $name = github_field($environment, 'name');

        if (in_array(strtolower($name), [GITHUB_RELEASE_ENVIRONMENT, GITHUB_CANARY_ENVIRONMENT], TRUE)) {
          continue;
        }

        $secrets = array_intersect(GITHUB_DEPLOY_SECRETS, github_secret_names($request, $path . '/environments/' . rawurlencode($name) . '/secrets', 'Environments: read'));

        if ($secrets !== []) {
          $plan(sprintf('UNMANAGED environment %s secrets=%s', github_plan_value($name), implode(',', $secrets)));
        }
      }
    };

    $reads['organization_secrets'] = static function () use ($request, $path, $plan): void {
      foreach (array_intersect(GITHUB_DEPLOY_SECRETS, github_secret_names($request, $path . '/actions/organization-secrets', 'Secrets: read')) as $name) {
        $plan(sprintf('UNMANAGED secret %s source=organization', $name));
      }
    };
  }

  foreach ($reads as $name => $read) {
    try {
      $read();
    }
    catch (\RuntimeException $exception) {
      $plan(sprintf('UNREADABLE %s (%s)', $name, $exception->getMessage()));
    }
  }
}

/**
 * Ignore a plan line, for a setup that applies the settings.
 *
 * @param string $line
 *   The plan line.
 */
function github_no_plan(string $line): void {
}

/**
 * Format a name or a value of a plan line.
 *
 * A string without a space, a quote, an equals sign or a control character
 * stays as it is, so a line splits on spaces. Any other value, such as a
 * label name with a space or a list, is written as JSON, which escapes the
 * control characters of a name that a collaborator chose.
 *
 * @param mixed $value
 *   The value.
 *
 * @return string
 *   The value as a single token.
 */
function github_plan_value(mixed $value): string {
  return match (TRUE) {
    is_bool($value) => $value ? 'true' : 'false',
    $value === NULL => 'null',
    is_string($value) && preg_match('/^[^\s"=\x00-\x1f\x7f]+$/D', $value) === 1 => $value,
    default => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
  };
}

/**
 * Build a plan line.
 *
 * @param string $kind
 *   What the line is about, such as 'RULESET'.
 * @param string $name
 *   The name of the item, such as 'default-branch'.
 * @param string $action
 *   'ADD', 'SET', 'REMOVE', 'MOVE' or 'KEEP'.
 * @param string ...$details
 *   The tokens that follow, already formatted.
 *
 * @return string
 *   The line.
 */
function github_plan_line(string $kind, string $name, string $action, string ...$details): string {
  return implode(' ', [$kind, github_plan_value($name), $action, ...$details]);
}

/**
 * Build the plan line of a value that changes.
 *
 * @param string $kind
 *   What the line is about, such as 'SETTING'.
 * @param string $name
 *   The name of the item, such as 'allow_merge_commit'.
 * @param string $field
 *   The field of the item that changes, already formatted, or an empty
 *   string when the item is the value.
 * @param mixed $old
 *   The current value.
 * @param mixed $new
 *   The value the setup sets.
 *
 * @return string
 *   The line, such as 'SETTING allow_merge_commit SET true -> false'.
 */
function github_plan_set(string $kind, string $name, string $field, mixed $old, mixed $new): string {
  $tokens = [...($field === '' ? [] : [$field]), github_plan_value($old), '->', github_plan_value($new)];

  return github_plan_line($kind, $name, 'SET', ...$tokens);
}

/**
 * Check whether a plan holds a difference.
 *
 * Every line other than a KEEP, UNMANAGED or SKIPPED line names a difference
 * or a setting that can't be read, so the repository can't be shown to match.
 *
 * @param list<string> $lines
 *   The plan lines.
 *
 * @return bool
 *   Whether a line names a difference.
 */
function github_plan_holds_changes(array $lines): bool {
  foreach ($lines as $line) {
    if (preg_match('/^(?:UNMANAGED|SKIPPED) |^\S+ (?:"(?:[^"\\\\]|\\\\.)*"|[^"\s]\S*) KEEP(?: |$)/', $line) !== 1) {
      return TRUE;
    }
  }

  return FALSE;
}
