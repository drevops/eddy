<?php

/**
 * @file
 * The GitHub repository: origin, creation, settings order and push.
 */

declare(strict_types=1);

/**
 * Check that the 'origin' remote names the repository to configure.
 *
 * A created repository is pushed to 'origin', so a remote that names another
 * repository stops the setup before anything changes. Both the fetch URL and
 * every push URL are checked, because git pushes to the push URLs.
 *
 * @param string $repository
 *   The repository, as 'owner/name'.
 *
 * @throws \Exception
 *   When 'origin' names another repository.
 */
function github_check_origin(string $repository): void {
  // A linked worktree has a '.git' file rather than a directory.
  if (!file_exists('.git')) {
    return;
  }

  $urls = [];

  foreach ([['remote', 'get-url', 'origin'], ['remote', 'get-url', '--push', '--all', 'origin']] as $arguments) {
    [$exit_code, $output] = github_git($arguments, FALSE);

    if ($exit_code === 0) {
      $urls = [...$urls, ...array_filter(array_map(trim(...), explode("\n", $output)))];
    }
  }

  foreach (array_unique($urls) as $url) {
    if (!github_url_names($url, $repository)) {
      throw new \Exception(sprintf("GitHub repository %s does not match the 'origin' remote %s. Change the answer or the remote.", $repository, $url));
    }
  }
}

/**
 * Check whether a git remote URL names a GitHub repository.
 *
 * @param string $url
 *   The remote URL.
 * @param string $repository
 *   The repository, as 'owner/name'.
 *
 * @return bool
 *   Whether the URL points to the repository on GitHub or on the server in
 *   'INSTALL_GITHUB_URL'.
 */
function github_url_names(string $url, string $repository): bool {
  $named = github_repository_from_url($url) ?? (string) preg_replace('/\.git$/', '', rtrim($url, '/'));

  return strcasecmp($named, $repository) === 0 || strcasecmp($named, github_git_url() . '/' . $repository) === 0;
}

/**
 * Check whether a GitHub repository holds no commits.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 *
 * @return bool
 *   Whether the repository has no branch.
 *
 * @throws \RuntimeException
 *   When the branches can't be read, so nothing is pushed on a guess.
 */
function github_repository_empty(\Closure $request, string $repository): bool {
  return github_expect($request('GET', 'repos/' . $repository . '/branches?per_page=1'), 'Metadata: read') === [];
}

/**
 * Read the paths of the installers within the current directory.
 *
 * @return list<string>
 *   The path of the running installer relative to the current directory, when
 *   it runs from there, and the downloaded installer in 'INSTALL_BOOTSTRAP'
 *   that ran it.
 */
function github_installer_path(): array {
  $file = realpath(__FILE__);
  $cwd = realpath((string) getcwd());
  $paths = [];

  if ($file !== FALSE && $cwd !== FALSE && str_starts_with($file, $cwd . DIRECTORY_SEPARATOR)) {
    $paths[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($file, strlen($cwd) + 1));
  }

  $bootstrap = trim((string) getenv('INSTALL_BOOTSTRAP'));

  if ($bootstrap !== '') {
    $paths[] = $bootstrap;
  }

  return array_values(array_unique($paths));
}

/**
 * Mark the project as committed by the GitHub setup, or read the mark.
 *
 * @param bool $committed
 *   Whether to mark the project as committed.
 *
 * @return bool
 *   Whether the GitHub setup committed the project.
 */
function github_committed(bool $committed = FALSE): bool {
  static $value = FALSE;

  $value = $value || $committed;

  return $value;
}

/**
 * Pick the branch that the first push of a project goes to.
 *
 * In a git repository, it is the current branch. Otherwise it is the first
 * 'push' branch of the test workflow that is a branch name rather than a
 * pattern, because the workflows run on those branches only. A filter of
 * patterns that match '1.x', such as '[0-9]+.x', names the first release
 * branch of a Drupal.org project.
 *
 * @return string
 *   The branch.
 *
 * @throws \Exception
 *   When the current branch can't be read.
 */
function github_initial_branch(): string {
  if (file_exists('.git')) {
    return trim(github_git(['symbolic-ref', '--short', 'HEAD'])[1]);
  }

  $file = '.github/workflows/test.yml';
  $branches = is_file($file) ? array_map(workflow_scalar(...), workflow_push_branches((string) file_get_contents($file))) : [];

  foreach ($branches as $branch) {
    if (strpbrk($branch, '*?+[!\\') === FALSE && github_git(['check-ref-format', '--branch', $branch], FALSE)[0] === 0) {
      return $branch;
    }
  }

  return $branches !== [] && workflow_branches_match($branches, '1.x') ? '1.x' : 'main';
}

