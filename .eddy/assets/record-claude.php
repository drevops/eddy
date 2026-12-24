#!/usr/bin/env php
<?php

/**
 * @file
 * Record Claude Code installing and updating Eddy, as animated SVGs.
 *
 * - install: Claude Code installs Eddy into an empty directory.
 * - update: Claude Code runs the update skill in a project generated from the
 *   release before the latest one. The project holds the update skill of the
 *   working tree in '.claude/skills/'.
 *
 * A session runs for minutes and its output differs on every run, so the
 * recording is condensed to the frames where the screen changes, and each
 * frame plays for a time that grows with how long the screen held it.
 *
 * Dependencies: asciinema 3, expect, node, npm, claude, git, curl, ahoy
 *
 * Environment variables:
 * - SCRIPT_QUIET: Set to '1' to suppress verbose messages.
 * - SCRIPT_RUN_SKIP: Set to '1' to skip running of the script. Useful when
 *   unit-testing or requiring this file from other files.
 * - GITHUB_TOKEN: GitHub API token for the release lookup.
 *
 * Usage:
 * @code
 * php .eddy/assets/record-claude.php
 * php .eddy/assets/record-claude.php update --from=5.4.1
 * php .eddy/assets/record-claude.php install --render
 * @endcode
 *
 * Job names select the sessions, all of them by default. '--from' names the
 * release that the update starts from. '--render' renders the kept
 * recordings again without new sessions.
 */

declare(strict_types=1);

namespace DrevOps\Eddy\Assets\Claude;

use function DrevOps\Eddy\Assets\convert_to_svg;
use function DrevOps\Eddy\Assets\info;
use function DrevOps\Eddy\Assets\install_node_dependencies;
use function DrevOps\Eddy\Assets\join_lines;
use function DrevOps\Eddy\Assets\record_session;
use function DrevOps\Eddy\Assets\remove_dir;
use function DrevOps\Eddy\Assets\run_in_workspace;

$run_skip = getenv('SCRIPT_RUN_SKIP');
putenv('SCRIPT_RUN_SKIP=1');
require_once __DIR__ . '/update-assets.php';
putenv($run_skip === FALSE ? 'SCRIPT_RUN_SKIP' : 'SCRIPT_RUN_SKIP=' . $run_skip);

/**
 * Get the job definitions, in the order they run.
 *
 * - prompt: The request typed into Claude Code.
 * - check: What the session must leave behind, checked after it ends.
 *
 * @return array<string, array{prompt: string, check: string}>
 *   Job definitions keyed by job name.
 */
function get_jobs(): array {
  return [
    'install' => [
      'prompt' => 'Create a Drupal module named Your Extension here with Eddy (https://eddy.drevops.com), with Ahoy. Run the installer yourself.',
      'check' => 'installed',
    ],
    'update' => [
      // The skill runs by name, because the 'AGENTS.md' of an older release
      // points Claude at another copy of the skill.
      'prompt' => '/update-consumer-eddy',
      'check' => 'updated',
    ],
  ];
}

/**
 * The model of the recorded session.
 */
const MODEL = 'sonnet';

/**
 * Silence that ends the recorded session (seconds).
 *
 * Claude Code animates a spinner while it works, so the session goes silent
 * only when it waits for input.
 */
const IDLE_TIME = 120;

/**
 * Longest time the recorded session may run (seconds).
 *
 * A step that keeps printing never goes silent, so the session also ends at
 * this limit.
 */
const MAX_TIME = 3600;

/**
 * The machine name of the recorded project.
 */
const MACHINE_NAME = 'your_extension';

/**
 * The GitHub repository of the Eddy releases.
 */
const RELEASES_URL = 'https://api.github.com/repos/drevops/eddy/releases';

/**
 * Main functionality.
 *
 * @param array<string> $args
 *   The command line arguments: job names, '--from=<release>' and '--render'.
 * @param string $assets_dir
 *   Path to the directory that holds the renderers and receives the SVGs.
 * @param string|null $project_dir
 *   Path to the repository root, or NULL for the root that holds this script.
 */
