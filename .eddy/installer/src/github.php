<?php

/**
 * @file
 * The github command, its prompts and the GitHub API client.
 */

declare(strict_types=1);

use AlexSkrypnyk\Prompty\Prompty;
use AlexSkrypnyk\Prompty\PromptyFlow;

/**
 * Configure the GitHub repository of an existing project.
 *
 * It runs the GitHub questions of the installer on their own and leaves the
 * project files untouched. With '--dry-run', it changes nothing on GitHub
 * and prints the plan lines of 'github_plan()' on stdout, so the questions
 * and the progress go to the progress output.
 *
 * @param array<string> $arguments
 *   The arguments after 'github'.
 * @param resource|\Closure|null $progress
 *   Where a dry run draws the questions and the progress. Defaults to STDERR.
 *
 * @return int
 *   The exit code: 0, 1 on a failure, and 2 for a dry run whose plan holds a
 *   difference.
 */
function github_command(array $arguments = [], mixed $progress = NULL): int {
  // An installer without the option would apply what it was asked to preview,
  // so an unknown argument stops the command.
  $unknown = array_values(array_diff($arguments, ['--dry-run']));

  if ($unknown !== []) {
    throw new \Exception(sprintf('The github command takes only --dry-run, not %s.', join_list($unknown)));
  }

  $dry_run = in_array('--dry-run', $arguments, TRUE);

  if (github_token() === '') {
    throw new \Exception(sprintf('Set %s to a GitHub token to configure the GitHub repository. See https://eddy.drevops.com/installation#configure-the-github-repository.', GITHUB_TOKEN_VARIABLE));
  }

  // An existing project publishes nothing unless creation is asked for.
  $flow = github_prompts(Prompty::flow(), static fn(): string => origin_github_repository() ?? github_default_repository(basename((string) getcwd())), FALSE, NULL, $dry_run);
  $lines = [];

  if ($dry_run) {
    $flow->task(
      'github_plan',
      'Reading the GitHub repository',
      static function (array $answers) use (&$lines): bool {
        $lines = github_plan(github_settings($answers));

        return TRUE;
      },
      success: static function () use (&$lines): string {
        return github_plan_holds_changes($lines) ? 'The plan holds differences' : 'The repository matches the project';
      },
    )->unnumbered();
  }
  else {
    $flow->task('github_configure', 'Configuring the GitHub repository', static fn(array $answers): array => github_configure(github_settings($answers)), success: 'Configured the GitHub repository')->unnumbered();
  }

  try {
    $results = $flow->run(
      intro: $dry_run ? 'Eddy - GitHub repository dry run' : 'Eddy - GitHub repository setup',
      outro: $dry_run ? 'Dry run complete. Nothing changed on GitHub.' : 'GitHub repository settings complete.',
      cancelled: 'Cancelled.',
      failed: 'Failed.',
      numbering: TRUE,
      env_prefix: 'INSTALL_',
      output: $dry_run ? ($progress ?? STDERR) : NULL,
      interactive: 'auto',
    );
  }
  catch (\Exception $exception) {
    if (!Prompty::isDrawn($exception)) {
      throw $exception;
    }

    return 1;
  }

  if ($results === NULL) {
    return 1;
  }

  if (!$dry_run) {
    return 0;
  }

  print implode('', array_map(static fn(string $line): string => $line . "\n", $lines));

  return github_plan_holds_changes($lines) ? 2 : 0;
}

/**
 * Add the questions of the GitHub repository setup to a flow.
 *
 * A 'No' to a parent question doesn't skip its children, so each question
 * takes the condition that decides whether the setup runs.
 *
 * @param PromptyFlow $flow
 *   The flow, with the scope the questions go into open.
 * @param \Closure $default_repository
 *   Takes the answers and returns the default repository, as 'owner/name'.
 * @param bool $create
 *   The default answer to creating a repository that doesn't exist.
 * @param \Closure|null $enabled
 *   Takes the answers and returns whether to ask the questions, or NULL to
 *   always ask them.
 * @param bool $dry_run
 *   Whether the setup is a dry run, which creates nothing and so asks
 *   nothing about creating the repository.
 *
 * @return PromptyFlow
 *   The flow.
 */