/**
 * List the settings to apply, in order.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param array $state
 *   The repository, as GitHub returns it.
 * @param array{repository: string, create: bool, visibility: string|null, settings: list<string>, labels_prune: bool} $settings
 *   The settings that 'github_settings()' builds.
 * @param \Closure|null $plan
 *   Receives each plan line in a dry run, or NULL when the settings apply.
 *
 * @return array<string, \Closure(): string>
 *   Map of the label of each selected setting to the function that applies it
 *   and reports the change.
 */
function github_sections(\Closure $request, string $repository, array $state, array $settings, ?\Closure $plan = NULL): array {
  $private = ($state['private'] ?? FALSE) === TRUE;
  $default_branch = (string) ($state['default_branch'] ?? 'main');
  $selected = array_flip($settings['settings']);
  $sections = [];
  // A dry run creates no environment, so the deploy secrets are compared with
  // the environments that the environment settings would create.
  $planned_environments = $plan instanceof \Closure ? [GITHUB_RELEASE_ENVIRONMENT, GITHUB_CANARY_ENVIRONMENT] : [];
  $plan ??= github_no_plan(...);

  if (isset($selected['general'])) {
    $sections['General settings'] = static fn(): string => github_apply_general($request, $repository, $state, $plan);
  }

  if (isset($selected['labels'])) {
    $sections['Labels'] = static fn(): string => github_apply_labels($request, $repository, $settings['labels_prune'], $plan);
  }

  if (isset($selected['security'])) {
    $sections['Secret scanning'] = static fn(): string => github_apply_secret_scanning($request, $repository, $state, $plan);
    $sections['Dependabot alerts'] = static fn(): string => github_apply_dependabot_alerts($request, $repository, $plan);
    $sections['Private vulnerability reporting'] = static fn(): string => github_apply_vulnerability_reporting($request, $repository, $private, $plan);
    $sections['Workflow token'] = static fn(): string => github_apply_workflow_token($request, $repository, $plan);
  }

  if (isset($selected['immutable_releases'])) {
    $sections['Immutable releases'] = static fn(): string => github_apply_immutable_releases($request, $repository, $plan);
  }

  if (isset($selected['release_environment'])) {
    $sections['Release environment'] = static fn(): string => github_apply_release_environment($request, $repository, $default_branch, $plan);
    $sections['Canary environment'] = static fn(): string => github_apply_canary_environment($request, $repository, $default_branch, $plan);
    $sections['Deploy secrets'] = static fn(): string => github_apply_deploy_secrets($request, $repository, $plan, $planned_environments);
  }

  if (isset($selected['tag_ruleset'])) {
    $sections['Tag ruleset'] = static fn(): string => github_apply_ruleset($request, $repository, github_tag_ruleset(), $plan);
  }

  if (isset($selected['branch_ruleset'])) {
    $sections['Default branch ruleset'] = static function () use ($request, $repository, $private, $default_branch, $plan): string {
      $checks = github_required_checks($private, $default_branch);
      $tools = github_code_scanning_tools($private, $default_branch);

      return github_apply_ruleset($request, $repository, github_branch_ruleset($checks, github_major_branches_checked($private, $checks), $tools), $plan);
    };
  }

  return $sections;
}

/**
 * Read a GitHub repository.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 *
 * @return array|null
 *   The repository, as GitHub returns it, or NULL when it does not exist or
 *   the token can't access it.
 *
 * @throws \RuntimeException
 *   When the request fails for another reason.
 */
function github_repository_state(\Closure $request, string $repository): ?array {
  $response = $request('GET', 'repos/' . $repository);

  if ($response['status'] === 404) {
    return NULL;
  }

  return (array) github_expect($response, 'Metadata: read');
}

/**
 * Create a GitHub repository.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param bool $private
 *   Whether the repository is private.
 *
 * @return string
 *   What was created.
 */
function github_create_repository(\Closure $request, string $repository, bool $private): string {
  [$owner, $name] = explode('/', $repository, 2);
  $user = (array) github_expect($request('GET', 'user'), 'Metadata: read');
  $path = strcasecmp($owner, github_field($user, 'login')) === 0 ? 'user/repos' : 'orgs/' . $owner . '/repos';

  try {
    github_expect($request('POST', $path, ['name' => $name, 'private' => $private]), 'Administration: write', [201]);
  }
  catch (\RuntimeException $exception) {
    throw new \Exception(sprintf('Could not create GitHub repository %s: %s.', $repository, $exception->getMessage()), 0, $exception);
  }

  return sprintf('created %s (%s)', $repository, $private ? 'private' : 'public');
}

