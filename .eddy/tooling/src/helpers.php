<?php

/**
 * @file
 * Helper functions for the Eddy tooling commands.
 *
 * This file provides reusable PHP helper functions shared by the 'eddy-*'
 * command scripts, enabling consistent behavior across all tooling.
 *
 * ## Why We Use These Helpers
 *
 * These helper functions serve several critical purposes:
 *
 * 1. **Consistency**: Standardized output formatting (info, task, pass, fail)
 *    ensures all 'eddy-*' scripts produce uniform, recognizable messages.
 *
 * 2. **Reusability**: Common operations (files operations, command execution,
 *    etc.) are centralized to avoid code duplication.
 *
 * 3. **Testability**: All functions are designed to be mockable and testable,
 *    with comprehensive unit tests ensuring reliability.
 *
 * 4. **Maintainability**: Changes to core functionality (e.g., output
 *    formatting) only need to be made in one place.
 *
 * @phpcs:disable Drupal.NamingConventions.ValidFunctionName.InvalidName
 */

declare(strict_types=1);

namespace DrevOps\Eddy\Tooling;

// -----------------------------------------------------------------------------
// Output.
// -----------------------------------------------------------------------------

/**
 * Output a note message.
 */
function NOTE(string $format, string|int|float ...$args): void {
  echo sprintf('       %s%s', sprintf($format, ...$args), "\n");
}

/**
 * Output a task message.
 */
function TASK(string $format, string|int|float ...$args): void {
  print_tagged('[TASK]', '34', $format, ...$args);
}

/**
 * Output an info message.
 */
function INFO(string $format, string|int|float ...$args): void {
  print_tagged('[INFO]', '36', $format, ...$args);
}

/**
 * Output a success message.
 */
function PASS(string $format, string|int|float ...$args): void {
  print_tagged('[ OK ]', '32', $format, ...$args);
}

/**
 * Output a failure message.
 */
function FAIL(string $format, string|int|float ...$args): void {
  FAIL_NO_EXIT($format, ...$args);
  quit(1);
}

/**
 * Output a failure message and do not exit.
 */
function FAIL_NO_EXIT(string $format, string|int|float ...$args): void {
  print_tagged('[FAIL]', '31', $format, ...$args);
}

/**
 * Output a tagged line, coloured when the terminal supports it.
 *
 * @param string $tag
 *   The tag that opens the line, such as '[TASK]'.
 * @param string $color
 *   The ANSI code that styles the line, such as '34' for blue.
 * @param string $format
 *   The sprintf() format of the message.
 * @param string|int|float ...$args
 *   The values for the format.
 */
function print_tagged(string $tag, string $color, string $format, string|int|float ...$args): void {
  $message = sprintf($format, ...$args);

  echo term_supports_color() ? "\033[" . $color . 'm' . $tag . ' ' . $message . "\033[0m\n" : $tag . ' ' . $message . "\n";
}

/**
 * Check if terminal supports colors.
 */
function term_supports_color(): bool {
  return getenv('TERM') === 'dumb' || getenv('TERM') === FALSE ? FALSE : stream_isatty(STDOUT);
}

/**
 * Render a URL as a scannable QR code in the terminal.
 *
 * Uses `qrencode -t ANSIUTF8` to draw the code with Unicode block glyphs.
 * A missing `qrencode` binary fails rather than returning quietly, so a
 * requested code never goes undrawn without explanation.
 *
 * @param string $url
 *   The URL to encode. An empty string renders nothing, so an optional URL
 *   can be passed through without guarding first.
 */
function print_qrcode(string $url): void {
  if ($url === '') {
    return;
  }

  if (command_path('qrencode') === FALSE) {
    FAIL("Command 'qrencode' is not available. Install it from https://fukuchi.org/works/qrencode/ to render QR codes.");
  }

  passthru(sprintf('qrencode -t ANSIUTF8 %s', escapeshellarg($url)));
}

// -----------------------------------------------------------------------------
// Values.
// -----------------------------------------------------------------------------

/**
 * Split text into lines on any line ending.
 *
 * @param string $text
 *   The text to split.
 *
 * @return array<int, string>
 *   The lines.
 */
function split_lines(string $text): array {
  return preg_split('/\r\n|\r|\n/', $text) ?: [];
}

/**
 * Check whether git connects to a remote over SSH.
 *
 * Git reads 'ssh://', 'git+ssh://' and 'ssh+git://' URLs, and the scp-like
 * '[user@]host:path' form, as SSH. A colon after the first slash is part of a
 * local path, and so is a drive letter on Windows.
 *
 * @param string $remote
 *   The URL or path of the remote.
 *
 * @return bool
 *   TRUE when git connects to the remote over SSH.
 */
function is_ssh_remote(string $remote): bool {
  if (preg_match('#^([A-Za-z][A-Za-z0-9+.-]*)://#', $remote, $matches) === 1) {
    return in_array(strtolower($matches[1]), ['ssh', 'git+ssh', 'ssh+git'], TRUE);
  }

  if (is_windows() && preg_match('/^[A-Za-z]:/', $remote) === 1) {
    return FALSE;
  }

  $colon = strpos($remote, ':');

  if ($colon === FALSE) {
    return FALSE;
  }

  $slash = strpos($remote, '/');

  return $slash === FALSE || $colon < $slash;
}

/**
 * Check whether a tag name is a release version.
 *
 * A version is 3 numbers with an optional suffix after a '-', such as '1.2.3'
 * or '1.2.3-rc.1'. The suffix holds only letters, digits, dots and hyphens,
 * so 'v1.2.3' and '1.2.3+build.1' are not versions.
 *
 * @param string $name
 *   The tag name.
 *
 * @return bool
 *   TRUE when the name is a version.
 */
function is_version_tag(string $name): bool {
  return preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/D', $name) === 1;
}

/**
 * Check whether a branch name is a major branch, such as '2.x'.
 *
 * @param string $name
 *   The branch name.
 *
 * @return bool
 *   TRUE when the name is digits followed by '.x'.
 */
function is_major_branch(string $name): bool {
  return preg_match('/^\d+\.x$/D', $name) === 1;
}

/**
 * Run git and capture its standard output.
 *
 * Git runs without a shell, so each argument reaches it as it is. On Windows,
 * escapeshellarg() replaces the '%' and '!' that a ref name can hold. The
 * standard error is discarded, so a failure that the caller handles prints
 * nothing.
 *
 * @param list<string> $arguments
 *   The arguments after 'git'.
 *
 * @return string|null
 *   The output without its trailing line ending, or NULL when git exits with
 *   a non-zero code or cannot be started.
 */
function git_output(array $arguments): ?string {
  $pipes = [];
  $null = null_device();
  $descriptors = [0 => ['file', $null, 'r'], 1 => ['pipe', 'w'], 2 => ['file', $null, 'w']];
  $process = proc_open(['git', ...$arguments], $descriptors, $pipes);

  if (!is_resource($process)) {
    return NULL;
  }

  $output = (string) stream_get_contents($pipes[1]);
  fclose($pipes[1]);

  return proc_close($process) === 0 ? rtrim($output, "\r\n") : NULL;
}

/**
 * Print a message as a GitHub Actions annotation.
 *
 * Prints nothing outside GitHub Actions, where the line would be noise.
 *
 * @param string $type
 *   The annotation type: 'error', 'warning' or 'notice'.
 * @param string $message
 *   The message.
 */
function github_annotation(string $type, string $message): void {
  if (getenv('GITHUB_ACTIONS') !== 'true') {
    return;
  }

  // The workflow command ends at a line break, which it reads escaped.
  echo '::' . $type . '::' . str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $message) . "\n";
}

/**
 * Report a failure in the log and as a GitHub Actions annotation, then exit.
 *
 * @param string $message
 *   The failure.
 * @param string ...$notes
 *   Lines that follow the failure in the log only.
 */
function fail_annotated(string $message, string ...$notes): void {
  github_annotation('error', $message);
  FAIL_NO_EXIT('%s', $message);

  foreach ($notes as $note) {
    NOTE('%s', $note);
  }

  quit(1);
}

/**
 * Fetch every branch of 'origin' into its remote-tracking ref.
 *
 * @param string $github_token
 *   A GitHub token that the fetch authenticates with, or an empty string to
 *   fetch with the credentials git already has.
 */
function fetch_origin_branches(string $github_token): void {
  if ($github_token !== '' && !origin_on_github()) {
    NOTE('GITHUB_TOKEN is not sent, since origin is not a repository on GitHub.');
    $github_token = '';
  }

  // Git reads the header from the environment, so the token stays out of
  // every command line and is gone before a later push. The entry follows the
  // existing ones, so the URL rewrites that the origin check saw still apply.
  // Its URL scope keeps the header off every other host.
  $count = (string) getenv('GIT_CONFIG_COUNT');
  $index = ctype_digit($count) ? (int) $count : 0;
  $auth = $github_token === '' ? [] : [
    'GIT_CONFIG_COUNT' => (string) ($index + 1),
    'GIT_CONFIG_KEY_' . $index => 'http.' . github_server_url() . '.extraheader',
    'GIT_CONFIG_VALUE_' . $index => 'AUTHORIZATION: basic ' . base64_encode('x-access-token:' . $github_token),
  ];

  $saved = [];

  foreach ($auth as $name => $value) {
    $saved[$name] = getenv($name);
    putenv($name . '=' . $value);
  }

  passthru_or_fail('git fetch --prune --no-tags origin ' . escapeshellarg('+refs/heads/*:refs/remotes/origin/*'), 'Unable to fetch the branches of origin.');

  foreach ($saved as $name => $value) {
    putenv($value === FALSE ? $name : $name . '=' . $value);
  }
}

/**
 * Get the URL of the GitHub server, ending in a '/'.
 *
 * @return string
 *   GITHUB_SERVER_URL in GitHub Actions, and 'https://github.com/'
 *   everywhere else.
 */
function github_server_url(): string {
  return rtrim(getenv_default('GITHUB_SERVER_URL', 'https://github.com'), '/') . '/';
}

/**
 * Check that every URL of 'origin' names a repository on the GitHub server.
 *
 * The GitHub server is GITHUB_SERVER_URL in GitHub Actions, and
 * 'https://github.com' everywhere else.
 *
 * @return bool
 *   TRUE when 'origin' has URLs and every fetch and push URL starts with the
 *   server URL and a '/'.
 */
function origin_on_github(): bool {
  $server = github_server_url();
  $fetch = git_output(['remote', 'get-url', '--all', 'origin']);
  $push = git_output(['remote', 'get-url', '--push', '--all', 'origin']);

  if ($fetch === NULL || $push === NULL) {
    return FALSE;
  }

  foreach (array_merge(split_lines($fetch), split_lines($push)) as $url) {
    if (!str_starts_with($url, $server)) {
      return FALSE;
    }
  }

  return TRUE;
}

/**
 * Read the branch or tag that a run by hand deploys, and its commit.
 *
 * @param string $tag
 *   The tag to deploy, or an empty string to deploy the current branch.
 *
 * @return array{ref: string, commit: string}
 *   The branch or tag, and the full SHA of its commit.
 */
function local_deploy_ref(string $tag): array {
  if ($tag !== '') {
    $commit = git_output(['rev-parse', '--verify', '--quiet', 'refs/tags/' . $tag . '^{commit}']);

    if ($commit === NULL) {
      fail_annotated(sprintf("Tag '%s' does not exist.", $tag));
    }

    return ['ref' => $tag, 'commit' => (string) $commit];
  }

  // '--short' prints 'heads/main' for a branch that shares its name with a
  // tag, so the full ref is read instead.
  $ref = (string) git_output(['symbolic-ref', '--quiet', 'HEAD']);

  if (!str_starts_with($ref, 'refs/heads/') || $ref === 'refs/heads/') {
    fail_annotated('Unable to determine the branch to deploy because HEAD is detached. Check out a branch, or set DEPLOY_REF and DEPLOY_COMMIT.');
  }

  return ['ref' => substr($ref, strlen('refs/heads/')), 'commit' => (string) git_output(['rev-parse', 'HEAD'])];
}

/**
 * Read the default branch of 'origin' from the branch 'origin/HEAD' names.
 *
 * @return string
 *   The default branch.
 */
function origin_default_branch(): string {
  // A clone keeps the 'origin/HEAD' of its creation, which goes stale when
  // the repository changes its default branch. A failed refresh keeps it.
  git_output(['remote', 'set-head', 'origin', '--auto']);

  // '--short' prints 'remotes/origin/main' when a tag is named 'origin/main'.
  $head = (string) git_output(['symbolic-ref', '--quiet', 'refs/remotes/origin/HEAD']);

  if (!str_starts_with($head, 'refs/remotes/origin/') || $head === 'refs/remotes/origin/') {
    fail_annotated('Unable to determine the default branch of origin. Set DEPLOY_DEFAULT_BRANCH, or run "git remote set-head origin --auto".');
  }

  return substr($head, strlen('refs/remotes/origin/'));
}

/**
 * Decide what a run of a branch or tag deploys.
 *
 * A tag on the commit deploys as that tag alone. It must be a version on the
 * default branch or on a major branch, or the run fails. A branch deploys to
 * its own name while the commit is its tip on 'origin'. The destination branch
 * of the default branch can be renamed, and the run fails when the new name
 * is another branch of 'origin'.
 *
 * Reads the remote-tracking refs of 'origin', so fetch them first.
 *
 * @param string $ref
 *   The branch or tag to deploy.
 * @param string $commit
 *   The full SHA of the commit to deploy.
 * @param string $default_branch
 *   The default branch of the repository.
 * @param string $default_destination
 *   The destination branch of the default branch, or an empty string for the
 *   default branch itself.
 * @param bool $is_ci_run
 *   TRUE when a CI run tested the commit, so a branch that moved past it
 *   skips the deployment. FALSE for a run by hand, which fails instead.
 *
 * @return array{branch: string, tag: string}
 *   The destination branch, or the tag to push, with the other one empty.
 */
function resolve_deploy_ref(string $ref, string $commit, string $default_branch, string $default_destination, bool $is_ci_run): array {
  // A tag push reports the tag name as the ref. A branch can share a name with
  // an unrelated tag, so the ref counts as a tag only when that tag points at
  // the commit.
  if (in_array($ref, split_lines(git_output(['tag', '--points-at', $commit]) ?? ''), TRUE)) {
    // Pushing the tagged commit to a branch rewinds the branch when the tag is
    // behind its tip, so only the tag is deployed.
    return ['branch' => '', 'tag' => resolve_deploy_tag($ref, $commit, $default_branch)];
  }

  check_deploy_tip($ref, $commit, $is_ci_run);

  // Several branches deploy, so a shared destination branch would let each one
  // replace the others' code. The runs of the default branch and of the branch
  // that the rename names both fail on a collision.
  $renamed = $default_destination !== '' && $default_destination !== $default_branch;
  $collides = $renamed && in_array($ref, [$default_branch, $default_destination], TRUE);

  if ($collides && git_output(['show-ref', '--verify', '--quiet', 'refs/remotes/origin/' . $default_destination]) !== NULL) {
    fail_annotated(
      sprintf("DEPLOY_BRANCH sends the default branch '%s' to '%s', which is also a branch of this repository that deploys to its own name, so the 2 branches would replace each other's code there.", $default_branch, $default_destination),
      'Set DEPLOY_BRANCH to a name that no other branch of this repository has, or remove it.',
    );
  }

  if ($default_destination !== '' && $ref !== $default_branch) {
    NOTE('DEPLOY_BRANCH renames the destination of the default branch only, so %s deploys to its own name.', $ref);
  }

  $branch = $ref === $default_branch && $default_destination !== '' ? $default_destination : $ref;
  PASS('Commit %s is the tip of %s, which deploys to branch %s.', $commit, $ref, $branch);

  return ['branch' => $branch, 'tag' => ''];
}

/**
 * Check that a commit is the tip of its branch on 'origin'.
 *
 * Deploying any other commit would rewind the remote branch or ship commits
 * that 'origin' lacks. A CI run skips the deployment, since its runs finish
 * out of order and a newer run deploys the tip. A run by hand fails.
 *
 * @param string $branch
 *   The branch.
 * @param string $commit
 *   The full SHA of the commit to deploy.
 * @param bool $is_ci_run
 *   TRUE when a CI run tested the commit.
 */