function github_prompts(PromptyFlow $flow, \Closure $default_repository, bool $create, ?\Closure $enabled = NULL, bool $dry_run = FALSE): PromptyFlow {
  $enabled ??= static fn(): bool => TRUE;
  $status = static fn(array $answers): string => $enabled($answers) ? github_repository_status((string) $answers['github_repository']) : 'ready';

  return $flow
    ->text('github_repository', 'GitHub repository', default: $default_repository, description: 'The repository to configure, as owner/name.', transform: trim(...), validate: github_repository_error(...))
    ->when($enabled)
    ->confirm(
      'github_create',
      'Create the repository',
      default: $create,
      description: static fn(array $answers): string => sprintf("%s does not exist on GitHub, holds no commits, or the token can't access it. Yes creates it when it's missing, commits the project and pushes it.", $answers['github_repository']),
    )
    ->when(static fn(array $answers): bool => !$dry_run && $status($answers) !== 'ready')
    ->children()
    ->select('github_visibility', 'Visibility', options: ['public' => 'Public', 'private' => 'Private'], default: 'public', description: 'A private repository skips secret scanning, private vulnerability reporting and the code scanning check, which need a paid plan there.')
    ->when(static fn(array $answers): bool => $status($answers) === 'missing' && $answers['github_create'] === TRUE)
    ->end()
    ->multiselect(
      'github_settings',
      'Repository settings',
      options: github_settings_options(),
      default: array_keys(github_settings_options()),
      description: 'Each setting reads the repository first and changes only what differs.',
      hints: github_settings_hints(),
    )
    ->when($enabled)
    ->confirm(
      'github_labels_prune',
      'Delete labels not in the list',
      default: FALSE,
      description: 'Removes every other label, such as the ones GitHub adds to a new repository.',
    )
    ->when(static fn(array $answers): bool => $enabled($answers) && in_array('labels', (array) $answers['github_settings'], TRUE));
}

/**
 * Define the selectable settings of the GitHub repository setup.
 *
 * @return array<string, string>
 *   Map of setting to its label, in the order they are applied.
 */
function github_settings_options(): array {
  return [
    'general' => 'General settings',
    'labels' => 'Labels',
    'security' => 'Security settings',
    'immutable_releases' => 'Immutable releases',
    'release_environment' => 'Deployment environments',
    'tag_ruleset' => 'Tag ruleset',
    'branch_ruleset' => 'Default branch ruleset with required checks',
  ];
}

/**
 * Describe what each setting of the GitHub repository setup applies.
 *
 * @return array<string, string>
 *   Map of setting to its hint.
 */
function github_settings_hints(): array {
  return [
    'general' => 'Squash and rebase merges, auto-merge, branch deletion after a merge, and no wiki, projects or discussions.',
    'labels' => '12 labels for pull request triage, such as AUTOMERGE and Needs review.',
    'security' => 'Secret scanning with push protection, Dependabot alerts, private vulnerability reporting and a read-only workflow token.',
    'immutable_releases' => 'Locks the tag and the assets of every published release.',
    'release_environment' => "Creates release, which makes each version tag wait for your approval before it deploys, and canary for branch deployments. Pull requests can't read the deploy secrets in them.",
    'tag_ruleset' => 'Lets only the maintain and admin roles create, move or delete a tag.',
    'branch_ruleset' => 'Blocks deleting and force-pushing the default branch and the major branches, such as 2.x, and requires the CI checks of your workflows.',
  ];
}

/**
 * Build the settings of the GitHub repository setup from the answers.
 *
 * @param array $answers
 *   The answers, keyed by prompt.
 *
 * @return array{repository: string, create: bool, visibility: string|null, settings: list<string>, labels_prune: bool}
 *   The settings that 'github_configure()' takes.
 */
function github_settings(array $answers): array {
  return [
    'repository' => (string) $answers['github_repository'],
    // A repository that exists skips the prompt, which answers NULL.
    'create' => ($answers['github_create'] ?? NULL) === TRUE,
    // Only a repository that is missing asks for its visibility.
    'visibility' => isset($answers['github_visibility']) ? (string) $answers['github_visibility'] : NULL,
    'settings' => array_values(array_map(strval(...), (array) $answers['github_settings'])),
    'labels_prune' => ($answers['github_labels_prune'] ?? NULL) === TRUE,
  ];
}

/**
 * Read the token of the GitHub repository setup.
 *
 * Only this variable counts, so a 'GITHUB_TOKEN' exported for another tool
 * never changes a repository.
 *
 * @return string
 *   The token, or an empty string when it is not set.
 */
function github_token(): string {
  return trim((string) getenv(GITHUB_TOKEN_VARIABLE));
}

/**
 * Read the base URL of the GitHub REST API.
 *
 * @return string
 *   The URL without a trailing slash.
 */
function github_api_url(): string {
  $url = trim((string) getenv('INSTALL_GITHUB_API_URL'));

  return rtrim($url === '' ? 'https://api.github.com' : $url, '/');
}