function main(array $args = [], string $assets_dir = __DIR__, ?string $project_dir = NULL): void {
  $project_dir ??= dirname(__DIR__, 2);
  $options = parse_args($args);
  $casts_dir = $project_dir . '/.artifacts/tmp/eddy-claude-casts';

  info('Eddy - Claude Code Recorder');
  info('===========================');
  info('');

  if (!is_dir($casts_dir)) {
    mkdir($casts_dir, 0755, TRUE);
  }

  // A second run would remove the workspace of the first.
  $lock = fopen($casts_dir . '/.lock', 'c');

  if ($lock === FALSE || !flock($lock, LOCK_EX | LOCK_NB)) {
    throw new \RuntimeException('Another run of the recorder holds ' . $casts_dir . '/.lock');
  }

  if (!$options['render']) {
    check_dependencies(['asciinema', 'expect', 'node', 'npm', 'claude', 'git', 'curl', 'ahoy']);
  }

  // Recording a job clears the GitHub token, which the request may need.
  $update_from = !$options['render'] && in_array('update', $options['jobs'], TRUE) ? $options['from'] ?? release_versions(fetch_releases())['from'] : NULL;

  foreach ($options['jobs'] as $name) {
    $workspace_dir = $project_dir . '/.artifacts/tmp/eddy-claude-' . $name;
    $cast_file = $casts_dir . '/' . $name . '.cast';
    $replacements_file = $casts_dir . '/' . $name . '.replacements.json';

    if (!$options['render']) {
      // The replacements of an earlier recording miss the account of a new
      // one, so a failed recording leaves none to render with.
      if (is_file($replacements_file)) {
        unlink($replacements_file);
      }

      record_job($name, $name === 'update' ? $update_from : NULL, $workspace_dir, $cast_file, $assets_dir);

      // The replacements are kept with the recording, so a later render hides
      // the account that the recording shows.
      $home = (string) getenv('HOME');
      $replacements = [
        'text' => replacements($home, $workspace_dir, read_account($home)),
        'patterns' => replacement_patterns($home, $workspace_dir),
      ];
      file_put_contents($replacements_file, json_encode($replacements, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    }

    foreach ([$cast_file, $replacements_file] as $file) {
      if (!is_file($file)) {
        throw new \RuntimeException('No recording to render: ' . $file);
      }
    }

    install_node_dependencies($assets_dir);

    $condensed_file = $casts_dir . '/' . $name . '.condensed.cast';
    condense_cast($cast_file, $condensed_file, $replacements_file, $assets_dir);
    convert_to_svg($condensed_file, $assets_dir . '/claude-' . $name . '.svg', $assets_dir);

    info('  Rendered: claude-' . $name . '.svg');
    info('');
  }

  info('Done. SVG assets updated in ' . $assets_dir);
}

/**
 * Record 1 session in a new workspace.
 *
 * @param string $name
 *   The job name.
 * @param string|null $from
 *   The release that the update starts from, or NULL for the install.
 * @param string $workspace_dir
 *   Path to the workspace directory, which the recording replaces.
 * @param string $cast_file
 *   Path to write the recording to.
 * @param string $assets_dir
 *   Path to the assets directory, next to the tooling of the working tree.
 *
 * @throws \RuntimeException
 *   When a step fails or the session doesn't finish its job.
 */
function record_job(string $name, ?string $from, string $workspace_dir, string $cast_file, string $assets_dir): void {
  $job = get_jobs()[$name];
  $project = $workspace_dir . '/' . MACHINE_NAME;
  $home = (string) getenv('HOME');

  if ($from !== NULL) {
    info('Starting release: ' . $from);
  }

  remove_dir($workspace_dir);
  mkdir($workspace_dir, 0755, TRUE);

  // An answer left in the environment from a manual update would reach the
  // installer, and a token would reach the commands of the session's project.
  clear_env();
  run_commands($workspace_dir, $from === NULL ? ['mkdir ' . escapeshellarg(MACHINE_NAME)] : project_commands($from, $assets_dir . '/../tooling/skills/update-consumer-eddy/SKILL.md', $assets_dir . '/../installer/verify-release.php'));

  file_put_contents($workspace_dir . '/settings.json', json_encode(claude_settings($home, $workspace_dir), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
  file_put_contents($workspace_dir . '/bashrc', bashrc($workspace_dir . '/settings.json'));
  file_put_contents($workspace_dir . '/' . $name . '.exp', expect_script($project, $workspace_dir . '/bashrc', $job['prompt']));
  chmod($workspace_dir . '/' . $name . '.exp', 0700);

  info('--- Recording: ' . $name . ' ---');

  try {
    record_session($workspace_dir . '/' . $name . '.exp', $cast_file);
    check_session($job['check'], $project);
  }
  finally {
    // The session may build the site and start a browser, which keep running
    // after their workspace is removed.
    if (is_file($project . '/.ahoy.yml')) {
      run_in_workspace($project, 'ahoy stop');
      run_in_workspace($project, 'ahoy browser-stop');
    }
  }

  remove_dir($workspace_dir);
}

/**
 * Parse the command line arguments.
 *
 * @param array<string> $args
 *   The arguments.
 *
 * @return array{jobs: list<string>, from: string|null, render: bool}
 *   The jobs in the order they run, the release that the update starts from,
 *   and whether to only render the kept recordings.
 *
 * @throws \RuntimeException
 *   When an argument is unknown or the release is not a version.
 */
function parse_args(array $args): array {
  $options = ['jobs' => [], 'from' => NULL, 'render' => FALSE];
  $names = array_keys(get_jobs());

  foreach ($args as $arg) {
    if ($arg === '--render') {
      $options['render'] = TRUE;

      continue;
    }

    if (in_array($arg, $names, TRUE)) {
      $options['jobs'][] = $arg;

      continue;
    }

    if (str_starts_with($arg, '--from=')) {
      $from = substr($arg, strlen('--from='));

      if (preg_match('/^\d+\.\d+\.\d+$/', $from) !== 1) {
        throw new \RuntimeException(sprintf("The release '%s' is not an X.Y.Z version.", $from));
      }

      $options['from'] = $from;

      continue;
    }

    throw new \RuntimeException(sprintf("Unknown argument '%s'.", $arg));
  }

  $options['jobs'] = array_values(array_intersect($names, $options['jobs'] === [] ? $names : $options['jobs']));

  return $options;
}

/**
 * Check that the commands the recording runs are installed.
 *
 * @param list<string> $commands
 *   The command names.
 *
 * @throws \RuntimeException
 *   When a command is missing.
 */
function check_dependencies(array $commands): void {
  $missing = array_values(array_filter($commands, static fn(string $command): bool => empty(shell_exec('command -v ' . escapeshellarg($command) . ' 2>/dev/null'))));

  if ($missing !== []) {
    throw new \RuntimeException('Missing required dependencies: ' . implode(', ', $missing));
  }
}

/**
 * Remove the GitHub tokens and the installer's answers from the environment.
 */
function clear_env(): void {
  foreach (['EDDY_GITHUB_TOKEN', 'GITHUB_TOKEN', 'GH_TOKEN'] as $name) {
    putenv($name);
  }

  foreach (array_keys(getenv()) as $name) {
    if (str_starts_with($name, 'INSTALL_')) {
      putenv($name);
    }
  }
}

/**
 * Fetch the published Eddy releases from the GitHub API.
 *
 * @return string
 *   The JSON response.
 *
 * @throws \RuntimeException
 *   When the request fails.
 */
function fetch_releases(): string {
  $headers = ['User-Agent: eddy-claude-recorder', 'Accept: application/vnd.github+json'];
  $token = getenv('GITHUB_TOKEN');

  if (is_string($token) && $token !== '') {
    $headers[] = 'Authorization: Bearer ' . $token;
  }

  $context = stream_context_create(['http' => ['header' => implode("\r\n", $headers), 'timeout' => 30]]);
  $response = @file_get_contents(RELEASES_URL, FALSE, $context);

  if (!is_string($response)) {
    throw new \RuntimeException('Unable to fetch the releases from ' . RELEASES_URL);
  }

  return $response;
}

/**
 * Read the latest release and the release before it.
 *
 * @param string $json
 *   The releases, as the GitHub API lists them, newest first.
 *
 * @return array{from: string, to: string}
 *   The release before the latest one, and the latest one.
 *
 * @throws \RuntimeException
 *   When fewer than 2 releases are published.
 */
function release_versions(string $json): array {
  $releases = json_decode($json, TRUE);
  $versions = [];

  foreach (is_array($releases) ? $releases : [] as $release) {
    if (!is_array($release) || !empty($release['draft']) || !empty($release['prerelease']) || !is_string($release['tag_name'] ?? NULL)) {
      continue;
    }

    $versions[] = $release['tag_name'];
  }

  if (count($versions) < 2) {
    throw new \RuntimeException('Fewer than 2 published releases to update between.');
  }

  return ['from' => $versions[1], 'to' => $versions[0]];
}

/**
 * Build the commands that create the recorded project and its origin.
 *
 * The project starts as a generated project on its first commit, pushed to
 * a local bare repository that stands in for GitHub.
 *
 * @param string $from
 *   The release that generates the project.
 * @param string $skill_file
 *   Path to the update skill to place in the project.
 * @param string $verifier
 *   Path to the script that verifies the signed checksums of a release.
 *
 * @return list<string>
 *   Commands, run in the workspace in order.
 */
function project_commands(string $from, string $skill_file, string $verifier): array {
  $project = escapeshellarg(MACHINE_NAME);
  $release_url = sprintf('https://github.com/drevops/eddy/releases/download/%s/', $from);
  $skill_dir = MACHINE_NAME . '/.claude/skills/update-consumer-eddy';

  // The verifier checks every file that the checksums list.
  $files = ['install.php', sprintf('eddy-%s.tar.gz', $from), 'SHA256SUMS', 'SHA256SUMS.asc'];
  $downloads = array_map(static fn(string $file): string => sprintf('curl -fsSL -o %s %s', escapeshellarg('release/' . $file), escapeshellarg($release_url . $file)), $files);

  return [
    'mkdir release ' . $project,
    ...$downloads,
    sprintf('php %s release', escapeshellarg($verifier)),
    sprintf('cp release/install.php %s', $project),
    sprintf("cd %s && env -u EDDY_GITHUB_TOKEN -u GITHUB_TOKEN -u GH_TOKEN INSTALL_NAME='Your Extension' INSTALL_COMMAND_WRAPPER=ahoy INSTALL_GITHUB_REPOSITORY=your-org/%s php install.php < /dev/null", $project, MACHINE_NAME),
    'git init -q --bare origin.git',
    sprintf('cd %s && git init -q -b 1.x', $project),
    sprintf("cd %s && git config user.name 'Your Name' && git config user.email 'you@example.com' && git config commit.gpgsign false", $project),
    sprintf("cd %s && git add -A && git commit -q -m 'Initial commit.'", $project),
    sprintf('cd %s && git remote add origin ../origin.git && git push -q -u origin 1.x && git remote set-head origin 1.x', $project),
    sprintf('mkdir -p %s && cp %s %s', escapeshellarg($skill_dir), escapeshellarg($skill_file), escapeshellarg($skill_dir . '/SKILL.md')),
  ];
}

/**
 * Run commands in the workspace, stopping at the first that fails.
 *
 * @param string $workspace_dir
 *   Path to the workspace directory.
 * @param list<string> $commands
 *   The commands.
 *
 * @throws \RuntimeException
 *   When a command fails.
 */
function run_commands(string $workspace_dir, array $commands): void {
  foreach ($commands as $command) {
    $result = run_in_workspace($workspace_dir, $command);

    if ($result['exit_code'] !== 0) {
      throw new \RuntimeException(join_lines(sprintf("Command '%s' failed with exit code %d.", $command, $result['exit_code']), $result['output']));
    }
  }
}

/**
 * Build the Claude Code settings of the recorded session.
 *
 * The session loads no memory file of the recording machine: neither the
 * user's nor one in a directory above the workspace.
 *
 * @param string $home
 *   The home directory.
 * @param string $workspace_dir
 *   Path to the workspace directory.
 *
 * @return array<string, mixed>
 *   The settings.
 */
function claude_settings(string $home, string $workspace_dir): array {
  return [
    'claudeMdExcludes' => memory_files($home, $workspace_dir),
    'autoMemoryEnabled' => FALSE,
    'spinnerTipsEnabled' => FALSE,
  ];
}

/**
 * List the memory files that Claude Code would load in a directory.
 *
 * These are the user's 'CLAUDE.md' in '~/.claude', the 'CLAUDE.md',
 * 'CLAUDE.local.md' and '.claude/CLAUDE.md' of every directory above, and the
 * files they import.
 *
 * @param string $home
 *   The home directory.
 * @param string $dir
 *   The directory the session starts in.
 *
 * @return list<string>
 *   Paths to the files that exist.
 */
function memory_files(string $home, string $dir): array {
  $candidates = [$home . '/.claude/CLAUDE.md'];

  for ($parent = dirname($dir); $parent !== dirname($parent); $parent = dirname($parent)) {
    $candidates[] = $parent . '/CLAUDE.md';
    $candidates[] = $parent . '/CLAUDE.local.md';
    $candidates[] = $parent . '/.claude/CLAUDE.md';
  }

  $files = [];

  foreach (array_filter($candidates, is_file(...)) as $file) {
    $files[] = $file;
    $content = (string) file_get_contents($file);
    preg_match_all('/^@(\S+)\s*$/m', $content, $matches);

    foreach ($matches[1] as $import) {
      $path = str_starts_with($import, '~/') ? $home . substr($import, 1) : (str_starts_with($import, '/') ? $import : dirname($file) . '/' . $import);

      if (is_file($path)) {
        $files[] = $path;
      }
    }
  }

  return array_values(array_unique($files));
}

/**
 * Build the shell startup file of the recorded session.
 *
 * The session types 'claude', and the function adds the options that keep
 * the recording machine's configuration out of the session.
 *
 * @param string $settings_file
 *   Path to the settings of the session.
 *
 * @return string
 *   The file content.
 */
function bashrc(string $settings_file): string {
  return implode("\n", [
    "PS1='$ '",
    sprintf('claude() { command claude --setting-sources project --settings %s --model %s --permission-mode acceptEdits --allowedTools Bash "$@"; }', escapeshellarg($settings_file), MODEL),
    '',
  ]);
}

/**
 * Build the expect script that drives the recorded session.
 *
 * @param string $project_dir
 *   Path to the project the session runs in.
 * @param string $rc_file
 *   Path to the shell startup file.
 * @param string $prompt
 *   The request typed into Claude Code.
 *
 * @return string
 *   The script.
 */
function expect_script(string $project_dir, string $rc_file, string $prompt): string {
  $idle_time = IDLE_TIME;
  $max_time = MAX_TIME;

  return <<<EXPECT
#!/usr/bin/env expect

set timeout 120
log_user 1

expect_after {
    eof { puts stderr "The session ended unexpectedly."; exit 1 }
}

# Output that keeps arriving never lets a wait end, so every wait checks the
# deadline.
set deadline [expr {[clock seconds] + {$max_time}}]

proc check_deadline {} {
    global deadline

    if {[clock seconds] > \$deadline} {
        puts stderr "The session ran longer than {$max_time} seconds."
        exit 1
    }
}

proc settle {} {
    set timeout 1
    expect {
        -re {.+} { check_deadline; exp_continue }
        timeout {}
    }
}

# Expect copies the session's output only while it waits in 'expect', so each
# key polls for its echo, which records the echo as it arrives.
proc type_text {text} {
    foreach char [split \$text ""] {
        send -- \$char

        for {set i 0} {\$i < 4} {incr i} {
            sleep 0.025
            expect -timeout 0 -re {.+} {}
        }
    }
}

cd {{$project_dir}}

# A nested Claude Code session refuses to start, the installer reads its
# answers from the environment, and the session runs Bash without asking, so
# it gets no GitHub token.
foreach name [array names env] {
    if {[string match CLAUDE* \$name] || [string match INSTALL_* \$name] || \$name in {EDDY_GITHUB_TOKEN GITHUB_TOKEN GH_TOKEN}} {
        unset env(\$name)
    }
}

set env(TERM) xterm-256color
set env(BASH_SILENCE_DEPRECATION_WARNING) 1
spawn -noecho bash --noprofile --rcfile {{$rc_file}} -i

fconfigure \$spawn_id -encoding binary
fconfigure \$user_spawn_id -encoding binary

expect "\\$ "
settle
type_text {claude}
settle
send "\\r"

# Claude Code draws the space between 2 words as a cursor move, so the
# patterns allow a short sequence between them. The trust dialog shows on the
# first start in a directory, with "No, exit" selected.
set ready 0
expect {
    -re {I.{1,8}trust.{1,8}this.{1,8}folder} { settle; send "\\x1b\\[B"; settle; send "\\r" }
    -re {accept.{1,8}edits.{1,8}on} { set ready 1 }
    timeout { puts stderr "Claude Code did not start."; exit 1 }
}

if {!\$ready} {
    expect {
        -re {accept.{1,8}edits.{1,8}on} {}
        timeout { puts stderr "Claude Code did not start."; exit 1 }
    }
}

settle
type_text {{$prompt}}
settle
send "\\r"

set timeout {$idle_time}

# A write to '.claude/' asks for permission even in the accept edits mode.
# Every dialog ends with "Esc to cancel" and selects its first option, "Yes".
# The footer can arrive in 2 reads, so it is matched against the end of the
# previous read too.
set tail ""
expect {
    -re {.+} {
        check_deadline
        set chunk "\$tail\$expect_out(0,string)"

        if {[regexp {Esc.{1,8}to.{1,8}cancel} \$chunk]} {
            set tail ""
            settle
            send "\\r"
        } else {
            set tail [string range \$chunk end-63 end]
        }

        exp_continue
    }
    timeout {}
}

log_user 0
send "\\x03"
sleep 1
send "\\x03"
set timeout 30
expect "\\$ "
send "exit\\r"
expect eof
exit 0

EXPECT;
}

/**
 * Check that the recorded session finished its job.
 *
 * @param string $check
 *   The check: 'installed' for an installed extension, or 'updated' for an
 *   update commit.
 * @param string $project_dir
 *   Path to the recorded project.
 *
 * @throws \RuntimeException
 *   When the session left no installed extension or no update commit.
 */
function check_session(string $check, string $project_dir): void {
  if ($check === 'installed') {
    if (!is_file($project_dir . '/' . MACHINE_NAME . '.info.yml')) {
      throw new \RuntimeException(sprintf('The session did not install the extension: %s/%s.info.yml is missing.', $project_dir, MACHINE_NAME));
    }

    return;
  }

  $result = run_in_workspace($project_dir, 'git log -1 --format=%s');

  if (preg_match('/^Updated scaffold to \d+\.\d+\.\d+\.$/m', $result['output']) !== 1) {
    throw new \RuntimeException(sprintf("The session did not commit the update. The last commit is '%s'.", trim($result['output'])));
  }
}

/**
 * Read the account that Claude Code shows in its welcome banner.
 *
 * @param string $home
 *   The home directory.
 *
 * @return array<string, string>
 *   The 'displayName', 'emailAddress' and 'organizationName' that are set.
 */
function read_account(string $home): array {
  $config = json_decode((string) @file_get_contents($home . '/.claude.json'), TRUE);
  $account = is_array($config) && is_array($config['oauthAccount'] ?? NULL) ? $config['oauthAccount'] : [];

  return array_filter(array_intersect_key($account, array_flip(['displayName', 'emailAddress', 'organizationName'])), static fn(mixed $value): bool => is_string($value) && $value !== '');
}

/**
 * Get the replacements that keep the recording machine out of the SVG.
 *
 * @param string $home
 *   The home directory.
 * @param string $workspace_dir
 *   Path to the workspace directory.
 * @param array<string, string> $account
 *   The account from 'read_account()'.
 *
 * @return array<string, string>
 *   Replacements keyed by the text to replace, longest first.
 */
function replacements(string $home, string $workspace_dir, array $account): array {
  // Claude Code names its directories for a project after the project's
  // path, with every other character than a letter or a digit as '-'.
  $replacements = [
    $workspace_dir => '/home/user',
    preg_replace('/[^A-Za-z0-9]/', '-', dirname($workspace_dir)) . '-' => '-home-user-',
  ];

  if (strlen($home) > 1) {
    $replacements[$home] = '/home/user';
    $replacements[(string) preg_replace('/[^A-Za-z0-9]/', '-', $home)] = '-home-user';

    if (str_starts_with($workspace_dir, $home . '/')) {
      $replacements['~' . substr($workspace_dir, strlen($home))] = '~';
    }
  }

  $values = [
    'emailAddress' => 'you@example.com',
    'organizationName' => "Your Name's Organization",
    'displayName' => 'Your Name',
  ];

  foreach ($values as $key => $value) {
    if (isset($account[$key])) {
      $replacements[$account[$key]] = $value;
    }
  }

  uksort($replacements, static fn(string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b));

  return $replacements;
}

/**
 * Get the patterns that keep the workspace path out of the SVG.
 *
 * Claude Code shortens a long path in its welcome banner, such as
 * '~/…/eddy/.artifacts/tmp/eddy-claude-update/your_extension', and cuts a long
 * command short with '…', so the literal replacements miss both. The patterns
 * apply after the literal replacements, which turn the home directory into
 * '/home/user'.
 *
 * @param string $home
 *   The home directory.
 * @param string $workspace_dir
 *   Path to the workspace directory.
 *
 * @return array<string, string>
 *   JavaScript regular expressions, keyed by pattern, to their replacements.
 */
function replacement_patterns(string $home, string $workspace_dir): array {
  $parent = dirname($workspace_dir);

  if (strlen($home) > 1 && str_starts_with($parent, $home . '/')) {
    $parent = '/home/user' . substr($parent, strlen($home));
  }

  return [
    '[~/]\S*/' . preg_quote(basename($workspace_dir)) => '~',
    preg_quote($parent) . '/\S*…' => '/home/user/…',
  ];
}

/**
 * Condense a recording to the frames where the screen changes.
 *
 * @param string $cast_file
 *   Path to the recording.
 * @param string $condensed_file
 *   Path to write the condensed recording to.
 * @param string $replacements_file
 *   Path to the JSON replacements.
 * @param string $assets_dir
 *   Path to the directory that holds condense-cast.js.
 *
 * @throws \RuntimeException
 *   When the condenser fails.
 */
function condense_cast(string $cast_file, string $condensed_file, string $replacements_file, string $assets_dir): void {
  $command = sprintf('node %s %s %s %s 2>&1', escapeshellarg($assets_dir . '/condense-cast.js'), escapeshellarg($cast_file), escapeshellarg($condensed_file), escapeshellarg($replacements_file));

  $output = [];
  $exit_code = 0;
  exec($command, $output, $exit_code);

  if ($exit_code !== 0) {
    throw new \RuntimeException(join_lines('Failed to condense the recording: ' . $cast_file, ...$output));
  }
}

// @codeCoverageIgnoreStart
if (getenv('SCRIPT_RUN_SKIP') !== '1') {
  ini_set('display_errors', '1');

  if (PHP_SAPI !== 'cli' || !empty($_SERVER['REMOTE_ADDR'])) {
    print 'This script can only be run from the command line.' . "\n";
    exit(1);
  }

  set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
      return FALSE;
    }

    throw new \ErrorException($message, 0, $severity, $file, $line);
  });

  try {
    $arguments = is_array($_SERVER['argv'] ?? NULL) ? array_values(array_filter($_SERVER['argv'], is_string(...))) : [];
    main(array_slice($arguments, 1));
  }
  catch (\Exception $exception) {
    fwrite(STDERR, 'ERROR: ' . $exception->getMessage() . "\n");
    exit(1);
  }
}
// @codeCoverageIgnoreEnd