/**
 * Commit the project when it has no commit, and push it.
 *
 * The repository on GitHub holds no commits yet.
 *
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param string $branch
 *   The branch to push, as 'github_initial_branch()' picks it.
 *
 * @return string
 *   What was pushed.
 */
function github_push(string $repository, string $branch): string {
  if (!file_exists('.git')) {
    github_git(['init', '--initial-branch=' . $branch]);
  }

  $notes = [];

  if (github_git(['rev-parse', '--verify', '--quiet', 'HEAD'], FALSE)[0] !== 0) {
    if (trim(github_git(['config', 'user.email'], FALSE)[1]) === '') {
      throw new \Exception('Set your git email with \'git config --global user.email "you@example.com"\' to commit the project before it is pushed.');
    }

    // The checksum files verified the download, and the installer that runs
    // the setup can sit in the project as a download of its own.
    $excluded = [...RELEASE_CHECKSUM_FILES, ...github_installer_path()];
    $excludes = array_map(static fn(string $file): string => ':(exclude)' . $file, $excluded);
    github_git(['add', '--all', '--', '.', ...$excludes]);
    // A file staged before the setup stays in the index through 'add'.
    github_git(['rm', '-r', '--cached', '--quiet', '--ignore-unmatch', '--', ...$excluded]);

    // The update skill reads the release of the project from this message.
    $version = template_version(TEMPLATE_VERSION);
    $message = $version === NULL ? 'Initial commit.' : sprintf('Updated scaffold to %s.', $version);
    github_git(['commit', '--quiet', '--message', $message]);
    github_committed(TRUE);
    $notes[] = 'committed the project';
  }
  elseif (trim(github_git(['status', '--porcelain'])[1]) !== '') {
    $notes[] = 'uncommitted changes stay local';
  }

  if (github_git(['remote', 'get-url', 'origin'], FALSE)[0] !== 0) {
    github_git(['remote', 'add', 'origin', github_git_url() . '/' . $repository . '.git']);
  }

  // A 'url.<base>.insteadOf' rule can send the push of a new remote elsewhere.
  github_check_origin($repository);

  // The token goes through the environment, so it appears in no command line
  // and no git config file.
  // Only the branch goes out: a tag pushed before the tag ruleset and the
  // release environment exist would deploy without an approval.
  $refspec = 'refs/heads/' . $branch . ':refs/heads/' . $branch;
  github_git(['push', '--quiet', '--no-follow-tags', '--set-upstream', 'origin', $refspec], TRUE, [
    'GIT_CONFIG_COUNT' => '1',
    'GIT_CONFIG_KEY_0' => 'http.' . github_git_url() . '/.extraheader',
    'GIT_CONFIG_VALUE_0' => 'AUTHORIZATION: basic ' . base64_encode('x-access-token:' . github_token()),
    'GIT_TERMINAL_PROMPT' => '0',
  ]);

  return implode(', ', ['pushed ' . $branch, ...$notes]);
}

/**
 * Run git in the current directory.
 *
 * @param array<int, string> $arguments
 *   The git arguments.
 * @param bool $required
 *   Whether a non-zero exit code throws.
 * @param array<string, string> $env
 *   Variables added to the environment.
 *
 * @return array{int, string}
 *   The exit code and the output.
 *
 * @throws \Exception
 *   When the command fails and is required.
 */
function github_git(array $arguments, bool $required = TRUE, array $env = []): array {
  $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
  $process = proc_open(['git', ...$arguments], $descriptors, $pipes, NULL, $env === [] ? NULL : [...getenv(), ...$env]);

  if (!is_resource($process)) {
    // @codeCoverageIgnoreStart
    throw new \Exception('Could not run git.');
    // @codeCoverageIgnoreEnd
  }

  // Both pipes are drained together, so a hook that fills the error pipe
  // can't block git while the output is read.
  stream_set_blocking($pipes[1], FALSE);
  stream_set_blocking($pipes[2], FALSE);
  $output = '';
  $error = '';

  while (!feof($pipes[1]) || !feof($pipes[2])) {
    $output_chunk = (string) fread($pipes[1], 8192);
    $error_chunk = (string) fread($pipes[2], 8192);
    $output .= $output_chunk;
    $error .= $error_chunk;

    if ($output_chunk === '' && $error_chunk === '') {
      usleep(10000);
    }
  }

  fclose($pipes[1]);
  fclose($pipes[2]);
  $exit_code = proc_close($process);

  if ($required && $exit_code !== 0) {
    throw new \Exception(sprintf("'git %s' failed: %s", $arguments[0], trim($error . $output)));
  }

  return [$exit_code, $output];
}