/**
 * Read the base URL that git pushes a created repository to.
 *
 * @return string
 *   The URL without a trailing slash.
 */
function github_git_url(): string {
  $url = trim((string) getenv('INSTALL_GITHUB_URL'));

  return rtrim($url === '' ? 'https://github.com' : $url, '/');
}

/**
 * Check a GitHub repository answer.
 *
 * @param string $value
 *   The repository, as 'owner/name'.
 *
 * @return string|null
 *   The reason the value is not valid, or NULL when it is.
 */
function github_repository_error(string $value): ?string {
  if (trim($value) === '') {
    return 'GitHub repository is required.';
  }

  try {
    parse_github_repository($value);
  }
  catch (\Exception $exception) {
    return $exception->getMessage();
  }

  return NULL;
}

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
function github_default_repository(string $name): string {
  try {
    $user = github_expect(github_request('GET', 'user'), 'Metadata: read');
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
function github_repository_status(string $repository): string {
  static $status = [];

  if (!isset($status[$repository])) {
    try {
      $request = github_request(...);

      if (github_repository_state($request, $repository) === NULL) {
        $status[$repository] = 'missing';
      }
      else {
        $status[$repository] = github_repository_empty($request, $repository) ? 'empty' : 'ready';
      }
    }
    catch (\RuntimeException) {
      $status[$repository] = 'ready';
    }
  }

  return $status[$repository];
}

/**
 * Send a request to the GitHub REST API, with the setup token when one is set.
 *
 * @param string $method
 *   The HTTP method.
 * @param string $path
 *   The path below the API URL, such as 'repos/owner/name'.
 * @param array|null $body
 *   The JSON body, or NULL for none.
 *
 * @return array{status: int, body: mixed, message: string}
 *   The HTTP status, or 0 when the request failed, the decoded body and the
 *   message GitHub returned with an error.
 */
function github_request(string $method, string $path, ?array $body = NULL): array {
  $headers = [
    'Accept: application/vnd.github+json',
    'User-Agent: eddy-installer',
    'X-GitHub-Api-Version: 2022-11-28',
  ];

  // GitHub rejects an empty token, and answers public reads without one.
  if (github_token() !== '') {
    $headers[] = 'Authorization: Bearer ' . github_token();
  }

  $content = $body === NULL ? '' : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

  if ($body !== NULL) {
    $headers[] = 'Content-Type: application/json';
  }

  // GitHub rejects a PUT without a length, and the stream sends none for an
  // empty body.
  if ($method !== 'GET') {
    $headers[] = 'Content-Length: ' . strlen($content);
  }

  // The stream would send the token to any host a redirect names, so the
  // redirects are followed here, within the origin of the API URL only.
  $context = stream_context_create([
    'http' => [
      'method' => $method,
      'header' => implode("\r\n", $headers),
      'content' => $content,
      'ignore_errors' => TRUE,
      'follow_location' => 0,
      'timeout' => 30,
    ],
  ]);
  $url = github_api_url() . '/' . ltrim($path, '/');

  for ($redirects = 0; $redirects <= 3; $redirects++) {
    $stream = @fopen($url, 'r', FALSE, $context);

    if ($stream === FALSE) {
      return ['status' => 0, 'body' => NULL, 'message' => error_get_last()['message'] ?? 'the request failed'];
    }

    $response = (string) stream_get_contents($stream);
    $meta = stream_get_meta_data($stream);
    fclose($stream);

    $received = array_values(array_filter((array) ($meta['wrapper_data'] ?? []), is_string(...)));
    $location = github_redirect($received, $url);

    if ($location === NULL) {
      return github_response($received, $response);
    }

    $url = $location;
  }

  return ['status' => 0, 'body' => NULL, 'message' => 'too many redirects'];
}

/**
 * Read the redirect of a response that stays within the API origin.
 *
 * @param array<int, string> $headers
 *   The response headers.
 * @param string $url
 *   The URL that was requested.
 *
 * @return string|null
 *   The URL to request next, or NULL when the response is no redirect or
 *   points to another origin.
 */
function github_redirect(array $headers, string $url): ?string {
  $response = github_response($headers, '');

  if (!in_array($response['status'], [301, 302, 307, 308], TRUE)) {
    return NULL;
  }

  $location = NULL;

  foreach ($headers as $header) {
    if (preg_match('/^Location:\s*(\S+)/i', $header, $matches) === 1) {
      $location = $matches[1];
    }
  }

  if ($location === NULL) {
    return NULL;
  }

  $origin = static fn(string $value): string => (string) preg_replace('#^([a-z][a-z0-9+.-]*://[^/]+).*$#i', '$1', $value);

  if (str_starts_with($location, '/')) {
    $location = $origin($url) . $location;
  }

  return strcasecmp($origin($location), $origin(github_api_url())) === 0 ? $location : NULL;
}

/**
 * Parse a response of the GitHub REST API.
 *
 * @param array<int, string> $headers
 *   The response headers. A redirect adds a status line per response.
 * @param string $content
 *   The response body.
 *
 * @return array{status: int, body: mixed, message: string}
 *   The status of the last response, the decoded body and the error message.
 */
function github_response(array $headers, string $content): array {
  $status = 0;

  foreach ($headers as $header) {
    if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $header, $matches) === 1) {
      $status = (int) $matches[1];
    }
  }

  $body = $content === '' ? NULL : json_decode($content, TRUE);
  $message = is_array($body) && is_string($body['message'] ?? NULL) ? $body['message'] : '';

  foreach (is_array($body) && is_array($body['errors'] ?? NULL) ? $body['errors'] : [] as $error) {
    $detail = is_array($error) ? ($error['message'] ?? $error['code'] ?? '') : $error;

    if (is_string($detail) && $detail !== '') {
      $message .= ': ' . $detail;
    }
  }

  return ['status' => $status, 'body' => $body, 'message' => $message];
}