function check_deploy_tip(string $branch, string $commit, bool $is_ci_run): void {
  $remote_branch = 'refs/remotes/origin/' . $branch;
  $tip = git_output(['rev-parse', '--verify', '--quiet', $remote_branch]);

  if ($tip === $commit) {
    return;
  }

  if ($is_ci_run) {
    $message = sprintf('Skip deployment because %s is no longer the tip of %s.', $commit, $branch);
    github_annotation('notice', $message);
    PASS('%s', $message);
    quit(0);
  }

  if ($tip === NULL) {
    fail_annotated(sprintf("Branch '%s' is not on origin. Push it, then deploy again.", $branch));
  }

  if (git_output(['merge-base', '--is-ancestor', $commit, $remote_branch]) !== NULL) {
    fail_annotated(sprintf("Branch '%s' is behind origin. Pull it, then deploy again.", $branch));
  }

  fail_annotated(sprintf("Branch '%s' has commits that are not on origin. Push them, then deploy again.", $branch));
}

/**
 * Check that a tag on the tested commit may deploy.
 *
 * @param string $tag
 *   The tag.
 * @param string $commit
 *   The commit that the tag points at.
 * @param string $default_branch
 *   The default branch of the repository.
 *
 * @return string
 *   The tag.
 */
function resolve_deploy_tag(string $tag, string $commit, string $default_branch): string {
  if (!is_version_tag($tag)) {
    fail_annotated(sprintf("Tag '%s' is not a version, such as 1.2.3 or 1.2.3-rc.1, so it is not deployed.", $tag));
  }

  $branches = git_output(['for-each-ref', '--format=%(refname:strip=3)', 'refs/remotes/origin/']);

  if ($branches === NULL) {
    fail_annotated('Unable to list the branches of origin.');
  }

  // A tag can point at any commit, so only a tag on the default branch or a
  // major branch is deployed.
  foreach (split_lines((string) $branches) as $branch) {
    if ($branch !== $default_branch && !is_major_branch($branch)) {
      continue;
    }

    if (git_output(['merge-base', '--is-ancestor', $commit, 'refs/remotes/origin/' . $branch]) !== NULL) {
      PASS('Tag %s is a version on branch %s.', $tag, $branch);

      return $tag;
    }
  }

  fail_annotated(sprintf("Tag '%s' is not on the default branch '%s' or a major branch, such as 1.x, so it is not deployed.", $tag, $default_branch));

  // @codeCoverageIgnoreStart
  return $tag;
  // @codeCoverageIgnoreEnd
}

/**
 * Check whether a string holds a whole number of 1 or more.
 *
 * @param string $value
 *   The value to check.
 *
 * @return bool
 *   TRUE when the value is made of digits only and is 1 or more.
 */
function is_positive_integer(string $value): bool {
  return ctype_digit($value) && (int) $value >= 1;
}

/**
 * Validate that a value is a TCP port in the range 1-65535.
 *
 * Calls FAIL() with a descriptive message if validation fails.
 *
 * @param string $value
 *   The value to validate.
 * @param string $source
 *   Source name used in the error message (e.g. 'WEBSERVER_PORT').
 */
function validate_port_or_fail(string $value, string $source): void {
  if (!is_positive_integer($value) || (int) $value > 65535) {
    FAIL('Invalid %s "%s". Expected integer in range 1-65535.', $source, $value);
  }
}

/**
 * Validate that a value is a whole number of seconds, 1 or more.
 *
 * Calls FAIL() with a descriptive message if validation fails.
 *
 * @param string $value
 *   The value to validate.
 * @param string $source
 *   Source name used in the error message (e.g. 'WEBSERVER_WAIT_TIMEOUT').
 *
 * @return int
 *   The number of seconds.
 */
function validate_timeout_or_fail(string $value, string $source): int {
  if (!is_positive_integer($value)) {
    FAIL('Invalid %s "%s". Expected a whole number of seconds, 1 or more.', $source, $value);
  }

  return (int) $value;
}

// -----------------------------------------------------------------------------
// Environment variables and '.env'.
// -----------------------------------------------------------------------------

/**
 * Get environment variable with fallback and default value.
 */
function getenv_default(mixed ...$vars): string {
  if (count($vars) < 2) {
    throw new \InvalidArgumentException('getenv_default() requires at least 2 arguments: one or more variable names and a default value');
  }

  $default = array_pop($vars);

  foreach ($vars as $var) {
    $value = is_string($var) ? getenv($var) : $default;

    if ($value !== FALSE && is_string($value) && $value !== '') {
      return $value;
    }
  }

  return is_string($default) ? $default : '';
}

/**
 * Get required environment variable with fallback support.
 */
function getenv_or_fail(mixed ...$vars): string {
  if (count($vars) < 1) {
    throw new \InvalidArgumentException('getenv_or_fail() requires at least 1 argument');
  }

  $vars[] = '';

  $value = getenv_default(...$vars);

  if ($value !== '') {
    return $value;
  }

  FAIL('Missing required value for %s.', implode(', ', array_filter(array_map(static fn(mixed $v): string => is_string($v) ? $v : '', $vars))));

  // @codeCoverageIgnoreStart
  return '';
  // @codeCoverageIgnoreEnd
}

/**
 * Check if debug mode is enabled.
 *
 * @return bool
 *   TRUE when DEBUG is '1' in the environment or '.env'.
 */
function is_debug(): bool {
  return resolve_env_value('DEBUG', '')['value'] === '1';
}

/**
 * Read variables from a dotenv-style file into an associative array.
 *
 * Parses lines of the form KEY=VALUE. Lines that are blank or start with
 * '#' (after optional whitespace) are ignored. Surrounding single or double
 * quotes around the value are stripped. Keys and values are trimmed.
 *
 * @param string $dotenv_file
 *   Path to the dotenv file.
 *
 * @return array<string, string>
 *   Associative array of key-value pairs. Empty if the file is missing or
 *   unreadable, or contains no parseable lines.
 */
function dotenv_read(string $dotenv_file = '.env'): array {
  $vars = [];

  foreach (split_lines(file_read($dotenv_file)) as $line) {
    $trimmed = trim($line);

    if ($trimmed === '') {
      continue;
    }

    if (str_starts_with($trimmed, '#')) {
      continue;
    }

    if (!str_contains($trimmed, '=')) {
      continue;
    }

    [$key, $value] = explode('=', $trimmed, 2);
    $key = trim($key);
    $value = trim($value);

    if ($key === '') {
      continue;
    }

    if (strlen($value) >= 2) {
      $first = $value[0];
      $last = $value[strlen($value) - 1];

      if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
        $value = substr($value, 1, -1);
      }
    }

    $vars[$key] = $value;
  }

  return $vars;
}

/**
 * Set or update a variable in a dotenv-style file.
 *
 * If the key already exists in the file, its line is rewritten in place,
 * preserving the order of other lines and any comments or blank lines.
 * If the key does not exist, the assignment is appended to the end of the
 * file. The file is created with the single assignment if it does not exist.
 *
 * @param string $key
 *   Variable name to write.
 * @param string $value
 *   Variable value to write. Not quoted.
 * @param string $dotenv_file
 *   Path to the dotenv file.
 */
function dotenv_write_var(string $key, string $value, string $dotenv_file = '.env'): void {
  $assignment = sprintf('%s=%s', $key, $value);

  if (!is_file($dotenv_file)) {
    file_write_or_fail($dotenv_file, $assignment . "\n");

    return;
  }

  $content = file_read_or_fail($dotenv_file);
  $lines = split_lines($content);
  $trailing_newline = $content !== '' && (str_ends_with($content, "\n") || str_ends_with($content, "\r"));

  if ($trailing_newline && end($lines) === '') {
    array_pop($lines);
  }

  // Replace the LAST matching assignment so dotenv_read()'s
  // last-assignment-wins semantics agree with what is written.
  $replace_index = NULL;

  foreach ($lines as $i => $line) {
    $trimmed = trim($line);

    if ($trimmed === '') {
      continue;
    }

    if (str_starts_with($trimmed, '#')) {
      continue;
    }

    if (!str_contains($trimmed, '=')) {
      continue;
    }

    [$existing_key] = explode('=', $trimmed, 2);

    if (trim($existing_key) === $key) {
      $replace_index = $i;
    }
  }

  if ($replace_index === NULL) {
    $lines[] = $assignment;
  }
  else {
    $lines[$replace_index] = $assignment;
  }

  file_write_or_fail($dotenv_file, implode("\n", $lines) . "\n");
}

/**
 * Remove a variable from a dotenv-style file.
 *
 * Every assignment of the key is removed, so dotenv_read() no longer returns
 * it. Comments, blank lines and other variables keep their order. A missing
 * file, or one that does not assign the key, is left untouched.
 *
 * @param string $key
 *   Variable name to remove.
 * @param string $dotenv_file
 *   Path to the dotenv file.
 */
function dotenv_unset_var(string $key, string $dotenv_file = '.env'): void {
  $lines = split_lines(file_read($dotenv_file));
  $kept = preg_grep('/^\s*' . preg_quote($key, '/') . '\s*=/', $lines, PREG_GREP_INVERT) ?: [];

  if (count($kept) === count($lines)) {
    return;
  }

  file_write_or_fail($dotenv_file, implode("\n", $kept));
}

/**
 * Resolve an environment value from env, then dotenv, then default.
 *
 * Mirrors the precedence chain used by the start, stop, provision, and
 * info scripts: shell environment first, then a matching key in the
 * dotenv file, then the supplied default. Returns the resolved value
 * together with a source label identifying which leg of the chain
 * produced it.
 *
 * An environment value that equals the dotenv value is labeled with the file
 * path, since the environment can hold values loaded from that file.
 *
 * @param string $name
 *   Variable name to resolve.
 * @param string $default
 *   Value to return when neither env nor the dotenv file provides a
 *   non-empty value. May be an empty string when callers want to
 *   detect that case and apply their own fallback (for example,
 *   resolve_port_value() when auto-discovery is requested).
 * @param string $dotenv_file
 *   Path to the dotenv file to consult.
 *
 * @return array{value: string, source: string}
 *   Resolved value together with a source label: 'env' when the value
 *   came from the shell environment, the dotenv file path when the value
 *   came from that file, or 'default' when neither produced a value.
 */
function resolve_env_value(string $name, string $default, string $dotenv_file = '.env'): array {
  $env = getenv($name);
  $dotenv_value = dotenv_read($dotenv_file)[$name] ?? '';

  if ($env !== FALSE && $env !== '') {
    return ['value' => $env, 'source' => $env === $dotenv_value ? $dotenv_file : 'env'];
  }

  if ($dotenv_value !== '') {
    return ['value' => $dotenv_value, 'source' => $dotenv_file];
  }

  return ['value' => $default, 'source' => 'default'];
}

/**
 * Resolve an on/off flag from env, then dotenv.
 *
 * An empty value and '0', 'false', 'no' and 'off', in any letter case and
 * with surrounding whitespace, are off. Any other value is on.
 *
 * @param string $name
 *   Variable name to resolve.
 * @param string $dotenv_file
 *   Path to the dotenv file to consult.
 *
 * @return bool
 *   TRUE when the flag is on.
 */
function resolve_env_flag(string $name, string $dotenv_file = '.env'): bool {
  $value = strtolower(trim(resolve_env_value($name, '', $dotenv_file)['value']));

  return !in_array($value, ['', '0', 'false', 'no', 'off'], TRUE);
}

// -----------------------------------------------------------------------------
// Files and directories.
// -----------------------------------------------------------------------------

/**
 * Read a file that may be missing.
 *
 * @param string $file
 *   The file path.
 *
 * @return string
 *   The content, or an empty string when the file is missing or unreadable.
 *   An unreadable file also raises PHP's warning.
 */
function file_read(string $file): string {
  if (!is_file($file)) {
    return '';
  }

  $content = file_get_contents($file);

  return $content === FALSE ? '' : $content;
}

/**
 * Read a file, failing when it is missing or unreadable.
 *
 * @param string $file
 *   The file path.
 *
 * @return string
 *   The content.
 */
function file_read_or_fail(string $file): string {
  $content = is_file($file) ? file_get_contents($file) : FALSE;

  if ($content === FALSE) {
    FAIL('Unable to read %s.', $file);

    // @codeCoverageIgnoreStart
    return '';
    // @codeCoverageIgnoreEnd
  }

  return $content;
}

/**
 * Write a file, failing when it cannot be written.
 *
 * @param string $file
 *   The file path.
 * @param string $content
 *   The content to write.
 * @param int $flags
 *   The flags of file_put_contents(), such as FILE_APPEND.
 */
function file_write_or_fail(string $file, string $content, int $flags = 0): void {
  if (file_put_contents($file, $content, $flags) === FALSE) {
    FAIL('Unable to write %s.', $file);
  }
}

/**
 * Read a JSON file into an array.
 *
 * @param string $file
 *   The path to the JSON file.
 *
 * @return array<mixed>
 *   The decoded array, or an empty array when the file is missing or
 *   unreadable, or does not hold a JSON object or array.
 */
function json_file(string $file): array {
  $decoded = json_decode(file_read($file), TRUE);

  return is_array($decoded) ? $decoded : [];
}

/**
 * Write an array to a JSON file, failing when the file cannot be written.
 *
 * The JSON is pretty-printed with unescaped slashes and ends with a newline.
 *
 * @param string $file
 *   The path to the JSON file.
 * @param array<mixed> $data
 *   The data to encode.
 */