/**
 * Return the body of a response with an expected status.
 *
 * @param array{status: int, body: mixed, message: string} $response
 *   The response.
 * @param string $permission
 *   The token permission the request needs, such as 'Administration: write'.
 * @param array<int> $statuses
 *   The statuses that mean success.
 *
 * @return mixed
 *   The decoded body.
 *
 * @throws \RuntimeException
 *   When the status is another one. The code is 'GITHUB_FORBIDDEN' when the
 *   token doesn't allow the request, and 'GITHUB_SKIPPED' when the plan
 *   doesn't.
 */
function github_expect(array $response, string $permission, array $statuses = [200]): mixed {
  // A dry run sends no write, so the write it answers succeeds.
  if ($response['status'] === GITHUB_DRY_RUN || in_array($response['status'], $statuses, TRUE)) {
    return $response['body'];
  }

  $message = $response['message'];

  // GitHub answers a rate limit with 403 or 429. The setting didn't run, so it
  // fails rather than counting as skipped.
  if ($response['status'] === 429 || preg_match('/rate limit/i', $message) === 1) {
    throw new \RuntimeException(trim(sprintf('rate limited (HTTP %d %s), so run the setup again later', $response['status'], $message)));
  }

  // GitHub answers a feature that the plan lacks with 403 or 422, and names
  // the plan in the message.
  if (preg_match('/upgrade to github|github pro|github team|advanced security/i', $message) === 1) {
    throw new \RuntimeException('needs a public repository or a paid plan', GITHUB_SKIPPED);
  }

  if ($response['status'] === 403) {
    throw new \RuntimeException(sprintf('token lacks %s', $permission), GITHUB_FORBIDDEN);
  }

  throw new \RuntimeException($response['status'] === 0 ? $message : trim(sprintf('HTTP %d %s', $response['status'], $message)));
}

/**
 * List the maps in a value of a decoded response.
 *
 * @param mixed $value
 *   The value, such as the list of labels.
 *
 * @return list<array<mixed>>
 *   The items that are arrays.
 */
function github_items(mixed $value): array {
  return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
}

/**
 * Read every page of a list from the GitHub REST API.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $path
 *   The path of the list, with any query.
 * @param string $permission
 *   The token permission the request needs.
 * @param string $key
 *   The key that holds the list in the response, or an empty string for a
 *   response that is the list.
 *
 * @return list<array<mixed>>
 *   The items of every page, up to 10 pages of 100.
 */
function github_list(\Closure $request, string $path, string $permission, string $key = ''): array {
  $items = [];

  for ($page = 1; $page <= 10; $page++) {
    $body = github_expect($request('GET', $path . (str_contains($path, '?') ? '&' : '?') . 'per_page=100&page=' . $page), $permission);
    $batch = github_items($key === '' ? $body : (is_array($body) ? ($body[$key] ?? []) : []));
    $items = [...$items, ...$batch];

    if (count($batch) < 100) {
      break;
    }
  }

  return $items;
}

/**
 * Read a scalar field of a map in a decoded response.
 *
 * @param array<mixed> $item
 *   The map.
 * @param string $key
 *   The field.
 *
 * @return string
 *   The value, or an empty string when the field is missing or not scalar.
 */
function github_field(array $item, string $key): string {
  $value = $item[$key] ?? NULL;

  return is_scalar($value) ? (string) $value : '';
}