function json_file_write(string $file, array $data): void {
  file_write_or_fail($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
}

/**
 * Replace content in a file using a regular expression.
 *
 * Fails when the file cannot be read or written, or the pattern is invalid.
 *
 * @return string
 *   The file content after replacement.
 */
function replace_in_file(string $file, string $pattern, string $replacement): string {
  $content = file_read_or_fail($file);
  $replaced = preg_replace($pattern, $replacement, $content);

  if ($replaced === NULL) {
    FAIL('Regex replacement failed in file %s with pattern %s.', $file, $pattern);

    // @codeCoverageIgnoreStart
    return $content;
    // @codeCoverageIgnoreEnd
  }

  file_write_or_fail($file, $replaced);

  return $replaced;
}

/**
 * Copy a file, failing when it cannot be copied.
 *
 * @param string $source
 *   The file to copy.
 * @param string $destination
 *   The path of the copy.
 */
function copy_or_fail(string $source, string $destination): void {
  if (!copy($source, $destination)) {
    FAIL('Unable to copy %s to %s.', $source, $destination);
  }
}

/**
 * Create a symlink, failing when it cannot be created.
 *
 * @param string $target
 *   The path that the symlink points to.
 * @param string $link
 *   The path of the symlink.
 */
function symlink_or_fail(string $target, string $link): void {
  if (!symlink($target, $link)) {
    FAIL('Unable to create symlink %s to %s.', $link, $target);
  }
}

/**
 * Create a directory, failing when it cannot be created.
 *
 * A directory that already exists, or that another process creates
 * concurrently, counts as created.
 *
 * @param string $dir
 *   The directory path.
 * @param int $mode
 *   The permissions of each directory created, before the umask applies. A
 *   directory that already exists keeps its permissions.
 */
function mkdir_or_fail(string $dir, int $mode = 0755): void {
  if (!@mkdir($dir, $mode, TRUE) && !is_dir($dir)) {
    FAIL('Unable to create directory %s.', $dir);
  }
}

/**
 * Recursively copy a directory.
 *
 * Fails when a directory or a file cannot be copied.
 */
function copy_dir(string $src, string $dst): void {
  mkdir_or_fail($dst);

  $iterator = new \RecursiveIteratorIterator(
    new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
    \RecursiveIteratorIterator::SELF_FIRST
  );

  /** @var \RecursiveDirectoryIterator $item */
  foreach ($iterator as $item) {
    $target = $dst . '/' . $iterator->getSubPathname();

    if ($item->isDir()) {
      mkdir_or_fail($target);
    }
    else {
      copy_or_fail($item->getPathname(), $target);
    }
  }
}

/**
 * Check whether a path is a symlink, or a directory junction on Windows.
 *
 * Composer links a path repository with a junction on Windows, and PHP
 * reports a junction as a directory rather than a link. The real path of a
 * junction is its target, while a directory resolves to itself.
 *
 * @param string $path
 *   The path.
 *
 * @return bool
 *   TRUE for a link, whether its target exists or not.
 */
function is_link_path(string $path): bool {
  return is_link($path) || (is_windows() && is_dir($path) && realpath($path) !== realpath(dirname($path)) . DIRECTORY_SEPARATOR . basename($path));
}

/**
 * Remove a link without following it.
 *
 * Windows removes a link to a directory with rmdir(), and any other link
 * with unlink().
 *
 * @param string $path
 *   The path of the link.
 *
 * @return bool
 *   TRUE when the link was removed.
 */
function remove_link(string $path): bool {
  return is_windows() && is_dir($path) ? @rmdir($path) : @unlink($path);
}

/**
 * Recursively remove a directory.
 *
 * A link inside the directory is removed without following it, so the files
 * of its target stay.
 *
 * @return bool
 *   TRUE when the directory was removed or did not exist.
 */
function remove_dir(string $dir): bool {
  if (!is_dir($dir)) {
    return TRUE;
  }

  foreach (scandir($dir) ?: [] as $name) {
    if ($name === '.' || $name === '..') {
      continue;
    }

    $path = $dir . '/' . $name;

    if (is_link_path($path)) {
      remove_link($path);
    }
    elseif (is_dir($path)) {
      remove_dir($path);
    }
    else {
      @unlink($path);
    }
  }

  return @rmdir($dir);
}

/**
 * Check whether a directory holds no entries.
 *
 * @param string $dir
 *   The directory.
 *
 * @return bool
 *   TRUE for a directory without entries, FALSE for one with entries or for a
 *   path that is not a readable directory.
 */
function dir_is_empty(string $dir): bool {
  if (!is_dir($dir)) {
    return FALSE;
  }

  $entries = @scandir($dir);

  return is_array($entries) && array_diff($entries, ['.', '..']) === [];
}

/**
 * Recursively chmod a directory.
 */
function chmod_recursive(string $dir, int $mode): void {
  if (!is_dir($dir)) {
    return;
  }

  $iterator = new \RecursiveIteratorIterator(
    new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
    \RecursiveIteratorIterator::SELF_FIRST
  );

  /** @var \SplFileInfo $item */
  foreach ($iterator as $item) {
    if (!is_link($item->getPathname())) {
      @chmod($item->getPathname(), $mode);
    }
  }

  @chmod($dir, $mode);
}

const LOGS_DIR = '.logs';

// -----------------------------------------------------------------------------
// Commands and processes.
// -----------------------------------------------------------------------------

/**
 * Check whether the tooling runs on Windows.
 *
 * PHP runs shell commands through 'cmd.exe' on Windows, so a command that
 * relies on POSIX shell syntax needs a Windows form there.
 *
 * @return bool
 *   TRUE on Windows.
 */
function is_windows(): bool {
  return str_starts_with(php_uname('s'), 'Windows');
}

/**
 * Get the path of the null device.
 *
 * @return string
 *   'NUL' on Windows, '/dev/null' elsewhere.
 */
function null_device(): string {
  return is_windows() ? 'NUL' : '/dev/null';
}

/**
 * Get the path to a command, or FALSE if the command does not exist.
 *
 * 'where' prints every match on Windows, so the first one is returned.
 */
function command_path(string $command): string|false {
  if (!preg_match('/^[A-Za-z0-9_\-]+(?: [A-Za-z0-9_\-]+)*$/', $command)) {
    return FALSE;
  }

  exec(sprintf(is_windows() ? 'where %s 2>NUL' : 'command -v %s 2>/dev/null', $command), $output, $exit_code);

  return $exit_code === 0 && !empty($output[0]) ? trim($output[0]) : FALSE;
}

/**
 * Get the form of a relative executable path that the shell runs.
 *
 * 'cmd.exe' reads a '/' in a command name as the start of a switch, so the
 * path takes backslashes on Windows. It then finds the '.bat' proxy that
 * Composer writes next to each binary.
 *
 * @param string $path
 *   The path, with '/' separators.
 *
 * @return string
 *   The path to put in a command.
 */
function shell_path(string $path): string {
  return is_windows() ? str_replace('/', '\\', $path) : $path;
}

/**
 * Require a command to be available, or fail.
 */
function command_exists_or_fail(string $command): void {
  if (command_path($command) === FALSE) {
    FAIL("Command '%s' is not available.", $command);
  }
}

/**
 * Run a command and capture its output, killing it after a time limit.
 *
 * The command runs without a shell. Its standard input reads from the null
 * device and its standard error is discarded.
 *
 * @param list<string> $command
 *   The executable followed by its arguments.
 * @param int $timeout
 *   Seconds to wait for the command to exit.
 *
 * @return string|null
 *   The standard output, or NULL when the command was still running at the
 *   time limit. A command that cannot be started returns an empty string.
 */
function command_output(array $command, int $timeout): ?string {
  $pipes = [];
  $null = null_device();
  // A pipe read on Windows blocks until the command closes its output, even
  // in non-blocking mode, so the output goes to a file there.
  $output_file = is_windows() ? LOGS_DIR . '/command-output-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.txt' : NULL;

  if ($output_file !== NULL && !is_dir(LOGS_DIR)) {
    mkdir(LOGS_DIR, 0755, TRUE);
  }

  $stdout = $output_file === NULL ? ['pipe', 'w'] : ['file', $output_file, 'w'];
  $process = @proc_open($command, [0 => ['file', $null, 'r'], 1 => $stdout, 2 => ['file', $null, 'w']], $pipes);
  $output = '';

  if (is_resource($process)) {
    $output = command_output_wait($process, $pipes, $timeout);
  }

  if ($output_file !== NULL) {
    $output = $output === NULL ? NULL : (string) @file_get_contents($output_file);
    // A killed command can leave a child process that holds the file open.
    @unlink($output_file);
  }

  return $output;
}

/**
 * Wait for a started command to exit and read the output pipe it writes to.
 *
 * @param resource $process
 *   The process that proc_open() started.
 * @param array<int, resource> $pipes
 *   The pipes of the process. Index 1 is the standard output, when it is a
 *   pipe rather than a file.
 * @param int $timeout
 *   Seconds to wait for the command to exit.
 *
 * @return string|null
 *   The output read from the pipe, or NULL when the command was still running
 *   at the time limit and was killed.
 */
function command_output_wait($process, array $pipes, int $timeout): ?string {
  $pipe = $pipes[1] ?? NULL;

  // A blocking read waits until the command closes its output, so a hung
  // command would block the loop past the time limit.
  if ($pipe !== NULL) {
    stream_set_blocking($pipe, FALSE);
  }

  $output = '';

  for ($i = 0; $i < $timeout * 10 && proc_get_status($process)['running']; $i++) {
    $output .= $pipe === NULL ? '' : (string) stream_get_contents($pipe);
    usleep(100000);
  }

  $timed_out = proc_get_status($process)['running'];

  if ($timed_out && is_windows()) {
    // proc_terminate() ends only the started process, and a child it started
    // keeps the output file open.
    exec(sprintf('taskkill /F /T /PID %d >NUL 2>&1', proc_get_status($process)['pid']));
  }
  elseif ($timed_out) {
    // A command can ignore SIGTERM, and proc_close() waits for it to exit, so
    // send SIGKILL. The SIGKILL constant needs the pcntl extension.
    proc_terminate($process, 9);
  }

  // Output written after the last read in the loop is still in the pipe.
  if ($pipe !== NULL) {
    $output .= (string) stream_get_contents($pipe);
    fclose($pipe);
  }

  proc_close($process);

  return $timed_out ? NULL : $output;
}

/**
 * Run a command and capture its combined stdout and stderr.
 *
 * The command is wrapped in a brace group so both streams are captured
 * together and the exit status is preserved, even for compound commands.
 * 'cmd.exe' has no brace group, so on Windows the command is wrapped in
 * parentheses instead.
 *
 * @param string $command
 *   The command to run.
 * @param int|null &$exit_code
 *   Populated with the command's exit code.
 *
 * @param-out int $exit_code
 *
 * @return string
 *   The captured combined output.
 */
function passthru_capture(string $command, ?int &$exit_code = NULL): string {
  ob_start();
  passthru(is_windows() ? '(' . $command . ') 2>&1' : '{ ' . $command . '; } 2>&1', $exit_code);

  return ob_get_clean() ?: '';
}

/**
 * Run a command via passthru, failing if exit code is non-zero.
 *
 * Command output is suppressed during a normal run and surfaced only when the
 * command fails; set DEBUG=1 to stream it live instead.
 */
function passthru_or_fail(string $command, string $format = '', string|int|float ...$args): void {
  $exit_code = 0;

  if (is_debug()) {
    passthru($command, $exit_code);
  }
  else {
    $output = passthru_capture($command, $exit_code);

    // Surface the captured output only on failure so the error stays
    // diagnosable while a successful run remains quiet.
    if ($exit_code !== 0) {
      echo $output;
    }
  }

  if ($exit_code !== 0) {
    // Surface the failure message without exiting here so the quit() below
    // always preserves the command's real exit code, whether or not a
    // message was supplied.
    if ($format !== '') {
      FAIL_NO_EXIT($format, ...$args);
    }

    quit($exit_code);
  }
}

/**
 * Run a command via passthru, always showing output, failing on non-zero exit.
 *
 * The counterpart to passthru_or_fail(): here the command's output is always
 * streamed to the terminal rather than suppressed, for commands whose output
 * is meaningful in its own right rather than dependency-tool noise.
 */
function passthru_verbose_or_fail(string $command, string $format = '', string|int|float ...$args): void {
  $exit_code = 0;
  passthru($command, $exit_code);

  if ($exit_code !== 0) {
    // Surface the failure message without exiting here so the quit() below
    // always preserves the command's real exit code, whether or not a
    // message was supplied.
    if ($format !== '') {
      FAIL_NO_EXIT($format, ...$args);
    }

    quit($exit_code);
  }
}

/**
 * Run custom shell scripts from a directory matching a filename prefix.
 *
 * Scripts are matched as "<dir>/<prefix>*.sh", sorted lexicographically,
 * and executed in order. Each script runs with the current working
 * directory as the parent process's CWD and inherits the parent's
 * environment. A non-zero exit from any script aborts the parent.
 *
 * The directory and any matching scripts are optional: a missing
 * directory or an empty match set returns silently. This is the extension
 * point behind the assemble, provision, start and stop hooks.
 *
 * 'cmd.exe' cannot run a '.sh' file, so on Windows each script runs through
 * the 'bash' on PATH, such as the one Git for Windows installs.
 *
 * @param string $dir
 *   Directory to scan, relative to the current working directory.
 * @param string $prefix
 *   Filename prefix to match (e.g. "assemble-" or "provision-").
 */
function run_custom_scripts(string $dir, string $prefix): void {
  if (!is_dir($dir)) {
    return;
  }

  $files = glob($dir . '/' . $prefix . '*.sh') ?: [];

  if ($files === []) {
    return;
  }

  sort($files);

  foreach ($files as $file) {
    if (!is_file($file)) {
      continue;
    }

    TASK("Running custom script '%s'.", $file);
    // Show the hook's output - these scripts are the project's own and their
    // output is intentional, unlike the suppressed dependency-tool commands.
    passthru_verbose_or_fail((is_windows() ? 'bash ' : '') . escapeshellarg($file), "Custom script '%s' failed.", $file);
    PASS("Completed custom script '%s'.", $file);
  }
}

/**
 * Start a command that keeps running after the tooling command exits.
 *
 * Windows has no 'nohup', and ends the processes of a job object when the
 * job closes, such as when the shell that runs a command wrapper exits. So
 * on Windows the command starts through the Windows Management
 * Instrumentation (WMI), which creates it outside any job, in the current
 * directory and with the environment of the user rather than this process.
 *
 * A command that fails to start leaves its port closed, which the caller
 * reports.
 *
 * @param string $command
 *   The command, with its arguments escaped. On Windows, the executable is
 *   an absolute path, since PATH comes from the user's environment.
 * @param string $log
 *   The file that receives the output of the command.
 */
function run_in_background(string $command, string $log): void {
  if (!is_windows()) {
    passthru(sprintf('nohup %s >%s 2>&1 &', $command, escapeshellarg($log)));

    return;
  }

  windows_process_create($command, $log);
}

/**
 * Start a command on Windows through the Windows Management Instrumentation.
 *
 * The command runs in 'cmd.exe', which redirects its output to the log, so
 * the process ID is that of 'cmd.exe' and its command line holds the command.
 *
 * @param string $command
 *   The command, with its arguments escaped and an absolute executable path.
 * @param string $log
 *   The file that receives the output of the command.
 *
 * @return int
 *   The ID of the started process, or 0 when it did not start.
 */
function windows_process_create(string $command, string $log): int {
  $command_line = sprintf('cmd.exe /c "%s >%s 2>&1"', $command, escapeshellarg($log));
  $script = sprintf('$process = Invoke-CimMethod -ClassName Win32_Process -MethodName Create -Arguments @{CommandLine = \'%s\'; CurrentDirectory = \'%s\'}; if ($process.ReturnValue -eq 0) { $process.ProcessId }', str_replace("'", "''", $command_line), str_replace("'", "''", (string) getcwd()));

  // An encoded script reaches PowerShell without another layer of quoting.
  $pid = trim((string) shell_exec('powershell -NoProfile -NonInteractive -EncodedCommand ' . base64_encode((string) iconv('UTF-8', 'UTF-16LE', $script)) . ' 2>NUL'));

  return is_positive_integer($pid) ? (int) $pid : 0;
}

/**
 * Get the command line of a process.
 *
 * Windows has no 'ps', so the command line is read from the process list of
 * the Windows Management Instrumentation (WMI) there.
 *
 * @param int $pid
 *   The process ID.
 *
 * @return string
 *   The command line, or an empty string when no such process runs.
 */
function process_command(int $pid): string {
  if (is_windows()) {
    return trim((string) shell_exec(sprintf('powershell -NoProfile -NonInteractive -Command "(Get-CimInstance Win32_Process -Filter \'ProcessId=%d\').CommandLine" 2>NUL', $pid)));
  }

  return trim((string) shell_exec(sprintf('ps -p %d -o command= 2>/dev/null', $pid)));
}

/**
 * Check whether a process is running.
 *
 * Windows has no 'kill -0', so the process is looked up in the process list
 * there.
 *
 * @param int $pid
 *   The process ID.
 *
 * @return bool
 *   TRUE while a process with the ID runs.
 */
function process_running(int $pid): bool {
  if (is_windows()) {
    return process_command($pid) !== '';
  }

  $exit_code = 0;
  passthru(sprintf('kill -0 %d >/dev/null 2>&1', $pid), $exit_code);

  return $exit_code === 0;
}

/**
 * Get the working directory of a process.
 *
 * Windows exposes no working directory of another process, so it is never
 * read there.
 *
 * @param int $pid
 *   The process ID.
 *
 * @return string
 *   The absolute path, or an empty string when it cannot be read.
 */
function process_cwd(int $pid): string {
  if (is_windows()) {
    return '';
  }

  $output = (string) shell_exec(sprintf('lsof -a -p %d -d cwd -Fn 2>/dev/null', $pid));

  if (preg_match('/^n(.+)$/m', $output, $matches) === 1) {
    return $matches[1];
  }

  // Linux links the directory in '/proc', which needs no 'lsof'.
  return @readlink('/proc/' . $pid . '/cwd') ?: '';
}

/**
 * Kill processes with SIGKILL, or with 'taskkill /F' on Windows.
 *
 * Process IDs below 1 are ignored, because 'kill' signals a whole process
 * group for 0 and negative IDs.
 *
 * @param array<int, int> $pids
 *   The process IDs.
 */
function kill_processes(array $pids): void {
  $pids = array_filter($pids, static fn(int $pid): bool => $pid > 0);

  if ($pids === []) {
    return;
  }

  if (is_windows()) {
    passthru(sprintf('taskkill /F /PID %s >NUL 2>&1', implode(' /PID ', $pids)));

    return;
  }

  passthru(sprintf('kill -9 %s 2>/dev/null', implode(' ', $pids)));
}

// -----------------------------------------------------------------------------
// Ports.
// -----------------------------------------------------------------------------

/**
 * Find a free TCP port by scanning a range of ports.
 *
 * Each port is probed by attempting a client connect to localhost. A
 * connection that succeeds means some server is already listening on
 * that port (on either IPv4 or IPv6, whichever the resolver picks).
 * A connection that is refused means the port is free. This works on
 * environments without IPv6 (e.g. Docker-based CI) where a server-side
 * bind probe to [::1] would always fail. Calls FAIL() if no free port
 * is found within $max_attempts.
 *
 * @param int $start
 *   Port number to start scanning from.
 * @param int $max_attempts
 *   Maximum number of ports to try.
 *
 * @return int
 *   The first free port found.
 */
function find_free_port(int $start = 8000, int $max_attempts = 100): int {
  if ($start < 1 || $start > 65535) {
    FAIL('Start port must be between 1 and 65535, got %d.', $start);
  }

  if ($max_attempts < 1) {
    FAIL('Max attempts must be a positive integer, got %d.', $max_attempts);
  }

  for ($port = $start; $port < $start + $max_attempts; $port++) {
    $fp = @stream_socket_client(sprintf('tcp://localhost:%d', $port), $errno, $errstr, 0.2);

    if ($fp === FALSE) {
      return $port;
    }

    fclose($fp);
  }

  FAIL('Unable to find a free port in range %d-%d.', $start, $start + $max_attempts - 1);

  // @codeCoverageIgnoreStart
  return $start;
  // @codeCoverageIgnoreEnd
}

/**
 * Resolve a port variable, auto-discovering and persisting one when unset.
 *
 * Shared by resolve_webserver() and resolve_webdriver_port(): both resolve
 * a named port variable via the env -> dotenv -> default chain, and, when
 * auto-discovery is requested and neither source supplies a value,
 * allocate a free port starting from $scan_start and persist it back to
 * the dotenv file so repeat runs reuse the same port.
 *
 * @param string $name
 *   Variable name to resolve (e.g. 'WEBSERVER_PORT').
 * @param string $default
 *   Value to use when auto-discovery is disabled and neither env nor the
 *   dotenv file supplies one.
 * @param bool $auto_discover
 *   When TRUE and the port resolves from neither env nor dotenv, discover
 *   a free port via find_free_port() and persist it via
 *   dotenv_write_var(). The reported source then becomes the dotenv file
 *   path because that is where the value now lives.
 * @param int $scan_start
 *   Port number to start the free-port scan from when auto-discovery
 *   kicks in.
 * @param string $dotenv_file
 *   Path to the dotenv file to read and (optionally) write.
 *
 * @return array{value: string, source: string}
 *   Resolved port and source, in the same shape as resolve_env_value(),
 *   with source updated to the dotenv file path when auto-discovery
 *   persisted a value.
 */
function resolve_port_value(string $name, string $default, bool $auto_discover, int $scan_start, string $dotenv_file = '.env'): array {
  $default_port = $auto_discover ? '' : $default;
  ['value' => $port, 'source' => $port_source] = resolve_env_value($name, $default_port, $dotenv_file);

  if ($auto_discover && $port_source === 'default') {
    $port = (string) find_free_port($scan_start);
    dotenv_write_var($name, $port, $dotenv_file);
    $port_source = $dotenv_file;
  }

  return ['value' => $port, 'source' => $port_source];
}

/**
 * Get the host that a client connects to for a server bound to a host.
 *
 * A server bound to a wildcard address listens on the loopback address too,
 * and Windows refuses a connection to the wildcard address itself.
 *
 * @param string $host
 *   The host the server binds to.
 *
 * @return string
 *   The loopback address for a wildcard address, or the host as given.
 */
function client_host(string $host): string {
  return match ($host) {
    '0.0.0.0' => '127.0.0.1',
    '::', '[::]' => '[::1]',
    default => $host,
  };
}

/**
 * Wait for a TCP port to accept connections.
 *
 * Each probe follows a 100-millisecond pause, the first one included. The
 * pause and the connection attempt are both capped at the time left, so the
 * wait ends at the timeout even when the host drops connection attempts.
 *
 * @param string $host
 *   The host to connect to.
 * @param string $port
 *   The TCP port.
 * @param int $timeout
 *   The number of seconds to wait. A value below 1 allows 1 probe, with no
 *   pause and no time to connect.
 *
 * @return bool
 *   TRUE once the port accepts a connection, FALSE when no probe connects.
 */
function wait_for_port(string $host, string $port, int $timeout): bool {
  $interval = 0.1;
  // cspell:ignore hrtime
  // hrtime() is monotonic, so a change of the system time cannot move the
  // deadline.
  $deadline = hrtime(TRUE) / 1e9 + $timeout;
  $time_left = static fn(): float => max(0.0, $deadline - hrtime(TRUE) / 1e9);

  do {
    usleep((int) round(min($interval, $time_left()) * 1e6));

    $fp = @fsockopen($host, (int) $port, $errno, $errstr, min($interval, $time_left()));

    if ($fp !== FALSE) {
      fclose($fp);

      return TRUE;
    }
  } while ($time_left() > 0);

  return FALSE;
}

/**
 * Build the command that prints the IDs of the processes listening on a port.
 *
 * Only a listening TCP socket matches, so a process that holds a client
 * connection to the port, such as a browser, is left out.
 *
 * @param int|string $port
 *   The TCP port.
 *
 * @return string
 *   The 'lsof' command. It discards its own errors.
 */
function port_listener_pids_command(int|string $port): string {
  return sprintf('lsof -ti tcp:%s -sTCP:LISTEN 2>/dev/null', escapeshellarg((string) $port));
}

/**
 * Get the IDs of the processes listening on a TCP port.
 *
 * Windows has no 'lsof', so the IDs come from the listening sockets that
 * 'netstat -ano' prints there.
 *
 * @param string $port
 *   The TCP port.
 *
 * @return array<int, int>
 *   The process IDs, each once.
 */
function port_listener_pids(string $port): array {
  $pids = [];

  if (is_windows()) {
    foreach (split_lines((string) shell_exec('netstat -ano 2>NUL')) as $line) {
      $columns = preg_split('/\s+/', trim($line), -1, PREG_SPLIT_NO_EMPTY) ?: [];

      if (count($columns) === 5 && $columns[0] === 'TCP' && $columns[3] === 'LISTENING' && str_ends_with($columns[1], ':' . $port)) {
        $pids[] = $columns[4];
      }
    }
  }
  else {
    $pids = preg_split('/\s+/', trim((string) shell_exec(port_listener_pids_command($port))), -1, PREG_SPLIT_NO_EMPTY) ?: [];
  }

  $pids = array_filter($pids, is_positive_integer(...));

  return array_values(array_unique(array_map(intval(...), $pids)));
}

/**
 * List the sockets that listen on a TCP port.
 *
 * Linux lists every TCP socket in '/proc/net/tcp' and '/proc/net/tcp6'. A host
 * without these files reports no socket.
 *
 * @param string $port
 *   The TCP port.
 *
 * @return array<int, array{uid: string, inode: string}>
 *   The ID of the user that owns each socket, and the inode of the socket.
 */
function port_sockets(string $port): array {
  $local_port = sprintf(':%04X', (int) $port);
  $sockets = [];

  foreach (['/proc/net/tcp', '/proc/net/tcp6'] as $file) {
    foreach (split_lines(file_read($file)) as $line) {
      // Columns: slot, local address, remote address, state ('0A' is
      // LISTEN), queues, timer, retransmits, user ID, timeout and inode.
      $columns = preg_split('/\s+/', trim($line), -1, PREG_SPLIT_NO_EMPTY) ?: [];

      if (count($columns) > 9 && str_ends_with($columns[1], $local_port) && $columns[3] === '0A') {
        $sockets[] = ['uid' => $columns[7], 'inode' => $columns[9]];
      }
    }
  }

  return $sockets;
}

/**
 * Get the command lines of the processes that listen on a port from '/proc'.
 *
 * Linux links each open socket of a process as 'socket:[<inode>]' in
 * '/proc/<pid>/fd'. The links of another user's process cannot be read, so
 * that process is left out.
 *
 * @param string $port
 *   The TCP port.
 *
 * @return array<int, string>
 *   The command lines, keyed by process ID.
 */
function port_socket_commands(string $port): array {
  $targets = array_map(static fn(array $socket): string => 'socket:[' . $socket['inode'] . ']', port_sockets($port));
  $commands = [];

  if ($targets === []) {
    return $commands;
  }

  foreach (glob('/proc/[0-9]*/fd/*') ?: [] as $link) {
    // A process can exit between the listing and the read.
    if (in_array(@readlink($link), $targets, TRUE)) {
      $pid = (int) explode('/', $link)[2];
      $commands[$pid] = trim(str_replace("\0", ' ', file_read('/proc/' . $pid . '/cmdline')));
    }
  }

  return $commands;
}

/**
 * Check whether a socket of the current user listens on the port.
 *
 * A host without the posix extension, or without the socket table of Linux,
 * reports no socket.
 *
 * @param string $port
 *   The TCP port.
 *
 * @return bool
 *   TRUE when a listening socket on the port belongs to the current user.
 */
function port_listened_by_current_user(string $port): bool {
  if (!function_exists('posix_geteuid')) {
    return FALSE;
  }

  return in_array((string) posix_geteuid(), array_column(port_sockets($port), 'uid'), TRUE);
}

/**
 * List the processes listening on a port, split by owner.
 *
 * @param string $port
 *   The TCP port.
 * @param callable(int, string): bool $owns
 *   Receives the ID and the command line of a process, which is empty when it
 *   cannot be read, and returns TRUE for a process the caller owns.
 *
 * @return array{own: array<int, string>, other: array<int, string>}
 *   The command line of each listening process, keyed by process ID.
 */
function port_listeners(string $port, callable $owns): array {
  $listeners = ['own' => [], 'other' => []];

  foreach (port_listener_pids($port) as $pid) {
    $command = process_command($pid);
    $listeners[$owns($pid, $command) ? 'own' : 'other'][$pid] = $command;
  }

  return $listeners;
}

/**
 * Report the processes that hold a port, then quit.
 *
 * @param string $port
 *   The TCP port.
 * @param string $variable
 *   The '.env' variable that selects the port, such as 'WEBSERVER_PORT'.
 * @param array<int, string> $listeners
 *   The command line of each process holding the port, keyed by process ID.
 */
function fail_port_in_use(string $port, string $variable, array $listeners): void {
  FAIL_NO_EXIT('Port %s is in use by another process. Stop it, or set %s in .env to a free port.', $port, $variable);

  foreach ($listeners as $pid => $command) {
    NOTE('%d %s', $pid, $command);
  }

  quit(1);
}

/**
 * Report the processes that were left running on a port.
 *
 * @param string $port
 *   The TCP port.
 * @param array<int, string> $listeners
 *   The command line of each process left running, keyed by process ID.
 */
function note_port_in_use(string $port, array $listeners): void {
  if ($listeners === []) {
    return;
  }

  NOTE('Port %s is still in use by another process, which was left running:', $port);

  foreach ($listeners as $pid => $command) {
    NOTE('%d %s', $pid, $command);
  }
}

// -----------------------------------------------------------------------------
// Webserver.
// -----------------------------------------------------------------------------

/**
 * Resolve the webserver host and port with source tracking.
 *
 * Resolves 'WEBSERVER_HOST' via resolve_env_value() and
 * 'WEBSERVER_PORT' via resolve_port_value(). Optionally auto-discovers
 * a free port when neither env nor the dotenv file provides one,
 * persisting the discovered port back to the dotenv file. Optionally
 * validates that the resolved port is a valid TCP port number.
 *
 * @param bool $auto_discover
 *   When TRUE and the port resolves from neither env nor dotenv,
 *   discover a free port via find_free_port() and persist it via
 *   dotenv_write_var(). The reported port source then becomes the
 *   dotenv file path because that is where the value now lives.
 * @param bool $validate_port
 *   When TRUE, call validate_port_or_fail() on the resolved port and
 *   abort if it is not a valid TCP port. The info script disables
 *   this so a malformed value can be surfaced in the output rather
 *   than crashing the read-only summary.
 * @param string $dotenv_file
 *   Path to the dotenv file to read and (optionally) write.
 *
 * @return array{host: string, host_source: string, port: string, port_source: string}
 *   The resolved host and port together with the source label for
 *   each: 'env' when the value came from the shell environment, the
 *   dotenv file path when it came from that file, or 'default' when
 *   the supplied default was used.
 */
function resolve_webserver(bool $auto_discover = FALSE, bool $validate_port = TRUE, string $dotenv_file = '.env'): array {
  ['value' => $host, 'source' => $host_source] = resolve_env_value('WEBSERVER_HOST', 'localhost', $dotenv_file);
  ['value' => $port, 'source' => $port_source] = resolve_port_value('WEBSERVER_PORT', '8000', $auto_discover, 8000, $dotenv_file);

  if ($validate_port) {
    validate_port_or_fail($port, 'WEBSERVER_PORT');
  }

  return [
    'host' => $host,
    'host_source' => $host_source,
    'port' => $port,
    'port_source' => $port_source,
  ];
}

/**
 * Resolve the public site URL, preferring an active tunnel URL.
 *
 * Reads TUNNEL_URL straight from the dotenv file rather than the process
 * environment. A wrapping Make or Ahoy invocation loads '.env' into the
 * environment once at startup, so a TUNNEL_URL written to '.env' during the
 * same run would otherwise be masked by the stale exported value. Falls back
 * to the 'http://host:port' form when no tunnel URL is set.
 *
 * @param string $host
 *   Webserver host for the fallback URL.
 * @param string $port
 *   Webserver port for the fallback URL.
 * @param string $dotenv_file
 *   Path to the dotenv file to consult for TUNNEL_URL.
 *
 * @return string
 *   The TUNNEL_URL value when the dotenv file defines a non-empty one,
 *   otherwise 'http://<host>:<port>'.
 */
function resolve_site_url(string $host, string $port, string $dotenv_file = '.env'): string {
  $tunnel_url = dotenv_read($dotenv_file)['TUNNEL_URL'] ?? '';

  return $tunnel_url !== '' ? $tunnel_url : sprintf('http://%s:%s', $host, $port);
}

/**
 * Get the path that a PHP webserver command line passes to '-t'.
 *
 * The command line is split on whitespace, so a path with spaces is cut at
 * the first one. On Windows, the command line quotes an argument that holds a
 * space, so a double-quoted argument stays whole and loses its quotes.
 *
 * @param string $command
 *   The command line, as 'ps' prints it.
 *
 * @return string|null
 *   The path, as given, or NULL when the command line has no '-t' value.
 */
function webserver_docroot_argument(string $command): ?string {
  $arguments = preg_split('/\s+/', trim($command), -1, PREG_SPLIT_NO_EMPTY) ?: [];

  if (is_windows()) {
    preg_match_all('/(?:"[^"]*"|[^\s"])+/', trim($command), $matches);
    $arguments = array_map(static fn(string $argument): string => str_replace('"', '', $argument), $matches[0]);
  }

  foreach ($arguments as $index => $argument) {
    if ($argument === '-t') {
      return $arguments[$index + 1] ?? NULL;
    }

    if (str_starts_with($argument, '-t')) {
      return substr($argument, 2);
    }
  }

  return NULL;
}

/**
 * Check whether a path is absolute.
 *
 * @param string $path
 *   The path.
 *
 * @return bool
 *   TRUE for a path from '/' or from a drive letter, such as 'C:\'.
 */
function is_absolute_path(string $path): bool {
  return str_starts_with($path, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1;
}

/**
 * Check whether a process serves a docroot with the PHP webserver.
 *
 * The command line passes the docroot to '-t', either the way 'eddy-start'
 * launches the webserver or through a path that resolves to it: a symlink, or
 * a relative path, which the process resolves against its working directory.
 *
 * @param string $command
 *   The command line of the process, as 'ps' prints it.
 * @param string $docroot
 *   The absolute path of the docroot.
 * @param int $pid
 *   The process ID, used to read the working directory for a relative path.
 *   0 leaves a relative path unresolved.
 *
 * @return bool
 *   TRUE when the process serves the docroot.
 */
function webserver_serves(string $command, string $docroot, int $pid = 0): bool {
  if (preg_match('#\s-t ' . preg_quote($docroot, '#') . '(?:\s|$)#', $command) === 1) {
    return TRUE;
  }

  $path = webserver_docroot_argument($command);

  if ($path === NULL || $path === '') {
    return FALSE;
  }

  if (!is_absolute_path($path)) {
    $cwd = $pid > 0 ? process_cwd($pid) : '';

    if ($cwd === '') {
      return FALSE;
    }

    $path = $cwd . '/' . $path;
  }

  $resolved = realpath($path);

  return $resolved !== FALSE && $resolved === realpath($docroot);
}

/**
 * List the processes listening on the webserver port, split by owner.
 *
 * A process whose command line cannot be read counts as the project's own, so
 * the port is still freed where 'ps' is missing.
 *
 * @param string $port
 *   The webserver port.
 * @param string $docroot
 *   The absolute path of the project's docroot.
 *
 * @return array{own: array<int, string>, other: array<int, string>}
 *   The command line of each listening process, keyed by process ID: 'own'
 *   for the processes that serve the docroot, and 'other' for the rest.
 */
function webserver_listeners(string $port, string $docroot): array {
  return port_listeners($port, static fn(int $pid, string $command): bool => $command === '' || webserver_serves($command, $docroot, $pid));
}

/**
 * Check whether the project's webserver, and no other server, holds the port.
 *
 * 2 servers can share a port on different addresses, and the tunnel could then
 * forward to either.
 *
 * 'lsof' lists no process of another user, so a port with no listener of the
 * project belongs to another server. Without 'lsof', the processes are read
 * from '/proc'. A host without both has nothing to compare, so the port counts
 * as the project's.
 *
 * @param string $port
 *   The webserver port.
 * @param string $docroot
 *   The absolute path of the project's docroot.
 *
 * @return bool
 *   TRUE when every listener found on the port is the project's.
 */
function webserver_owned(string $port, string $docroot): bool {
  $listeners = webserver_listeners($port, $docroot);

  if ($listeners['own'] !== [] || $listeners['other'] !== []) {
    return $listeners['other'] === [];
  }

  if (is_windows() || command_path('lsof') !== FALSE) {
    return FALSE;
  }

  if (!is_file('/proc/net/tcp')) {
    return TRUE;
  }

  $commands = port_socket_commands($port);

  return $commands !== [] && $commands === array_filter($commands, static fn(string $command, int $pid): bool => webserver_serves($command, $docroot, $pid), ARRAY_FILTER_USE_BOTH);
}

/**
 * Detect the XDebug state of the project's webserver.
 *
 * Inspects the command line of the webserver that serves the docroot for the
 * 'xdebug.mode=debug' flag. Another process listening on the port is left
 * out, so its flags never stand in for the project's server.
 *
 * @param string $port
 *   The webserver port.
 * @param string $docroot
 *   The absolute path of the project's docroot.
 *
 * @return string
 *   'enabled' or 'disabled' while the project's webserver listens on the port,
 *   and '-' otherwise.
 */
function xdebug_state(string $port, string $docroot): string {
  $own = webserver_listeners($port, $docroot)['own'];

  if ($own === []) {
    return '-';
  }

  return str_contains(reset($own), 'xdebug.mode=debug') ? 'enabled' : 'disabled';
}

/**
 * Stop the development environment of the project.
 *
 * Runs the 'scripts/stop-*.sh' custom scripts while the webserver is still
 * reachable, stops the tunnel, then stops the webserver that serves the
 * docroot. Another process listening on the port is left running and
 * reported. Quits with an error at the end when the tunnel is still running.
 *
 * @param string $port
 *   The webserver port.
 * @param string $docroot
 *   The absolute path of the project's docroot.
 */
function environment_stop(string $port, string $docroot): void {
  run_custom_scripts('scripts', 'stop-');

  $tunnel_stopped = tunnel_stop();

  TASK('Stopping previously started services on port %s, if any.', $port);
  $listeners = webserver_listeners($port, $docroot);
  kill_processes(array_keys($listeners['own']));
  sleep(1);
  PASS('Services stopped on port %s.', $port);

  note_port_in_use($port, $listeners['other']);

  if (!$tunnel_stopped) {
    quit(1);
  }
}

// -----------------------------------------------------------------------------
// WebDriver and Selenium.
// -----------------------------------------------------------------------------

/**
 * Resolve the WebDriver endpoint port with source tracking.
 *
 * Mirrors the port half of resolve_webserver() for 'WEBDRIVER_PORT':
 * shell env first, then a matching key in the dotenv file, then the
 * default. With auto_discover and no configured value, a free port is
 * allocated from 4444 and persisted to the dotenv file so that several
 * projects each get their own WebDriver endpoint and never contend
 * for a single port.
 *
 * @param bool $auto_discover
 *   When TRUE and the port resolves from neither env nor dotenv, discover
 *   a free port via find_free_port() and persist it via dotenv_write_var().
 *   The reported source then becomes the dotenv file path.
 * @param bool $validate_port
 *   When TRUE, call validate_port_or_fail() on the resolved port and abort
 *   if it is not a valid TCP port. The info script disables this so a
 *   malformed value can be surfaced in the output rather than crashing the
 *   read-only summary.
 * @param string $dotenv_file
 *   Path to the dotenv file to read and (optionally) write.
 *
 * @return array{port: string, port_source: string}
 *   The resolved port and its source label: 'env', the dotenv file path,
 *   or 'default'.
 */
function resolve_webdriver_port(bool $auto_discover = FALSE, bool $validate_port = TRUE, string $dotenv_file = '.env'): array {
  ['value' => $port, 'source' => $port_source] = resolve_port_value('WEBDRIVER_PORT', '4444', $auto_discover, 4444, $dotenv_file);

  if ($validate_port) {
    validate_port_or_fail($port, 'WEBDRIVER_PORT');
  }

  return [
    'port' => $port,
    'port_source' => $port_source,
  ];
}

/**
 * Check whether a command line runs a 'chromedriver' executable.
 *
 * @param string $command
 *   The command line of a process.
 *
 * @return bool
 *   TRUE when the command line starts with a 'chromedriver' executable.
 */
function is_chromedriver_command(string $command): bool {
  // On Windows, the command line can quote the path and end in '.exe'.
  return preg_match('#^(?:"(?:[^"]*[/\\\\])?chromedriver(?:\.exe)?"|(?:[^"\s]*[/\\\\])?chromedriver(?:\.exe)?)(?:\s|$)#i', $command) === 1;
}

/**
 * List the processes listening on the WebDriver port, split by owner.
 *
 * 'eddy-browser-start' launches chromedriver from the project root. A process
 * is the project's own when its command line starts with a 'chromedriver'
 * executable and its working directory resolves to the root.
 *
 * 'ps' prints the command line unquoted, so an executable path with spaces
 * does not match. A process whose command line or working directory cannot be
 * read counts as another's, so it is never stopped. Windows exposes no working
 * directory, so there every chromedriver on the port counts as the project's
 * own.
 *
 * @param string $port
 *   The WebDriver port.
 * @param string $root
 *   The absolute path of the project root.
 *
 * @return array{own: array<int, string>, other: array<int, string>}
 *   The command line of each listening process, keyed by process ID.
 */
function webdriver_listeners(string $port, string $root): array {
  $resolved_root = realpath($root) ?: $root;

  return port_listeners($port, static function (int $pid, string $command) use ($resolved_root): bool {
    if (!is_chromedriver_command($command)) {
      return FALSE;
    }

    // Windows exposes no working directory, so a chromedriver on the port,
    // which each project discovers for itself, counts as the project's own.
    if (is_windows()) {
      return TRUE;
    }

    $cwd = process_cwd($pid);

    return $cwd !== '' && (realpath($cwd) ?: $cwd) === $resolved_root;
  });
}

const SELENIUM_CONTAINER_PREFIX = 'selenium';

const SELENIUM_PROJECT_LABEL = 'eddy.project';

/**
 * Build the container name for the Selenium endpoint on the given port.
 *
 * Projects running side by side use different ports, so naming the container
 * after the port keeps their containers apart. The SELENIUM_PROJECT_LABEL
 * label tells apart 2 projects that recorded the same port.
 *
 * @param string $port
 *   The WebDriver port the container publishes.
 *
 * @return string
 *   The container name, such as 'selenium-4444'.
 */
function selenium_container(string $port): string {
  return SELENIUM_CONTAINER_PREFIX . '-' . $port;
}

/**
 * Read a field of the Selenium container for a port through 'docker inspect'.
 *
 * @param string $port
 *   The WebDriver port the container publishes.
 * @param string $format
 *   The Go template that 'docker inspect --format' renders.
 *
 * @return string
 *   The output, or an empty string when the container does not exist.
 */
function selenium_container_inspect(string $port, string $format): string {
  return (string) shell_exec(sprintf('docker inspect --format %s %s 2>%s', escapeshellarg($format), escapeshellarg(selenium_container($port)), null_device()));
}

/**
 * Get the project that started the Selenium container for a port.
 *
 * @param string $port
 *   The WebDriver port the container publishes.
 *
 * @return string|null
 *   The project root in the container's SELENIUM_PROJECT_LABEL label, an empty
 *   string for a container without the label, or NULL when no such container
 *   exists.
 */
function selenium_container_project(string $port): ?string {
  $output = selenium_container_inspect($port, sprintf('{{.Name}}|{{index .Config.Labels "%s"}}', SELENIUM_PROJECT_LABEL));
  $separator = strpos($output, '|');

  if ($separator === FALSE) {
    return NULL;
  }

  $project = trim(substr($output, $separator + 1));

  return $project === '<no value>' ? '' : $project;
}

/**
 * Check whether the Selenium container for a port is running.
 *
 * @param string $port
 *   The WebDriver port the container publishes.
 *
 * @return bool
 *   TRUE when the container exists and is running.
 */
function selenium_container_running(string $port): bool {
  return trim(selenium_container_inspect($port, '{{.State.Running}}')) === 'true';
}

/**
 * Remove the Selenium container for a port, whether it runs or not.
 *
 * Docker's output is discarded, so a missing container is not reported.
 *
 * @param string $port
 *   The WebDriver port the container publishes.
 */
function selenium_container_remove(string $port): void {
  passthru(sprintf('docker rm -f %s >%s 2>&1', escapeshellarg(selenium_container($port)), null_device()));
}

// -----------------------------------------------------------------------------
// Drupal and Composer.
// -----------------------------------------------------------------------------

/**
 * Get extension information from the .info.yml file.
 *
 * Fails when no .info.yml file exists or it cannot be read.
 *
 * @return array{name: string, type: string}
 *   Array with 'name' (machine name) and 'type' ('module' or 'theme').
 */
function extension_info(): array {
  $info_files = glob('*.info.yml');

  if ($info_files === FALSE || $info_files === []) {
    FAIL('No .info.yml file found.');

    // @codeCoverageIgnoreStart
    return ['name' => '', 'type' => ''];
    // @codeCoverageIgnoreEnd
  }

  $name = basename($info_files[0], '.info.yml');
  $type = str_contains(file_read_or_fail($info_files[0]), 'type: theme') ? 'theme' : 'module';

  return ['name' => $name, 'type' => $type];
}

/**
 * Build the path to the extension's SQLite database file.
 *
 * The file is in the build directory, outside the docroot. A fixed name in a
 * shared directory such as '/tmp' could be created by another user first.
 *
 * @param string $extension_name
 *   Machine name of the extension, as returned by extension_info().
 *
 * @return string
 *   Absolute path to the SQLite database file used by the site-install
 *   and status commands.
 */
function site_db_file(string $extension_name): string {
  return getcwd() . '/build/site_' . $extension_name . '.sqlite';
}

/**
 * Build the path to the file that marks an unfinished site install.
 *
 * 'eddy-provision' removes the file after the install succeeds, so it stays
 * when the install fails or is interrupted.
 *
 * @param string $extension_name
 *   Machine name of the extension, as returned by extension_info().
 *
 * @return string
 *   Absolute path to the marker file.
 */
function site_install_marker(string $extension_name): string {
  return site_db_file($extension_name) . '.installing';
}

/**
 * Take the lock that keeps a provision and a tunnel start of the project apart.
 *
 * A provision holds it to its end, and 'eddy-start' while it opens the tunnel.
 *
 * The system releases the lock when the process ends, however it ends.
 *
 * @return resource|null
 *   The lock file, which holds the lock until it is closed, or NULL when
 *   another process holds the lock.
 */
function provision_lock() {
  mkdir_or_fail(LOGS_DIR);

  // With 'e', a child process such as 'cloudflared' does not inherit the file
  // and keep the lock after the provision ends.
  $lock = fopen(LOGS_DIR . '/provision.lock', 'ce');

  if ($lock === FALSE) {
    FAIL('Unable to open %s.', LOGS_DIR . '/provision.lock');

    return NULL;
  }

  return flock($lock, LOCK_EX | LOCK_NB) ? $lock : NULL;
}

/**
 * Check whether the site is installed.
 *
 * Drupal creates the database at the start of an install, so the database
 * alone does not show a finished one.
 *
 * @param string $extension_name
 *   Machine name of the extension, as returned by extension_info().
 *
 * @return bool
 *   TRUE when the database exists and no install is unfinished.
 */
function site_installed(string $extension_name): bool {
  return is_file(site_db_file($extension_name)) && !is_file(site_install_marker($extension_name));
}

/**
 * Build the URL of the extension's SQLite database.
 *
 * Drupal resolves a path after 'sqlite://localhost/' against the docroot
 * unless it starts with another '/', so the path is given relative to
 * 'build/web'. The URL then holds no project path, whose characters a URL
 * could misread, and no Windows drive letter.
 *
 * @param string $extension_name
 *   Machine name of the extension, as returned by extension_info().
 *
 * @return string
 *   The URL that the site-install command takes as '--db-url'.
 */
function site_db_url(string $extension_name): string {
  return 'sqlite://localhost/../' . basename(site_db_file($extension_name));
}

/**
 * Get the install profile that the site is installed from.
 *
 * @return string
 *   DRUPAL_PROFILE from the environment or '.env', or 'standard'.
 */
function drupal_profile(): string {
  return resolve_env_value('DRUPAL_PROFILE', 'standard')['value'];
}

/**
 * The newest Drupal major with a stable release.
 */
const DRUPAL_STABLE_MAJOR = 12;

/**
 * Get the Drupal version a project builds when DRUPAL_VERSION is not set.
 *
 * A major without a stable release can require a newer PHP than the other
 * majors, so the default is the highest major that 'core_version_requirement'
 * allows, up to DRUPAL_STABLE_MAJOR. When every allowed major is newer, it is
 * the lowest allowed major.
 *
 * @param string $info_file
 *   Path to the extension's '.info.yml' file, or an empty string for the
 *   first '*.info.yml' file in the current directory.
 *
 * @return string
 *   The major, such as '11', or DRUPAL_STABLE_MAJOR when the file allows none
 *   or holds a constraint that drupal_majors_allowed() can't read.
 */
function default_drupal_version(string $info_file = ''): string {
  if ($info_file === '') {
    $info_file = (glob('*.info.yml') ?: [''])[0];
  }

  $requirement = preg_match('/^core_version_requirement:(.*)$/m', file_read($info_file), $matches) === 1 ? $matches[1] : '';
  // A YAML comment and the quotes around a value are not part of it.
  $requirement = trim((string) preg_replace('/\s#.*$/', '', $requirement), " \t'\"");
  $majors = drupal_majors_allowed($requirement);

  if ($majors === []) {
    return (string) DRUPAL_STABLE_MAJOR;
  }

  $stable = array_filter($majors, static fn(int $major): bool => $major <= DRUPAL_STABLE_MAJOR);

  return (string) ($stable === [] ? min($majors) : max($stable));
}

/**
 * List the Drupal majors that a Composer version constraint allows.
 *
 * A major counts when the constraint accepts its first or its last release,
 * so '^10.3' and '<11.5' both allow their major.
 *
 * @param string $constraint
 *   The constraint, such as '^10.3 || ^11' or '>=11 <12'.
 *
 * @return list<int>
 *   The majors from 8 to 20 that the constraint allows, in ascending order.
 *   Empty for a constraint in a form that version_satisfies() can't read.
 */
function drupal_majors_allowed(string $constraint): array {
  // A caret or tilde constraint becomes the range it stands for.
  $ranges = preg_replace_callback('/([\^~])\s*(\d+)(?:\.(\d+))?(?:\.(\d+))?/', static function (array $matches): string {
    $major = (int) $matches[2];
    $minor = isset($matches[3]) ? (int) $matches[3] : NULL;
    $lower = $matches[2] . ($minor === NULL ? '' : '.' . $minor) . (isset($matches[4]) ? '.' . $matches[4] : '');
    // '~X.Y.Z' allows only patch releases of 'X.Y'.
    $upper = $matches[1] === '~' && isset($matches[4]) ? $major . '.' . ($minor + 1) : (string) ($major + 1);

    return '>=' . $lower . ' <' . $upper;
  }, $constraint) ?? '';

  $majors = [];

  foreach (range(8, 20) as $major) {
    $first = version_satisfies($major . '.0.0', $ranges);
    $last = version_satisfies($major . '.999.999', $ranges);

    if ($first === NULL || $last === NULL) {
      return [];
    }

    if ($first || $last) {
      $majors[] = $major;
    }
  }

  // A range inside 1 major, such as '~10.3.1', holds neither end of it.
  preg_match_all('/\d+(?:\.\d+)*/', $ranges, $versions);

  foreach ($versions[0] as $version) {
    if (version_satisfies($version, $ranges) === TRUE) {
      $majors[] = (int) $version;
    }
  }

  $majors = array_values(array_unique($majors));
  sort($majors);

  return $majors;
}

/**
 * The PHPStan baseline of the project, as Drupal.org GitLab CI names it.
 */
const PHPSTAN_BASELINE = 'phpstan-baseline.neon';

/**
 * Write the PHPStan baseline that the build's 'phpstan.neon' includes.
 *
 * The file includes the project's baseline through its link in the
 * extension's directory of the build, so the paths in the baseline resolve
 * against that directory. Without a project baseline the file is empty, as
 * PHPStan fails on a missing include.
 *
 * @param string $build_dir
 *   The build directory.
 * @param string $extension_path
 *   The extension's directory, relative to the build directory.
 */
function phpstan_baseline_include(string $build_dir, string $extension_path): void {
  $content = is_file(PHPSTAN_BASELINE) ? sprintf("includes:\n  - %s/%s\n", $extension_path, PHPSTAN_BASELINE) : '';

  file_write_or_fail($build_dir . '/' . PHPSTAN_BASELINE, $content);
}

/**
 * Run a drush command.
 *
 * @param string $command
 *   The drush command, optionally with sprintf-style placeholders.
 * @param string|string[]|null $args
 *   Arguments to substitute into the command. Each argument is escaped
 *   with escapeshellarg() before substitution.
 * @param int|null &$exit_code
 *   If provided, the exit code is stored here and failures do not cause
 *   the script to exit. If not provided, non-zero exit codes call fail().
 *
 * @param-out int $exit_code
 */
function drush(string $command, mixed $args = NULL, ?int &$exit_code = NULL): string {
  if (is_string($args)) {
    $args = [$args];
  }

  if (is_array($args) && $args !== []) {
    $command = sprintf($command, ...array_map(escapeshellarg(...), $args));
  }

  $exit_code_provided = $exit_code !== NULL;
  $exit_code = 0;

  $command = shell_path('build/vendor/bin/drush') . ' -r ' . escapeshellarg(getcwd() . '/build/web') . ' -y ' . $command;

  if (is_debug()) {
    // Stream drush's progress - which it writes to stderr - live, while still
    // capturing stdout for the return value.
    ob_start();
    passthru($command, $exit_code);
    $output = ob_get_clean() ?: '';
  }
  else {
    // Fold stderr into the captured output so drush's progress notices stay
    // hidden during a normal run; the return value is still available to
    // callers that read it.
    $output = passthru_capture($command, $exit_code);
  }

  if (!$exit_code_provided && $exit_code !== 0) {
    // Surface the captured output so the failure is diagnosable. In debug mode
    // it holds only stdout, because stderr already streamed live.
    echo $output;

    FAIL('Drush command failed: %s.', $command);
  }

  return $output;
}

/**
 * Generate a one-time login link for the site.
 *
 * Drush 12 and 13 open the link in a browser unless 'uli' gets '--no-browser',
 * and the link works only once. Drush 14 rejects the option and never opens a
 * browser.
 *
 * @param string $site_url
 *   The site URL that the link starts with.
 *
 * @return string
 *   The link.
 */
function login_link(string $site_url): string {
  $options = (int) trim(drush('status --field=drush-version')) < 14 ? ' --no-browser' : '';

  return trim(drush('uli -l %s' . $options, [$site_url]));
}

/**
 * The RFC 5424 log severities that Drupal names, from the most severe.
 */
const LOG_SEVERITIES = ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'];

/**
 * Rank a log severity by how severe it is.
 *
 * @param string $severity
 *   A severity name, such as 'Warning', in any letter case.
 *
 * @return int|null
 *   0 for 'emergency' up to 7 for 'debug', or NULL for an unknown name.
 */
function log_severity_rank(string $severity): ?int {
  $rank = array_search(strtolower(trim($severity)), LOG_SEVERITIES, TRUE);

  return $rank === FALSE ? NULL : $rank;
}

/**
 * Read the findings of an 'sdc-devel:validate --format=json' report.
 *
 * 'sdc_devel' wraps each message with chunk_split(), which inserts "\r\n"
 * every 76 characters, so the line breaks are removed.
 *
 * @param string $json
 *   The report.
 *
 * @return array<int, array{component: string, severity: string, message: string, type: string, line: string, source: string}>|null
 *   The findings in report order, or NULL when the report is not a JSON list
 *   of objects.
 */
function sdc_devel_findings(string $json): ?array {
  // Objects decode as objects, so '{}' stays apart from the empty list '[]'.
  $rows = json_decode($json);

  if (!is_array($rows)) {
    return NULL;
  }

  $findings = [];

  foreach ($rows as $row) {
    if (!$row instanceof \stdClass) {
      return NULL;
    }

    $row = get_object_vars($row);
    $field = static fn(string $name): string => is_scalar($row[$name] ?? NULL) ? (string) $row[$name] : '';

    $findings[] = [
      'component' => $field('component'),
      'severity' => $field('severity'),
      'message' => str_replace("\r\n", '', $field('message')),
      'type' => $field('type'),
      'line' => $field('line'),
      'source' => $field('source'),
    ];
  }

  return $findings;
}

/**
 * Redirect Drupal's browser test output directory into the logs directory.
 *
 * Drupal writes functional test HTML dumps - and, for JavaScript tests,
 * screenshots - to a location hardcoded to "<webroot>/sites/simpletest/
 * browser_output", ignoring any configured output directory
 * (https://www.drupal.org/node/2992069). Replacing that location with a
 * symlink into the logs directory gathers the output alongside the other
 * test artifacts instead of leaving it under the web root.
 *
 * Any existing file, directory, or symlink at the browser output location is
 * removed first. Does nothing when the web root is absent, and fails when a
 * directory or the symlink cannot be created.
 *
 * @param string $webroot
 *   Absolute path to the Drupal web root: the directory that contains "sites".
 * @param string $logs_dir
 *   Absolute path to the directory that gathers test artifacts.
 */
function link_browser_output(string $webroot, string $logs_dir): void {
  if (!is_dir($webroot)) {
    return;
  }

  $target = $logs_dir . '/browser_output';
  mkdir_or_fail($target);

  $simpletest_dir = $webroot . '/sites/simpletest';
  mkdir_or_fail($simpletest_dir);

  $link = $simpletest_dir . '/browser_output';

  if (is_link_path($link)) {
    remove_link($link);
  }
  elseif (is_file($link)) {
    unlink($link);
  }
  elseif (is_dir($link)) {
    remove_dir($link);
  }

  symlink_or_fail($target, $link);
}

/**
 * Show a package from the Composer repositories, as decoded JSON.
 *
 * @param string $package
 *   The package name, such as 'drupal/core'.
 * @param string $version
 *   The version to show, or an empty string for the package with its list of
 *   versions.
 *
 * @return array<mixed>|null
 *   The decoded output, or NULL when Composer fails or prints no JSON object.
 */
function composer_show(string $package, string $version = ''): ?array {
  $output = [];
  $exit_code = 0;
  $command = 'composer show --all --format=json ' . escapeshellarg($package) . ($version === '' ? '' : ' ' . escapeshellarg($version));
  // exec() captures stdout only, so a Composer warning on stderr leaves the
  // JSON intact.
  exec($command, $output, $exit_code);

  $decoded = json_decode(implode("\n", $output), TRUE);

  return $exit_code === 0 && is_array($decoded) ? $decoded : NULL;
}

/**
 * Resolve a Drupal version constraint to the release it selects.
 *
 * Fails when the releases cannot be listed or none matches the constraint.
 *
 * @param string $constraint
 *   The constraint, such as '12', '11.1.0' or '12@beta'.
 *
 * @return string
 *   The selected release, such as '12.0.0-beta1'.
 *
 * @see drupal_release_select()
 */
function drupal_release(string $constraint): string {
  $versions = composer_show('drupal/recommended-project')['versions'] ?? NULL;

  if (!is_array($versions)) {
    FAIL('Unable to list the Drupal releases.');

    // @codeCoverageIgnoreStart
    return '';
    // @codeCoverageIgnoreEnd
  }

  $release = drupal_release_select($constraint, array_values(array_filter($versions, is_string(...))));

  if ($release === NULL) {
    FAIL('No Drupal release matches %s.', $constraint);

    // @codeCoverageIgnoreStart
    return '';
    // @codeCoverageIgnoreEnd
  }

  return $release;
}

/**
 * Select the newest Drupal release matching a version constraint.
 *
 * The major is fixed, and so is every number before the last: '12.1.0'
 * matches 12.1.x, while '12' and '12.1' match all of 12.x.
 *
 * Only stable releases qualify, or releases down to the stability flag in a
 * constraint such as '12@beta'. When none qualifies, the newest pre-release
 * is selected, so a version without a stable release still resolves.
 *
 * @param string $constraint
 *   The constraint, such as '12', '11.1.0' or '12@beta'.
 * @param array<int, string> $versions
 *   The available versions. Development branches, such as '12.0.x-dev', are
 *   skipped.
 *
 * @return string|null
 *   The selected release, or NULL when no release matches the constraint.
 */
function drupal_release_select(string $constraint, array $versions): ?string {
  if (preg_match('/^(\d+(?:\.\d+){0,2})(?:@(stable|rc|beta|alpha))?$/i', $constraint, $matches) !== 1) {
    return NULL;
  }

  // Keep the major, and every number before the last.
  $numbers = explode('.', $matches[1]);
  $prefix = implode('.', array_slice($numbers, 0, max(1, count($numbers) - 1))) . '.';

  $ranks = ['stable' => 0, 'rc' => 1, 'beta' => 2, 'alpha' => 3];
  $floor = $ranks[strtolower($matches[2] ?? 'stable')] ?? 0;

  $releases = [];

  foreach ($versions as $version) {
    if (str_starts_with($version, $prefix) && preg_match('/^\d+\.\d+\.\d+(?:-(rc|beta|alpha)\d+)?$/i', $version, $parts) === 1) {
      $releases[$version] = $ranks[strtolower($parts[1] ?? 'stable')] ?? 0;
    }
  }

  $qualified = array_keys(array_filter($releases, static fn(int $rank): bool => $rank <= $floor)) ?: array_keys($releases);

  $newest = NULL;

  foreach ($qualified as $release) {
    if ($newest === NULL || version_compare($release, $newest, '>')) {
      $newest = $release;
    }
  }

  return $newest;
}

/**
 * Get the PHP version constraint that a Drupal core release requires.
 *
 * @param string $release
 *   The release, such as '12.0.0-beta1'.
 *
 * @return string|null
 *   The constraint, such as '>=8.5', or NULL when it cannot be read.
 */
function drupal_php_requirement(string $release): ?string {
  $requirement = composer_show('drupal/core', $release)['requires']['php'] ?? NULL;

  return is_string($requirement) && $requirement !== '' ? $requirement : NULL;
}

/**
 * Get the PHP version that Composer manifests pin with 'config.platform.php'.
 *
 * @param string ...$manifests
 *   The manifest paths, in order of precedence.
 *
 * @return string|null
 *   The version from the first manifest that sets one, or NULL when none
 *   does.
 */
function config_platform_php(string ...$manifests): ?string {
  foreach ($manifests as $manifest) {
    $php = json_file($manifest)['config']['platform']['php'] ?? NULL;

    if (is_string($php) && $php !== '') {
      return $php;
    }
  }

  return NULL;
}

/**
 * Check whether a version satisfies a Composer version constraint.
 *
 * Handles comparisons such as '>=8.3.0', alone or combined: with a space or a
 * comma for AND, and with '||' for OR. A version number with fewer parts is
 * padded with zeros, so '>=8.5' accepts '8.5.0'.
 *
 * @param string $version
 *   The version, such as '8.4.17'.
 * @param string $constraint
 *   The constraint, such as '>=8.5' or '>=8.3 <9 || >=10'.
 *
 * @return bool|null
 *   Whether the version satisfies the constraint, or NULL when the constraint
 *   holds another form, such as '^8.3'.
 */
function version_satisfies(string $version, string $constraint): ?bool {
  $pad = static fn(string $number): string => implode('.', array_pad(explode('.', $number), 4, '0'));
  // An operator may stand apart from its version, as in '>= 8.3'.
  $constraint = preg_replace('/(<>|!=|>=?|<=?|==?)\s+/', '$1', trim($constraint)) ?? '';
  $satisfied = FALSE;

  foreach (preg_split('/\s*\|\|?\s*/', $constraint) ?: [] as $alternative) {
    $all = TRUE;

    foreach (preg_split('/\s*,\s*|\s+/', $alternative) ?: [] as $comparison) {
      if (preg_match('/^(<>|!=|>=|<=|>|<|==|=)?v?(\d+(?:\.\d+){0,3})$/', $comparison, $matches) !== 1) {
        return NULL;
      }

      $operator = match ($matches[1]) {
        '<>', '!=' => '!=',
        '>=' => '>=',
        '<=' => '<=',
        '>' => '>',
        '<' => '<',
        default => '==',
      };
      $all = $all && version_compare($pad($version), $pad($matches[2]), $operator);
    }

    $satisfied = $satisfied || $all;
  }

  return $satisfied;
}

/**
 * The lowest PHP version of every Drupal major that the tooling supports.
 */
const PHP_FLOOR = '8.3';

/**
 * Get the lowest PHP minor version that a Composer version constraint allows.
 *
 * Handles '>=', '>', '^', '~', an exact version, a wildcard such as '8.4.*'
 * and a hyphen range such as '8.4 - 8.5', alone or combined: with a space or
 * a comma for AND, and with '||' for OR.
 *
 * @param string $constraint
 *   The constraint, such as '>=8.4' or '^8.3 || ^8.4'.
 *
 * @return string|null
 *   The major and minor version, such as '8.4', or NULL when an alternative
 *   has no lower bound, such as '<9' or '*', when no alternative allows any
 *   version, or when the constraint holds another form.
 */
function php_minimum(string $constraint): ?string {
  // An operator may stand apart from its version, as in '>= 8.3'.
  $constraint = preg_replace('/(\^|~|<>|!=|>=?|<=?|==?)\s+/', '$1', trim($constraint)) ?? '';
  $constraint = preg_replace('/(\S+)\s+-\s+(\S+)/', '>=$1 <=$2', $constraint) ?? '';
  $pad = static fn(string $version): string => implode('.', array_pad(array_map(static fn(string $part): int => is_numeric($part) ? (int) $part : 0, explode('.', $version)), 4, 0));
  $minimum = NULL;

  foreach (preg_split('/\s*\|\|?\s*/', $constraint) ?: [] as $alternative) {
    // Each bound is a padded version and whether it is exclusive.
    $lower = NULL;
    $upper = NULL;

    foreach (preg_split('/\s*,\s*|\s+/', $alternative) ?: [] as $comparison) {
      if (preg_match('/^(\^|~|<>|!=|>=|<=|>|<|==|=)?v?(\d+(?:\.(?:\d+|\*|x)){0,3})$/i', $comparison, $matches) !== 1) {
        return NULL;
      }

      if (in_array($matches[1], ['<>', '!='], TRUE)) {
        continue;
      }

      $version = $pad($matches[2]);

      if (in_array($matches[1], ['<', '<='], TRUE)) {
        $bound = [$version, $matches[1] === '<'];

        if ($upper === NULL || version_compare($version, $upper[0], '<') || ($version === $upper[0] && $bound[1])) {
          $upper = $bound;
        }

        continue;
      }

      $bound = [$version, $matches[1] === '>'];

      if ($lower === NULL || version_compare($version, $lower[0], '>') || ($version === $lower[0] && $bound[1])) {
        $lower = $bound;
      }
    }

    if ($lower === NULL) {
      return NULL;
    }

    // Crossed bounds, such as '>=8.4 <8.4', allow no version.
    if ($upper !== NULL && (version_compare($lower[0], $upper[0], '>') || ($lower[0] === $upper[0] && ($lower[1] || $upper[1])))) {
      continue;
    }

    [$major, $minor] = explode('.', $lower[0]);
    $candidate = $major . '.' . $minor;
    $minimum = $minimum === NULL || version_compare($candidate, $minimum, '<') ? $candidate : $minimum;
  }

  return $minimum;
}

/**
 * Get the PHP version that the tools check the extension against.
 *
 * @param string $manifest
 *   The extension's Composer manifest.
 *
 * @return string
 *   The lowest PHP minor version that 'require.php' allows, such as '8.4',
 *   and at least PHP_FLOOR. PHP_FLOOR when the manifest sets no requirement
 *   that php_minimum() reads.
 */
function extension_php_version(string $manifest = 'composer.json'): string {
  $requirement = json_file($manifest)['require']['php'] ?? NULL;
  $minimum = is_string($requirement) ? php_minimum($requirement) : NULL;

  return $minimum === NULL || version_compare($minimum, PHP_FLOOR, '<') ? PHP_FLOOR : $minimum;
}

/**
 * Read a field of each package that a Composer lock file installs.
 *
 * @param string $lock_file
 *   The path to the lock file.
 * @param string $field
 *   The field of a package entry, such as 'version' or 'type'.
 *
 * @return array<string, string>
 *   The field values keyed by package name, from both 'packages' and
 *   'packages-dev'. A package without a string value for the field is left
 *   out. Empty when the lock file cannot be read.
 */
function locked_packages(string $lock_file, string $field): array {
  $lock = json_file($lock_file);
  $packages = array_merge((array) ($lock['packages'] ?? []), (array) ($lock['packages-dev'] ?? []));

  /** @var array<string, string> $values */
  $values = array_filter(array_column($packages, $field, 'name'), is_string(...));

  return $values;
}

/**
 * Get the directory that Composer installed each package of a build into.
 *
 * An installer path, such as the one of a Drupal module, places a package
 * outside the vendor directory.
 *
 * @param string $vendor_dir
 *   The vendor directory of the build.
 *
 * @return array<string, string>
 *   The directories keyed by package name, built from the 'install-path' of
 *   'composer/installed.json'. Empty when the file cannot be read.
 */
function installed_package_dirs(string $vendor_dir): array {
  $installed = json_file($vendor_dir . '/composer/installed.json');
  $dirs = [];

  foreach ((array) ($installed['packages'] ?? []) as $package) {
    if (is_array($package) && is_string($package['name'] ?? NULL) && is_string($package['install-path'] ?? NULL)) {
      $dirs[$package['name']] = $vendor_dir . '/composer/' . $package['install-path'];
    }
  }

  return $dirs;
}

/**
 * List the packages a Composer lock file installs from development branches.
 *
 * @param string $lock_file
 *   The path to the lock file.
 *
 * @return array<string, string>
 *   The branch versions keyed by package name, such as '14.x-dev' or
 *   'dev-main'.
 */
function dev_branch_packages(string $lock_file): array {
  return array_filter(locked_packages($lock_file, 'version'), static fn(string $version): bool => str_starts_with($version, 'dev-') || str_ends_with($version, '-dev'));
}

/**
 * Check whether a package name is a platform package.
 *
 * Composer reads a platform package, such as 'php' or 'ext-zip', from the
 * running PHP and the system, so 'composer require' can't install one. The
 * pattern is the one of Composer's 'PlatformRepository'.
 *
 * @param string $name
 *   The package name.
 *
 * @return bool
 *   TRUE for 'php' and its variants, 'hhvm', an 'ext-*' or 'lib-*' package,
 *   and 'composer' with its API packages.
 */
function is_platform_package(string $name): bool {
  return preg_match('/^(?:php(?:-64bit|-ipv6|-zts|-debug)?|hhvm|(?:ext|lib)-[a-z0-9](?:[_.-]?[a-z0-9]+)*|composer(?:-(?:plugin|runtime)-api)?)$/i', $name) === 1;
}

/**
 * List the patches in a directory, keyed by the package they apply to.
 *
 * @param string $patches_dir
 *   The directory that holds 1 '<vendor>/<package>/<name>.patch' file per
 *   patch.
 *
 * @return array<string, list<string>>
 *   The patch file paths keyed by package name, both sorted by name.
 */
function package_patches(string $patches_dir): array {
  $patches = [];

  foreach (glob($patches_dir . '/*/*/*.patch') ?: [] as $patch_file) {
    $patches[basename(dirname($patch_file, 2)) . '/' . basename(dirname($patch_file))][] = $patch_file;
  }

  return $patches;
}

/**
 * Apply a patch to an installed package when the patch applies cleanly.
 *
 * A dry run decides first, so a release that already contains the change, or
 * lacks the code the patch targets, is left as installed.
 *
 * @param string $package_dir
 *   The directory the package is installed in.
 * @param string $patch_file
 *   The patch, with paths relative to the package root.
 *
 * @return string
 *   'applied', 'not-installed' when the package directory is missing, or
 *   'not-applicable' when a hunk of the dry run fails. A patch that 'patch'
 *   cannot read fails the command.
 */
function patch_package(string $package_dir, string $patch_file): string {
  if (!is_dir($package_dir)) {
    return 'not-installed';
  }

  command_exists_or_fail('patch');

  // '--forward' fails on a patch that is already applied instead of offering
  // to reverse it.
  $command = sprintf('patch --forward --batch --silent -p1 -d %s -i %s', escapeshellarg($package_dir), escapeshellarg($patch_file));

  $exit_code = 0;
  $output = passthru_capture($command . ' --dry-run', $exit_code);

  // 'patch' exits with 1 for a hunk that fails and with 2 for a patch it
  // cannot read, such as a missing or malformed file.
  if ($exit_code === 1) {
    return 'not-applicable';
  }

  if ($exit_code !== 0) {
    echo $output;
    FAIL('Unable to check %s against %s.', $patch_file, $package_dir);
  }

  passthru_or_fail($command, 'Unable to apply %s to %s.', $patch_file, $package_dir);

  return 'applied';
}

// -----------------------------------------------------------------------------
// Tools.
// -----------------------------------------------------------------------------

/**
 * The configuration files that the tools read from the build directory.
 *
 * 'package.json' and 'package-lock.json' are placed as a pair by
 * tool_config_files(), so they are not listed.
 */
const TOOL_CONFIG_FILES = [
  '.npmrc',
  '.prettierignore',
  '.prettierrc.json',
  '.stylelintrc.js',
  '.twig-cs-fixer.php',
  'eslint.config.mjs',
  'jest.config.js',
  'phpcs.xml',
  'phpstan.neon',
  'phpunit.xml',
  'rector.php',
  'twigstan-loader.php',
  'twigstan.php',
];

/**
 * The directory of the files that the tooling supplies to a project.
 *
 * @return string
 *   The path to the 'assets' directory of the tooling package.
 */
function assets_dir(): string {
  return __DIR__ . '/../assets';
}

/**
 * List the files that a project can take over from the tooling.
 *
 * @param string $assets_dir
 *   The directory of the tooling's files.
 *
 * @return list<string>
 *   The names of the files in the directory, sorted.
 */
function asset_files(string $assets_dir): array {
  $files = array_values(array_filter(scandir($assets_dir) ?: [], static fn(string $file): bool => is_file($assets_dir . '/' . $file)));
  sort($files);

  return $files;
}

/**
 * Split the files of the tooling by whether the project commits its own copy.
 *
 * A file in the project root replaces the tooling's copy in the build, and
 * 'eddy-assemble' generates every other file from the tooling.
 *
 * @param string $assets_dir
 *   The directory of the tooling's files.
 *
 * @return array{committed: list<string>, generated: list<string>}
 *   The names of the files that the project root holds, and of the rest.
 */
function managed_files(string $assets_dir): array {
  $files = ['committed' => [], 'generated' => []];

  foreach (asset_files($assets_dir) as $file) {
    $files[is_file($file) ? 'committed' : 'generated'][] = $file;
  }

  return $files;
}

/**
 * Build the dev manifest that the site build merges.
 *
 * The tooling's base manifest supplies the standard dev dependencies, and the
 * project's 'composer.dev.json', when it has one, is merged over it. A
 * 'require-dev' entry set to FALSE removes that package.
 *
 * @param array<mixed> $dev_manifest
 *   The decoded 'composer.dev.json' of the project, or an empty array.
 * @param string $base_file
 *   The path to the tooling's base manifest.
 *
 * @return array<mixed>
 *   The manifest.
 */
function dev_manifest(array $dev_manifest, string $base_file): array {
  $base = json_decode(file_read_or_fail($base_file), TRUE);

  if (!is_array($base)) {
    FAIL('Unable to decode %s.', $base_file);

    // @codeCoverageIgnoreStart
    return $dev_manifest;
    // @codeCoverageIgnoreEnd
  }

  $dev_manifest = array_replace_recursive($base, $dev_manifest);

  if (is_array($dev_manifest['require-dev'] ?? NULL)) {
    $dev_manifest['require-dev'] = array_filter($dev_manifest['require-dev'], static fn(mixed $constraint): bool => $constraint !== FALSE);
  }

  return $dev_manifest;
}

/**
 * List the dev packages to remove from the site build after every merge.
 *
 * 'eddy-assemble' constrains some packages in the build before it merges the
 * manifests, so the merges can't remove them.
 *
 * @param array<mixed> $dev_manifest
 *   The decoded 'composer.dev.json' of the project, or an empty array.
 *
 * @return list<string>
 *   The packages that the project sets to FALSE in 'require-dev'.
 */
function dev_removals(array $dev_manifest): array {
  $require_dev = is_array($dev_manifest['require-dev'] ?? NULL) ? $dev_manifest['require-dev'] : [];

  return array_map(strval(...), array_keys(array_filter($require_dev, static fn(mixed $constraint): bool => $constraint === FALSE)));
}

/**
 * List the configuration files to place in the site build.
 *
 * Each file in TOOL_CONFIG_FILES comes from the first of these that exists:
 * the project's '<name>.d<major>.<ext>', the project's '<name>.<ext>', the
 * tooling's '<name>.d<major>.<ext>' and the tooling's '<name>.<ext>'. A
 * project file replaces the tooling's as a whole.
 *
 * @param string $assets_dir
 *   The directory of the tooling's files.
 * @param string $drupal_major
 *   The Drupal major of the build, such as '11'.
 *
 * @return list<array{source: string, destination: string, render: bool}>
 *   The files in copy order. 'destination' is relative to the build
 *   directory, and 'render' is TRUE for a tooling file, which
 *   render_tool_config() adapts to the project.
 */
function tool_config_files(string $assets_dir, string $drupal_major): array {
  $versioned = static fn(string $file): string => (string) preg_replace('/(\.[^.]+)$/', '.d' . $drupal_major . '$1', $file);
  $files = [];

  foreach (TOOL_CONFIG_FILES as $file) {
    $candidates = [
      [$versioned($file), FALSE],
      [$file, FALSE],
      [$assets_dir . '/' . $versioned($file), TRUE],
      [$assets_dir . '/' . $file, TRUE],
    ];

    // The tooling ships every file it lists, so the last candidate stands
    // when none exists and the copy reports the missing file.
    [$source, $render] = end($candidates);

    foreach ($candidates as [$candidate, $candidate_render]) {
      if (is_file($candidate)) {
        [$source, $render] = [$candidate, $candidate_render];

        break;
      }
    }

    $files[] = ['source' => $source, 'destination' => $file, 'render' => $render];
  }

  // 'npm ci' needs the lock file of the manifest it installs, so the npm files
  // come as a pair: the project's 'package.json' with its own lock file, or
  // the tooling's pair.
  if (is_file('package.json')) {
    $files[] = ['source' => 'package.json', 'destination' => 'package.json', 'render' => FALSE];

    if (is_file('package-lock.json')) {
      $files[] = ['source' => 'package-lock.json', 'destination' => 'package-lock.json', 'render' => FALSE];
    }
  }
  else {
    $files[] = ['source' => $assets_dir . '/package.json', 'destination' => 'package.json', 'render' => TRUE];
    $files[] = ['source' => $assets_dir . '/package-lock.json', 'destination' => 'package-lock.json', 'render' => TRUE];
  }

  return $files;
}

/**
 * List the top-level items of a project that the build links as the extension.
 *
 * The build directory and the 'vendor' directory, which holds the tooling, are
 * not part of the extension, and 'glob()' leaves out names that start with a
 * dot.
 *
 * @param string $root
 *   The project root.
 * @param string $build_dir
 *   The name of the build directory, such as 'build'.
 *
 * @return list<string>
 *   The names of the items, in the order of 'glob()'.
 */
function extension_items(string $root, string $build_dir): array {
  $items = [];

  foreach (glob($root . '/*') ?: [] as $path) {
    $item = basename($path);

    if (!in_array($item, [$build_dir, 'vendor'], TRUE)) {
      $items[] = $item;
    }
  }

  return $items;
}

/**
 * Adapt a file of the tooling to the project.
 *
 * The tooling's files hold the marker blocks of the Eddy template. Blocks of
 * the other extension type are removed, and so is every remaining marker
 * line. A line that names the custom directories of both extension types
 * names only the extension's. The 'your_extension' placeholder becomes the
 * extension's machine name.
 *
 * @param string $file
 *   The name of the file, such as 'phpcs.xml'.
 * @param string $content
 *   The content of the file.
 * @param string $extension_type
 *   The extension type: 'module' or 'theme'.
 * @param string $extension_name
 *   The extension's machine name.
 * @param list<string> $items
 *   The top-level items of the extension that the build links, such as 'js'.
 *   With items, the ESLint scripts name each linked item, because ESLint
 *   walks no symlinked directory and 'cmd.exe' expands no glob. A shell runs
 *   the scripts, so they name the items only while the machine name and every
 *   item name hold just letters, digits, '.', '_' and '-'. Otherwise, and
 *   without items, they name the custom directory of the extension's type by
 *   glob.
 * @param string $php_version
 *   The PHP version that the tools check the extension against, such as
 *   '8.4'. It becomes the 'testVersion' of PHPCS and the PHP set of Rector.
 *
 * @return string
 *   The adapted content.
 */
function render_tool_config(string $file, string $content, string $extension_type, string $extension_name, array $items = [], string $php_version = PHP_FLOOR): string {
  $other_type = $extension_type === 'theme' ? 'EXTENSION_MODULE' : 'EXTENSION_THEME';
  $content = strip_marker_blocks($content, [$other_type]);

  // These lines list both directories, where no marker block fits.
  $dir = 'web/' . ($extension_type === 'theme' ? 'themes' : 'modules') . '/custom';
  $is_safe = static fn(string $name): bool => preg_match('/^[A-Za-z0-9._-]+$/', $name) === 1;
  $named = $items !== [] && $is_safe($extension_name) && count(array_filter($items, $is_safe)) === count($items);
  $eslint_paths = $named ? implode(' ', array_map(static fn(string $item): string => $dir . '/' . $extension_name . '/' . $item, $items)) : $dir . '/*/*';
  $both_dirs = [
    'web/modules/custom/*/* web/themes/custom/*/*' => $eslint_paths,
    '\"web/modules/custom/**/*.css\" \"web/themes/custom/**/*.css\"' => '\"' . $dir . '/**/*.css\"',
    "['web/modules/custom', 'web/themes/custom']" => "['" . $dir . "']",
  ];
  $content = strtr($content, $both_dirs);

  if ($file === 'package.json') {
    $content = str_replace('Drupal module scaffold FE example used for template testing.', 'Provides your_extension functionality.', $content);
  }

  if ($file === 'phpcs.xml') {
    $content = (string) preg_replace('/(<config name="testVersion" value=")[^"]*(")/', '${1}' . $php_version . '${2}', $content);
  }

  if ($file === 'rector.php') {
    $content = (string) preg_replace('/->withPhpSets\(php\d+: TRUE\)/', '->withPhpSets(php' . str_replace('.', '', $php_version) . ': TRUE)', $content);
  }

  return str_replace('your_extension', $extension_name, $content);
}

/**
 * The project's CSpell words, as Drupal.org GitLab CI names the file.
 */
const CSPELL_WORDS_FILE = '.cspell-project-words.txt';

/**
 * Build the CSpell configuration that the tooling supplies to a project.
 *
 * CSpell loads no dictionary file through a configuration outside the
 * project root, so the words of the words file replace the dictionary
 * definition that reads a file of that name.
 *
 * @param string $config_file
 *   The project's or the tooling's '.cspell.json'.
 * @param string $words_file
 *   The project's or the tooling's words file, which may be missing.
 *
 * @return array<mixed>
 *   The configuration, with the words of the file in 'words', 1 per line,
 *   without empty lines and '#' comments.
 */
function cspell_config(string $config_file, string $words_file): array {
  $config = json_decode(file_read_or_fail($config_file), TRUE);

  if (!is_array($config)) {
    FAIL('Unable to decode %s.', $config_file);

    // @codeCoverageIgnoreStart
    return [];
    // @codeCoverageIgnoreEnd
  }

  $definitions = is_array($config['dictionaryDefinitions'] ?? NULL) ? $config['dictionaryDefinitions'] : [];
  $kept = [];
  $removed = [];

  foreach ($definitions as $definition) {
    if (is_array($definition) && is_string($definition['path'] ?? NULL) && basename($definition['path']) === basename($words_file)) {
      $removed[] = $definition['name'] ?? NULL;

      continue;
    }

    $kept[] = $definition;
  }

  $config['dictionaryDefinitions'] = $kept;

  if ($kept === []) {
    unset($config['dictionaryDefinitions']);
  }

  if (is_array($config['dictionaries'] ?? NULL)) {
    $config['dictionaries'] = array_values(array_filter($config['dictionaries'], static fn(mixed $name): bool => !in_array($name, $removed, TRUE)));
  }

  $words = array_filter(array_map(trim(...), explode("\n", file_read($words_file))), static fn(string $word): bool => $word !== '' && !str_starts_with($word, '#'));
  $words = [...array_filter(is_array($config['words'] ?? NULL) ? $config['words'] : [], is_string(...)), ...$words];

  if ($words !== []) {
    $config['words'] = array_values(array_unique($words));
  }

  return $config;
}

/**
 * Remove marker blocks and marker lines from content.
 *
 * A block opens with a line that holds '#;< TOKEN' and closes with a line that
 * holds '#;> TOKEN'. A token matches as a whole word, so 'DEV_PHPCS' leaves a
 * 'DEV_PHPCS_FIXER' block alone.
 *
 * @param string $content
 *   The content.
 * @param list<string> $tokens
 *   The tokens whose blocks are removed with their content.
 *
 * @return string
 *   The content without those blocks and without any line that holds '#;'.
 */
function strip_marker_blocks(string $content, array $tokens): string {
  $open = [];
  $lines = [];

  foreach (explode("\n", $content) as $line) {
    if (preg_match('/#;([<>]) ([A-Z0-9_]+)\b/', $line, $matches) === 1 && in_array($matches[2], $tokens, TRUE)) {
      if ($matches[1] === '<') {
        $open[$matches[2]] = TRUE;
      }
      else {
        unset($open[$matches[2]]);
      }

      continue;
    }

    if ($open === [] && !str_contains($line, '#;')) {
      $lines[] = $line;
    }
  }

  return implode("\n", $lines);
}

// -----------------------------------------------------------------------------
// Node.js.
// -----------------------------------------------------------------------------

/**
 * Get the directory that nvm is installed in.
 *
 * @return string
 *   NVM_DIR from the environment or '.env', or the directory that the nvm
 *   installer defaults to: '$XDG_CONFIG_HOME/nvm', or '$HOME/.nvm' when
 *   XDG_CONFIG_HOME is not set.
 *
 * @see https://github.com/nvm-sh/nvm#installing-and-updating
 */
function nvm_dir(): string {
  $nvm_dir = resolve_env_value('NVM_DIR', '')['value'];

  if ($nvm_dir !== '') {
    return $nvm_dir;
  }

  $config_home = getenv_default('XDG_CONFIG_HOME', '');

  return $config_home === '' ? getenv_default('HOME', '') . '/.nvm' : $config_home . '/nvm';
}

/**
 * Get the prefix that runs a command on the Node.js version of '.nvmrc'.
 *
 * 'nvm' is a shell function that 'nvm.sh' defines, so the prefix loads
 * 'nvm.sh' into the shell that runs the command. 'nvm install' fetches the
 * version when nvm does not have it.
 *
 * Prints a note that reports whether nvm is used, and exports NVM_DIR when it
 * is.
 *
 * @return string
 *   The prefix, or an empty string when the working directory has no '.nvmrc',
 *   nvm is not installed or the tooling runs on Windows.
 */
function nvm_prefix(): string {
  if (!is_file('.nvmrc')) {
    return '';
  }

  // 'nvm.sh' defines a function of a POSIX shell, which 'cmd.exe' cannot
  // load.
  if (is_windows()) {
    NOTE('nvm runs in a POSIX shell only; using the Node.js on PATH, not the version in .nvmrc.');

    return '';
  }

  $nvm_dir = nvm_dir();

  if (!is_file($nvm_dir . '/nvm.sh')) {
    NOTE('nvm is not installed in %s; using the Node.js on PATH, not the version in .nvmrc.', $nvm_dir);

    return '';
  }

  NOTE('Using the Node.js version in .nvmrc with nvm from %s.', $nvm_dir);

  // NVM_DIR may be unset when nvm is in its default directory.
  putenv('NVM_DIR=' . $nvm_dir);

  // Loading 'nvm.sh' runs a silent 'nvm use' that can fail, so its status is
  // ignored.
  return '. "$NVM_DIR/nvm.sh"; { nvm use || nvm install; } && ';
}

// -----------------------------------------------------------------------------
// Cloudflare quick tunnel.
// -----------------------------------------------------------------------------

/**
 * Pattern of a quick tunnel URL.
 *
 * 'cloudflared' logs 'https://api.trycloudflare.com' when the request that
 * creates a quick tunnel fails, so that host is excluded.
 */
const TUNNEL_URL_PATTERN = 'https://(?!api\.)[a-z0-9-]+\.trycloudflare\.com';

const TUNNEL_PID_FILE = LOGS_DIR . '/cloudflared.pid';

const TUNNEL_LOG_FILE = LOGS_DIR . '/cloudflared.log';

/**
 * Expose the webserver through a Cloudflare quick tunnel.
 *
 * A running tunnel is reused while its URL responds. Otherwise a new tunnel
 * is started and its public URL is written to '.env' as TUNNEL_URL. A missing
 * 'cloudflared' binary, a log or PID file that cannot be written, a launch
 * without a PID or a tunnel that publishes no URL is reported without
 * failing, so the webserver stays available locally.
 *
 * @param string $port
 *   The webserver port the tunnel forwards to.
 */
function tunnel_start(string $port): void {
  TASK('Starting the Cloudflare quick tunnel.');

  $pid = tunnel_pid();

  if ($pid !== NULL) {
    $url = tunnel_log_url();

    // A quick tunnel can lose its edge connection while 'cloudflared' keeps
    // running, so a live process does not prove a reachable URL.
    if ($url !== '' && tunnel_forwards_to($pid, $port) && tunnel_responds($url)) {
      dotenv_write_var('TUNNEL_URL', $url);
      PASS('Reusing the tunnel at %s.', $url);

      return;
    }

    NOTE('The running tunnel cannot be reused; stopping it.');
    tunnel_kill($pid);
  }

  $cloudflared = command_path('cloudflared');

  if ($cloudflared === FALSE) {
    // A previous tunnel's URL would otherwise be reported as the site URL.
    tunnel_forget();
    NOTE('cloudflared is not on PATH; skipping the tunnel.');

    return;
  }

  mkdir_or_fail(dirname(TUNNEL_LOG_FILE));

  // Empty the log before the new process starts, so the URL of the previous
  // tunnel cannot be read back as the new one.
  if (file_put_contents(TUNNEL_LOG_FILE, '') === FALSE) {
    tunnel_forget();
    NOTE('Unable to write %s. Continuing without the tunnel.', TUNNEL_LOG_FILE);

    return;
  }

  $url_argument = escapeshellarg('http://localhost:' . $port);

  if (is_windows()) {
    $pid = windows_process_create(sprintf('%s tunnel --url %s --no-autoupdate', escapeshellarg($cloudflared), $url_argument), TUNNEL_LOG_FILE);
  }
  else {
    $pid = (int) trim((string) shell_exec(sprintf('nohup cloudflared tunnel --url %s --no-autoupdate >%s 2>&1 & echo $!', $url_argument, escapeshellarg(TUNNEL_LOG_FILE))));
  }

  if ($pid < 1) {
    tunnel_forget();
    NOTE('Unable to read the cloudflared PID; see %s. Continuing without the tunnel.', TUNNEL_LOG_FILE);

    return;
  }

  if (file_put_contents(TUNNEL_PID_FILE, $pid . "\n") === FALSE) {
    // tunnel_stop() finds the tunnel only through its PID file, so a tunnel
    // without one would stay public after 'eddy-stop'.
    tunnel_kill($pid);
    tunnel_forget();
    NOTE('Unable to write %s. Stopped the tunnel and continuing without it.', TUNNEL_PID_FILE);

    return;
  }

  NOTE('Waiting for the tunnel URL.');
  $url = '';

  for ($i = 0; $i < 30; $i++) {
    $url = tunnel_log_url();

    if ($url !== '') {
      break;
    }

    sleep(1);
  }

  if ($url === '') {
    tunnel_kill($pid);
    tunnel_forget();
    NOTE('The tunnel published no URL; see %s. Continuing without the tunnel.', TUNNEL_LOG_FILE);

    return;
  }

  dotenv_write_var('TUNNEL_URL', $url);
  PASS('Tunnel started at %s.', $url);
}

/**
 * Stop the Cloudflare quick tunnel and forget its URL.
 *
 * Runs whether or not the tunnel is enabled, so a tunnel started before it
 * was disabled is still stopped.
 *
 * @return bool
 *   TRUE when no tunnel runs. FALSE when the process is still running, and the
 *   PID file and the URL are kept, so a later stop finds the tunnel.
 */
function tunnel_stop(): bool {
  $pid = tunnel_pid();

  if ($pid !== NULL) {
    TASK('Stopping the Cloudflare quick tunnel.');
    tunnel_kill($pid);

    // 'cloudflared' drains open requests before it exits, so wait up to 3
    // seconds for it.
    $running = process_running($pid);

    for ($i = 0; $i < 3 && $running; $i++) {
      sleep(1);
      $running = process_running($pid);
    }

    if ($running) {
      tunnel_kill($pid, TRUE);
      sleep(1);

      if (process_running($pid)) {
        FAIL_NO_EXIT('Unable to stop the tunnel. The site stays public while process %d runs.', $pid);

        return FALSE;
      }
    }

    PASS('Tunnel stopped.');
  }

  tunnel_forget();

  return TRUE;
}

/**
 * Add the settings Drupal needs to serve the site through the tunnel.
 *
 * The reverse-proxy settings make Drupal trust the X-Forwarded-* headers that
 * 'cloudflared' sends from the local host, so it detects HTTPS. Only the
 * address and the protocol headers are trusted: a visitor can send an
 * X-Forwarded-Host header, and the Host header already names the tunnel. The
 * trusted-host patterns accept the '*.trycloudflare.com' host and the local
 * webserver hosts, because Drupal rejects every host that no pattern matches
 * once any pattern is set. The settings are appended to 'settings.php' once.
 *
 * @param string $settings_file
 *   The path to the site's 'settings.php'.
 */
function tunnel_write_settings(string $settings_file): void {
  if (!is_file($settings_file)) {
    NOTE('%s not found; skipping the tunnel settings.', $settings_file);

    return;
  }

  $marker = '# Cloudflare quick tunnel settings.';

  if (str_contains(file_read_or_fail($settings_file), $marker)) {
    return;
  }

  TASK('Adding the tunnel settings to %s.', $settings_file);

  $settings = <<<'PHP'
$settings['reverse_proxy'] = TRUE;
$settings['reverse_proxy_addresses'] = ['127.0.0.1', '::1'];
$settings['reverse_proxy_trusted_headers'] = \Symfony\Component\HttpFoundation\Request::HEADER_X_FORWARDED_FOR | \Symfony\Component\HttpFoundation\Request::HEADER_X_FORWARDED_PROTO;
$settings['trusted_host_patterns'][] = '^[a-z0-9-]+\.trycloudflare\.com$';
$settings['trusted_host_patterns'][] = '^localhost$';
$settings['trusted_host_patterns'][] = '^127\.0\.0\.1$';
$settings['trusted_host_patterns'][] = '^0\.0\.0\.0$';
PHP;

  // The installer leaves 'settings.php' read-only.
  $mode = fileperms($settings_file) ?: 0644;
  chmod($settings_file, ($mode & 0777) | 0200);

  file_write_or_fail($settings_file, "\n" . $marker . "\n" . $settings . "\n", FILE_APPEND);

  PASS('Tunnel settings added.');
}

/**
 * Get the PID of the running Cloudflare quick tunnel.
 *
 * @return int|null
 *   The PID from the PID file while it belongs to a running 'cloudflared'
 *   process, or NULL. The process check keeps a recycled PID from being
 *   signalled.
 */
function tunnel_pid(): ?int {
  $pid = trim(file_read(TUNNEL_PID_FILE));

  if (!is_positive_integer($pid)) {
    return NULL;
  }

  return str_contains(process_command((int) $pid), 'cloudflared') ? (int) $pid : NULL;
}

/**
 * Check whether a tunnel process forwards to a webserver port.
 *
 * @param int $pid
 *   The tunnel process ID.
 * @param string $port
 *   The webserver port.
 *
 * @return bool
 *   TRUE when the process was started with '--url http://localhost:<port>'.
 *   The URL may be in double quotes, which the Windows command line keeps.
 */
function tunnel_forwards_to(int $pid, string $port): bool {
  return preg_match('#--url ("?)http://localhost:' . preg_quote($port, '#') . '\1(?:\s|$)#', process_command($pid)) === 1;
}

/**
 * Get the public URL that the tunnel wrote to its log.
 *
 * @return string
 *   The quick tunnel URL, or an empty string while the log holds none.
 */
function tunnel_log_url(): string {
  $log = file_read(TUNNEL_LOG_FILE);

  return preg_match('#' . TUNNEL_URL_PATTERN . '#', $log, $matches) === 1 ? $matches[0] : '';
}

/**
 * Check whether a tunnel URL answers.
 *
 * A 401 or a 403 is the site refusing an anonymous visitor, such as a front
 * page that needs a login, so it counts as an answer.
 *
 * @param string $url
 *   The tunnel URL.
 *
 * @return bool
 *   TRUE when the URL answers with a 2xx, 3xx, 401 or 403 status. Redirects
 *   are not followed.
 */
function tunnel_responds(string $url): bool {
  $options = ['method' => 'HEAD', 'timeout' => 5, 'ignore_errors' => TRUE, 'follow_location' => 0];
  $headers = @get_headers($url, FALSE, stream_context_create(['http' => $options]));

  return is_array($headers) && preg_match('#^HTTP/\S+\s+(?:[23]\d\d|401|403)\b#', $headers[0] ?? '') === 1;
}

/**
 * Terminate a tunnel process with 'kill', or with 'taskkill' on Windows.
 *
 * A process ID below 1 is ignored, because 'kill' signals a whole process
 * group for 0 and negative IDs.
 *
 * On Windows the process is the 'cmd.exe' that runs 'cloudflared', so its
 * whole tree is ended. A console process ignores the close request that
 * 'taskkill' sends without '/F'.
 *
 * @param int $pid
 *   The process ID.
 * @param bool $force
 *   Whether to send SIGKILL, which ends the process without a drain. Windows
 *   always ends it that way.
 */
function tunnel_kill(int $pid, bool $force = FALSE): void {
  if ($pid < 1) {
    return;
  }

  if (is_windows()) {
    passthru(sprintf('taskkill /F /T /PID %d >NUL 2>&1', $pid));

    return;
  }

  passthru(sprintf('kill %s%d >/dev/null 2>&1', $force ? '-9 ' : '', $pid));
}

/**
 * Remove the tunnel's PID file and its URL from '.env'.
 *
 * A TUNNEL_URL that another tunnel tool wrote is kept.
 */
function tunnel_forget(): void {
  if (is_file(TUNNEL_PID_FILE)) {
    unlink(TUNNEL_PID_FILE);
  }

  if (preg_match('#^' . TUNNEL_URL_PATTERN . '$#', dotenv_read()['TUNNEL_URL'] ?? '') === 1) {
    dotenv_unset_var('TUNNEL_URL');
  }
}

// Never run the real quit() function during tests. This also avoids bleeding
// into global namespace when running multiple tests that share the same
// test process.
// Note that this replicates the behaviour of global built-in functions
// like passthru() and exec() which are *not defined in this namespace*. We only
// defined quit() in a namespace because mocking of global functions can only
// be done if they are defined in a namespace.
// @codeCoverageIgnoreStart
if (!function_exists('DrevOps\Eddy\Tooling\quit') && !class_exists('PHPUnit\\Framework\\TestCase')) {

  /**
   * Exit script with given code.
   *
   * Wrapper around exit() to allow mocking in tests since exit() cannot be
   * directly mocked despite being a function in PHP 8.4+.
   *
   * @param int $exit_code
   *   Exit code (0 for success, non-zero for error).
   */
  function quit(int $exit_code = 0): void {
    exit($exit_code);
  }

}
// @codeCoverageIgnoreEnd
