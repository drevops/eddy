#!/usr/bin/env php
<?php

/**
 * @file
 * Generate animated SVG assets from asciinema recordings.
 *
 * Records the install, build, lint and test sessions in a clean workspace and
 * renders each recording as an animated SVG for README.md and the
 * documentation site.
 *
 * A recording is rewritten onto a canonical timeline before it is rendered,
 * so recording the same session twice produces the same SVG.
 *
 * Frames are cut where the session's output defines them, and every gap
 * becomes 1 of 2 fixed durations. Values that change on every run are masked.
 *
 * Dependencies: asciinema 3, expect, node, npm
 *
 * Environment variables:
 * - SCRIPT_QUIET: Set to '1' to suppress verbose messages.
 * - SCRIPT_KEEP_CASTS: Set to '1' to keep the recordings for inspection.
 * - SCRIPT_RUN_SKIP: Set to '1' to skip running of the script. Useful when
 *   unit-testing or requiring this file from other files.
 *
 * Usage:
 * @code
 * php .eddy/assets/update-assets.php
 * php .eddy/assets/update-assets.php lint
 * php .eddy/assets/update-assets.php install --version=5.8.0
 * @endcode
 *
 * Passing 1 or more asset names (install, build, lint, test) renders only
 * those assets. Every recording up to the last named one still runs, because
 * each recording prepares the workspace for the next.
 *
 * The install recording runs the installer of the latest release. With
 * '--version', it runs an installer built from the committed HEAD as that
 * version, so the demo of a release can be recorded before its tag.
 */

declare(strict_types=1);

namespace DrevOps\Eddy\Assets;

/**
 * Terminal width (columns).
 */
const TERMINAL_COLS = 80;

/**
 * Terminal height (rows).
 */
const TERMINAL_ROWS = 24;

/**
 * Delay between typed characters (seconds).
 *
 * Each keystroke is drawn before the next one arrives, so a widget redraws
 * once per character.
 */
const TYPE_DELAY = 0.1;

/**
 * Silence that ends a settle in the expect scripts (seconds).
 *
 * The scripts wait for this silence before every deliberate key, so the key's
 * redraw arrives well after the output before it.
 */
const SETTLE_TIME = 1;

/**
 * Gap below which a redraw continues the previous step (seconds).
 *
 * The value is well above the gaps within a burst of output and well below
 * SETTLE_TIME.
 */
const MERGE_WINDOW = 0.5;

/**
 * Rendered gap between frames within a step (seconds).
 *
 * Typing and command output play back at this speed.
 */
const FRAME_DELAY = 0.1;

/**
 * Rendered gap before each step (seconds).
 */
const STEP_DELAY = 1.0;

/**
 * Rendered pause on the last frame before the animation loops (seconds).
 */
const END_PAUSE = 3.0;

/**
 * The port of the GitHub API stub that the install recording talks to.
 */
const GITHUB_STUB_PORT = 8971;

/**
 * The files of the GitHub API stub's process ID and output, in the workspace.
 */
const GITHUB_STUB_PID = 'vendor/.eddy-assets/github-api-stub.pid';
const GITHUB_STUB_LOG = 'vendor/.eddy-assets/github-api-stub.log';

/**
 * The installation command that the documentation gives.
 */
const INSTALL_COMMAND = 'curl -fsSL https://eddy.drevops.com/install > install.php && php install.php';

/**
 * The empty directory that the install recording runs in, in the workspace.
 */
const INSTALL_DIR = 'your_extension';

/**
 * The assets of the latest release.
 */
const RELEASE_URL = 'https://github.com/drevops/eddy/releases/latest/download/';

/**
 * The URL of a release's template archive, with the version as the argument.
 */
const RELEASE_ARCHIVE_URL = 'https://github.com/drevops/eddy/releases/download/%1$s/eddy-%1$s.tar.gz';

/**
 * The directory of the release assets, in the workspace.
 */
const RELEASE_DIR = 'vendor/.eddy-assets/release';

/**
 * The directory of the installer source of a built release, in the workspace.
 */
const INSTALLER_DIR = 'vendor/.eddy-assets/installer';

/**
 * The directory of the install recording's own commands, in the workspace.
 */
const BIN_DIR = 'vendor/.eddy-assets/bin';

/**
 * Get all job definitions, in the order they run.
 *
 * Each recording runs in the workspace the previous ones left: install sets
 * up the extension, and build assembles the codebase for lint and test.
 *
 * - command: The command typed at the shell prompt.
 * - dir: Directory in the workspace that the command runs in, or the
 *   workspace itself when unset.
 * - frames: 'redraws' to cut a frame where a widget redraws, or 'lines' to
 *   cut a frame after every line of output.
 * - path: Directory in the workspace that comes first in the PATH of the
 *   recorded shell.
 * - unset: Environment variables that the recorded shell doesn't get.
 * - env: Environment variables for the recorded shell.
 * - steps: Expect statements that answer the command's prompts.
 * - timeout: Seconds to wait for each prompt and for the command to end.
 * - prepare: Command run in the workspace before the recording.
 * - cleanup: Command run in the workspace after the last recording.
 *
 * @param bool $has_release
 *   Whether the workspace already holds the release that the install recording
 *   runs. Otherwise the job downloads the latest one.
 *
 * @return array<string, array{command: string, dir?: string, frames: string, path?: string, unset?: list<string>, env?: array<string, string>, steps?: string, timeout?: int, prepare?: string, cleanup?: string}>
 *   Job definitions keyed by asset name.
 */
function get_jobs(bool $has_release = FALSE): array {
  return [
    'install' => [
      // The installer of a release downloads its own template into an empty
      // directory, as it does for a user.
      'command' => INSTALL_COMMAND,
      'dir' => INSTALL_DIR,
      'frames' => 'redraws',
      'path' => BIN_DIR,
      'unset' => ['GITHUB_TOKEN', 'GH_TOKEN'],
      // The GitHub questions show only with a token, and the stub answers
      // their requests, so the recording changes nothing on GitHub.
      'env' => ['EDDY_GITHUB_TOKEN' => 'demo', 'INSTALL_GITHUB_API_URL' => 'http://127.0.0.1:' . GITHUB_STUB_PORT],
      'steps' => install_steps(),
      'timeout' => 120,
      'prepare' => 'mkdir ' . INSTALL_DIR . ' && ' . ($has_release ? '' : release_download() . ' && ') . github_stub_start(),
      'cleanup' => github_stub_stop(),
    ],
    'build' => [
      'command' => 'ahoy build',
      'frames' => 'lines',
      'env' => ['WEBSERVER_HOST' => '127.0.0.1'],
      'prepare' => install_template(),
      'cleanup' => 'ahoy stop',
    ],
    'lint' => [
      'command' => 'ahoy lint',
      'frames' => 'lines',
      // Without CI, tools draw progress and status lines, and how many they
      // draw depends on timing. CI also turns colors off, so FORCE_COLOR
      // turns them back on.
      'env' => ['CI' => 'true', 'FORCE_COLOR' => '1'],
    ],
    'test' => [
      'command' => 'ahoy test',
      'frames' => 'lines',
      'env' => ['CI' => 'true', 'FORCE_COLOR' => '1'],
      // 'ahoy test' reuses a running browser, so the recording shows the test
      // run rather than the browser start-up.
      'prepare' => 'ahoy browser-start',
      'cleanup' => 'ahoy browser-stop',
    ],
  ];
}

/**
 * Build the command that downloads and verifies the latest release.
 *
 * The recorded command pipes 'curl' into a file and runs it, so a 'curl' that
 * prints the verified installer stands in for the download.
 *
 * @return string
 *   The command, run in the workspace.
 */
function release_download(): string {
  $dir = escapeshellarg(RELEASE_DIR);
  $curl = escapeshellarg(BIN_DIR . '/curl');
  $url = escapeshellarg(RELEASE_URL);

  // The verifier checks every file that the checksums list, so the template
  // archive is downloaded too. Its name holds the version.
  return sprintf('mkdir -p %s %s && for file in install.php SHA256SUMS SHA256SUMS.asc; do curl -fsSL -o %s/"$file" %s"$file" || exit 1; done', $dir, escapeshellarg(BIN_DIR), $dir, $url)
    . sprintf(' && archive="$(grep -oE \'eddy-[0-9A-Za-z.-]+[.]tar[.]gz$\' %1$s/SHA256SUMS)" && curl -fsSL -o %1$s/"$archive" %2$s"$archive"', $dir, $url)
    . sprintf(' && php %s %s', escapeshellarg(__DIR__ . '/../installer/verify-release.php'), $dir)
    . sprintf(' && printf \'%%s\n\' \'#!/bin/sh\' \'exec cat "${0%%/*}/../%s/install.php"\' > %s && chmod 0755 %s', basename(RELEASE_DIR), $curl, $curl);
}

/**
 * Build a release from the committed HEAD for the install recording.
 *
 * The archive and the installer are built the way 'eddy-release.yml' builds
 * them. The archive isn't published, so a 'php' that runs the installer with
 * 'release-stub.php' answers the download of its URL with the local archive.
 *
 * @param string $project_dir
 *   Path to the project root.
 * @param string $workspace_dir
 *   Path to the workspace directory.
 * @param string $version
 *   The version of the release, such as '5.8.0'.
 *
 * @throws \RuntimeException
 *   When a build command fails.
 */
function build_release(string $project_dir, string $workspace_dir, string $version): void {
  $release_dir = $workspace_dir . '/' . RELEASE_DIR;
  $installer_dir = $workspace_dir . '/' . INSTALLER_DIR;
  $bin_dir = $workspace_dir . '/' . BIN_DIR;
  $archive = $release_dir . '/eddy-' . $version . '.tar.gz';
  $url = sprintf(RELEASE_ARCHIVE_URL, $version);

  foreach ([$release_dir, $installer_dir, $bin_dir] as $dir) {
    mkdir($dir, 0755, TRUE);
  }

  info('Building the installer of ' . $version . '...');

  run_or_fail($workspace_dir, sprintf('git -C %s archive --format=tar.gz --prefix=%s --output=%s HEAD', escapeshellarg($project_dir), escapeshellarg('eddy-' . $version . '/'), escapeshellarg($archive)));
  run_or_fail($workspace_dir, sprintf('git -C %s archive HEAD:.eddy/installer | tar -x -C %s', escapeshellarg($project_dir), escapeshellarg($installer_dir)));

  $box = json_decode((string) @file_get_contents($installer_dir . '/box.json'), TRUE);

  if (!is_array($box)) {
    throw new \RuntimeException('Failed to export the installer: box.json is missing or invalid.');
  }

  $box['replacements'] = [
    'eddy-version' => $version,
    'eddy-template-archive-url' => $url,
    'eddy-template-archive-sha256' => (string) hash_file('sha256', $archive),
  ];
  file_put_contents($installer_dir . '/box.json', json_encode($box, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

  run_or_fail($workspace_dir, sprintf('composer --working-dir=%s install --no-interaction --no-dev', escapeshellarg($installer_dir)));
  run_or_fail($workspace_dir, sprintf('composer --working-dir=%s build', escapeshellarg($installer_dir)));
  run_or_fail($workspace_dir, sprintf('cp %s %s', escapeshellarg($installer_dir . '/build/install.php'), escapeshellarg($release_dir . '/install.php')));

  $php = sprintf('RELEASE_STUB_URL=%s RELEASE_STUB_FILE=%s exec %s -d %s "$@"', escapeshellarg($url), escapeshellarg($archive), escapeshellarg(PHP_BINARY), escapeshellarg('auto_prepend_file=' . __DIR__ . '/release-stub.php'));

  foreach (['curl' => sprintf('exec cat %s', escapeshellarg($release_dir . '/install.php')), 'php' => $php] as $name => $command) {
    file_put_contents($bin_dir . '/' . $name, "#!/bin/sh\n" . $command . "\n");
    chmod($bin_dir . '/' . $name, 0755);
  }
}

/**
 * Build the command that starts the GitHub API stub of the install recording.
 *
 * The command records the process ID of the server, then waits until that
 * process answers with the stub's own response. Another listener on the port
 * fails the start, with the server's output.
 *
 * @return string
 *   The command, run in the workspace.
 */
function github_stub_start(): string {
  $pid = escapeshellarg(GITHUB_STUB_PID);
  $log = escapeshellarg(GITHUB_STUB_LOG);
  $url = escapeshellarg(sprintf('http://127.0.0.1:%d/user', GITHUB_STUB_PORT));

  // The braces keep the workspace directory for the whole command, and the
  // redirects leave the server holding none of the generator's pipes.
  return sprintf('{ php -S 127.0.0.1:%d %s < /dev/null > %s 2>&1 & echo $! > %s; } && ', GITHUB_STUB_PORT, escapeshellarg(__DIR__ . '/github-api-stub.php'), $log, $pid)
    . sprintf('for attempt in 1 2 3 4 5 6 7 8 9 10; do sleep 0.5; kill -0 "$(cat %1$s)" 2>/dev/null || break; curl -fs %2$s | grep -q your-org && exit 0; done; ', $pid, $url)
    . sprintf('cat %s; exit 1', $log);
}

/**
 * Build the command that installs the exported template in the workspace.
 *
 * The recordings after the install one show the template of the exported
 * commit, so the workspace holds it installed with the answers that the
 * install recording gives. The GitHub setup is left out, since it changes no
 * file apart from the README badges, which name the same repository.
 *
 * @return string
 *   The command, run in the workspace.
 */
function install_template(): string {
  return sprintf("rm -rf %s && env -u EDDY_GITHUB_TOKEN -u INSTALL_GITHUB_API_URL INSTALL_NAME='Your Extension' INSTALL_COMMAND_WRAPPER=ahoy INSTALL_GITHUB=false INSTALL_GITHUB_REPOSITORY=your-org/your_extension php install.php < /dev/null", escapeshellarg(INSTALL_DIR));
}

/**
 * Build the command that stops the GitHub API stub of the install recording.
 *
 * Only the process that the start recorded is stopped.
 *
 * @return string
 *   The command, run in the workspace.
 */
function github_stub_stop(): string {
  $pid = escapeshellarg(GITHUB_STUB_PID);

  return sprintf('if [ -f %1$s ]; then kill "$(cat %1$s)" 2>/dev/null; rm -f %1$s; fi; true', $pid);
}

/**
 * Get the expect statements that answer the installation prompts.
 *
 * @return string
 *   Expect statements, run after the command is typed.
 */
function install_steps(): string {
  return <<<'EXPECT'
expect "Extension name"
settle
type_text "Your Extension"
press "\r"

# Text: Machine name - keep the default, which the installer derives from the
# extension name.
expect "Machine name"
press "\r"

# Select: Extension type - "Module" is pre-selected.
expect "Extension type"
press "\r"

# Multi-select: Target Drupal versions - keep the pre-checked majors.
expect "Target Drupal versions"
press "\r"

# Multi-select: Command wrapper - check the focused "Ahoy".
expect "Command wrapper"
press " "
press "\r"

# Multi-select: Tools - keep every pre-checked tool.
expect "Tools"
press "\r"

# Confirm: Automerge Renovate updates - accept the default "Yes".
expect "Automerge Renovate updates"
press "\r"

# Text: Minimum release age - keep the default.
expect "Minimum release age"
press "\r"

# Confirm: Keep example lifecycle scripts - accept the default "No".
expect "Keep example lifecycle scripts"
press "\r"

# Confirm: Add a dev container - accept the default "No".
expect "Add a dev container"
press "\r"

# Confirm: Keep AI agent files - accept the default "Yes".
expect "Keep AI agent files"
press "\r"

# Text: Security contact email - keep the empty default.
expect "Security contact email"
press "\r"

# Confirm: Configure the GitHub repository - "Yes". The stub GitHub API
# answers for a repository that exists, so the creation questions don't show.
expect "Configure the GitHub repository"
press "y"
press "\r"

# Text: GitHub repository - keep the default, the token's login and the
# machine name.
expect "GitHub repository"
press "\r"

# Multi-select: Repository settings - keep every pre-checked setting.
expect "Repository settings"
press "\r"

# Confirm: Delete labels not in the list - accept the default "No".
expect "Delete labels not in the list"
press "\r"

expect "Remove this script"
press "y"
press "\r"

expect "Proceed"
press "y"
press "\r"
EXPECT;
}

/**
 * Main functionality.
 *
 * @param array<string> $args
 *   The command line arguments: asset names to render, such as 'install', and
 *   '--version=<version>'. Without names, every asset is rendered.
 * @param string $assets_dir
 *   Path to the directory that holds svg-term-render.js and receives the SVG
 *   files.
 * @param string|null $project_dir
 *   Path to the repository root that the workspace is exported from, or NULL
 *   for the root that holds this script.
 */
function main(array $args = [], string $assets_dir = __DIR__, ?string $project_dir = NULL): void {
  $project_dir ??= dirname(__DIR__, 2);
  $recordings_dir = $project_dir . '/.artifacts/tmp/asciinema';

  info('Eddy - Asset Generator');
  info('======================');
  info('');

  ['only' => $only, 'version' => $version] = parse_args(array_values($args));

  $jobs = get_jobs($version !== NULL);
  ['run' => $run, 'render' => $render] = resolve_jobs(array_keys($jobs), $only);

  check_dependencies();
  install_node_dependencies($assets_dir);

  remove_dir($recordings_dir);
  mkdir($recordings_dir, 0755, TRUE);

  $workspace_dir = create_workspace($project_dir);

  info('Workspace: ' . $workspace_dir);
  info('');

  $cleanups = [];

  try {
    $tooling_env = prepare_tooling($project_dir, $workspace_dir);

    if ($version !== NULL) {
      build_release($project_dir, $workspace_dir, $version);
    }

    foreach ($run as $name) {
      $job = $jobs[$name];
      $job['env'] = [...$tooling_env, ...($job['env'] ?? [])];

      info('--- Recording: ' . $name . ' ---');

      if (isset($job['cleanup'])) {
        $cleanups[] = $job['cleanup'];
      }

      if (isset($job['prepare'])) {
        $result = run_in_workspace($workspace_dir, $job['prepare']);

        if ($result['exit_code'] !== 0) {
          throw new \RuntimeException(sprintf("Preparing '%s' failed:\n%s", $name, $result['output']));
        }
      }

      $expect_script = $recordings_dir . '/' . $name . '.exp';
      $cast_file = $recordings_dir . '/' . $name . '.cast';

      create_expect_script($expect_script, $workspace_dir, $job);

      try {
        record_session($expect_script, $cast_file);
      }
      catch (\RuntimeException $exception) {
        throw new \RuntimeException(sprintf("Recording '%s' failed. %s", $name, $exception->getMessage()), 0, $exception);
      }

      if (in_array($name, $render, TRUE)) {
        $canonical_file = $recordings_dir . '/' . $name . '.canonical.cast';
        $canonical = canonicalize_cast((string) file_get_contents($cast_file), $job['command'], $job['frames'], path_replacements($workspace_dir));
        file_put_contents($canonical_file, $canonical);
        convert_to_svg($canonical_file, $assets_dir . '/' . $name . '.svg', $assets_dir);
        info('  Rendered: ' . $name . '.svg');
      }

      info('  Done: ' . $name);
      info('');
    }
  }
  catch (\Exception $exception) {
    throw new \RuntimeException($exception->getMessage() . "\n" . 'Recordings kept in ' . $recordings_dir, 0, $exception);
  }
  finally {
    // The webserver and the browser keep running after their workspace is
    // removed unless they are stopped first. A failure is reported, not
    // thrown: a throw from 'finally' replaces any exception already thrown
    // from the 'try'.
    foreach (run_cleanups($workspace_dir, $cleanups) as $failure) {
      fwrite(STDERR, 'WARNING: ' . $failure . "\n");
    }

    info('Cleaning up workspace: ' . $workspace_dir);
    remove_dir($workspace_dir);
  }

  if (getenv('SCRIPT_KEEP_CASTS') === '1') {
    info('Keeping recordings: ' . $recordings_dir);
  }
  else {
    remove_dir($recordings_dir);
  }

  info('');
  info('Done. SVG assets updated in ' . $assets_dir);
}

/**
 * Read the command line arguments.
 *
 * @param list<string> $args
 *   The arguments.
 *
 * @return array{only: list<string>, version: string|null}
 *   The asset names, and the version to build the installer as, or NULL to
 *   record the latest release.
 *
 * @throws \RuntimeException
 *   When an option is unknown or the version is not a version.
 */
function parse_args(array $args): array {
  $only = [];
  $version = NULL;

  foreach ($args as $arg) {
    if (!str_starts_with($arg, '-')) {
      $only[] = $arg;

      continue;
    }

    if (!str_starts_with($arg, '--version=')) {
      throw new \RuntimeException('Unknown option: ' . $arg);
    }

    $version = substr($arg, strlen('--version='));

    if (preg_match('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/D', $version) !== 1) {
      throw new \RuntimeException(sprintf("'%s' is not a version, such as 5.8.0 or 5.8.0-rc.1.", $version));
    }
  }

  return ['only' => $only, 'version' => $version];
}

/**
 * Resolve which recordings run and which of them are rendered.
 *
 * Each recording prepares the workspace for the next, so every recording up
 * to the last requested one runs. Only the requested ones are rendered.
 *
 * @param list<string> $names
 *   All job names, in the order they run.
 * @param list<string> $only
 *   Requested job names. When empty, every job runs and is rendered.
 *
 * @return array{run: list<string>, render: list<string>}
 *   Job names to run and job names to render, in the order they run.
 *
 * @throws \RuntimeException
 *   When a requested name is not a job.
 */
function resolve_jobs(array $names, array $only): array {
  if ($only === []) {
    return ['run' => $names, 'render' => $names];
  }

  $unknown = array_diff($only, $names);

  if ($unknown !== []) {
    throw new \RuntimeException('Unknown asset(s): ' . implode(', ', $unknown));
  }

  $last = max(array_map(static fn(string $name): int => (int) array_search($name, $names, TRUE), $only));
  $run = array_slice($names, 0, $last + 1);

  return ['run' => $run, 'render' => array_values(array_intersect($run, $only))];
}

/**
 * Run a command in the workspace without recording it.
 *
 * @param string $workspace_dir
 *   Path to the workspace directory.
 * @param string $command
 *   The command to run.
 *
 * @return array{exit_code: int, output: string}
 *   The exit code and combined output.
 */
function run_in_workspace(string $workspace_dir, string $command): array {
  $command = sprintf('cd %s && %s 2>&1', escapeshellarg($workspace_dir), $command);

  $output = [];
  $exit_code = 0;
  exec($command, $output, $exit_code);

  return [
    'exit_code' => $exit_code,
    'output' => implode("\n", $output),
  ];
}

/**
 * Run a command in the workspace and stop on a failure.
 *
 * @param string $workspace_dir
 *   Path to the workspace directory.
 * @param string $command
 *   The command to run.
 *
 * @throws \RuntimeException
 *   When the command fails.
 */
function run_or_fail(string $workspace_dir, string $command): void {
  $result = run_in_workspace($workspace_dir, $command);

  if ($result['exit_code'] !== 0) {
    throw new \RuntimeException(join_lines(sprintf("'%s' failed with exit code %d.", $command, $result['exit_code']), $result['output']));
  }
}

/**
 * Run cleanup commands in the workspace, last registered first.
 *
 * A failed command does not stop the ones after it.
 *
 * @param string $workspace_dir
 *   Path to the workspace directory.
 * @param list<string> $cleanups
 *   Commands in the order they were registered.
 *
 * @return list<string>
 *   A message for each command that failed, in the order they ran.
 */
function run_cleanups(string $workspace_dir, array $cleanups): array {
  $failures = [];

  foreach (array_reverse($cleanups) as $cleanup) {
    $result = run_in_workspace($workspace_dir, $cleanup);

    if ($result['exit_code'] !== 0) {
      $failures[] = join_lines(sprintf("Cleanup '%s' failed with exit code %d.", $cleanup, $result['exit_code']), $result['output']);
    }
  }

  return $failures;
}

/**
 * Check that all required dependencies are installed.
 */
function check_dependencies(): void {
  $deps = ['asciinema', 'expect', 'node', 'npm'];
  $missing = [];

  foreach ($deps as $dep) {
    if (empty(shell_exec('which ' . escapeshellarg($dep) . ' 2>/dev/null'))) {
      $missing[] = $dep;
    }
  }

  if ($missing !== []) {
    throw new \RuntimeException('Missing required dependencies: ' . implode(', ', $missing));
  }

  info('All dependencies found.');
}

/**
 * Install Node.js dependencies for svg-term rendering.
 *
 * @param string $assets_dir
 *   Path to the assets directory containing svg-term-render.js.
 */
function install_node_dependencies(string $assets_dir): void {
  info('Installing svg-term Node.js dependency...');

  $node_modules = $assets_dir . '/node_modules';

  if (is_dir($node_modules . '/svg-term')) {
    info('svg-term already installed.');

    return;
  }

  $command = sprintf('npm install --ignore-scripts --prefix %s svg-term@1.3.1 2>&1', escapeshellarg($assets_dir));
  $output = shell_exec($command);

  if (!is_dir($node_modules . '/svg-term')) {
    throw new \RuntimeException('Failed to install svg-term: ' . (is_string($output) ? $output : 'unknown error'));
  }

  info('svg-term installed.');
}

/**
 * Create a temporary workspace by exporting the current git tree.
 *
 * The export holds no installer, so the workspace gets the installer that
 * '.eddy/installer/build/install.php' holds in the project.
 *
 * @param string $project_dir
 *   Path to the project root.
 *
 * @return string
 *   Path to the temporary workspace directory.
 */
function create_workspace(string $project_dir): string {
  $workspace_dir = sys_get_temp_dir() . '/eddy-assets-' . bin2hex(random_bytes(6));
  mkdir($workspace_dir, 0755, TRUE);

  info('Exporting current branch to workspace...');

  $command = sprintf(
    'cd %s && git archive HEAD | tar -x -C %s 2>&1',
    escapeshellarg($project_dir),
    escapeshellarg($workspace_dir)
  );

  $output = shell_exec($command);

  if (!file_exists($workspace_dir . '/your_extension.info.yml')) {
    throw new \RuntimeException('Failed to export git archive: ' . (is_string($output) ? $output : 'unknown error'));
  }

  $installer = $project_dir . '/.eddy/installer/build/install.php';

  if (!file_exists($installer)) {
    throw new \RuntimeException(sprintf('%s is missing. Build it with "composer --working-dir=.eddy/tests build-installer".', $installer));
  }

  copy($installer, $workspace_dir . '/install.php');

  return $workspace_dir;
}

/**
 * Serve the tooling of the exported commit to Composer in the recordings.
 *
 * A recorded build installs the tooling as a new project does, from the
 * newest release. The tooling of the commit is offered as the release that
 * '.eddy/tooling-version' names, so the recordings show the tooling the
 * template ships with, before that release is published.
 *
 * The tooling and a Composer home go into 'vendor/' of the workspace, which
 * 'assemble' and the linters leave out. The home keeps the global
 * configuration, credentials and cache.
 *
 * @param string $project_dir
 *   Path to the project root.
 * @param string $workspace_dir
 *   Path to the workspace directory.
 *
 * @return array<string, string>
 *   The environment variables that point Composer at the home.
 */
function prepare_tooling(string $project_dir, string $workspace_dir): array {
  $tooling_dir = $workspace_dir . '/vendor/.eddy-assets/tooling';
  $home_dir = $workspace_dir . '/vendor/.eddy-assets/composer';

  mkdir($tooling_dir, 0755, TRUE);
  // The home receives the global credentials, and the system temp directory
  // can be shared with other users.
  mkdir($home_dir, 0700, TRUE);

  info('Exporting the tooling to workspace...');

  $output = shell_exec(sprintf('cd %s && git archive HEAD:.eddy/tooling | tar -x -C %s 2>&1', escapeshellarg($project_dir), escapeshellarg($tooling_dir)));

  if (!file_exists($tooling_dir . '/composer.json')) {
    throw new \RuntimeException('Failed to export the tooling: ' . (is_string($output) ? $output : 'unknown error'));
  }

  $version = tooling_version((string) @file_get_contents($project_dir . '/.eddy/tooling-version'));
  $global_home = trim((string) shell_exec('composer config --global home 2>/dev/null'));
  $cache_dir = trim((string) shell_exec('composer config --global cache-dir 2>/dev/null'));

  $config = $global_home === '' ? NULL : json_decode((string) @file_get_contents($global_home . '/config.json'), TRUE);
  file_put_contents($home_dir . '/config.json', json_encode(tooling_composer_config(is_array($config) ? $config : [], $tooling_dir, $version), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

  if ($global_home !== '' && is_file($global_home . '/auth.json')) {
    copy($global_home . '/auth.json', $home_dir . '/auth.json');
    chmod($home_dir . '/auth.json', 0600);
  }

  return array_filter(['COMPOSER_HOME' => $home_dir, 'COMPOSER_CACHE_DIR' => $cache_dir], static fn(string $value): bool => $value !== '');
}

/**
 * Read the tooling version that a constraint starts from.
 *
 * @param string $constraint
 *   The constraint, such as '~1.4.0'.
 *
 * @return string
 *   The version, such as '1.4.0'.
 *
 * @throws \RuntimeException
 *   When the constraint names no 'X.Y.Z' version.
 */
function tooling_version(string $constraint): string {
  if (preg_match('/^\s*[~^]?v?(\d+\.\d+\.\d+)\s*$/', $constraint, $matches) !== 1) {
    throw new \RuntimeException(sprintf("Unable to read a tooling version from '%s' in .eddy/tooling-version.", trim($constraint)));
  }

  return $matches[1];
}

/**
 * Add a local copy of the tooling to a global Composer configuration.
 *
 * @param array<string, mixed> $config
 *   The decoded global 'config.json'.
 * @param string $tooling_dir
 *   Path to the copy of the tooling.
 * @param string $version
 *   The version that the copy is offered as.
 *
 * @return array<string, mixed>
 *   The configuration, with the copy as its first repository.
 */
function tooling_composer_config(array $config, string $tooling_dir, string $version): array {
  $repositories = isset($config['repositories']) && is_array($config['repositories']) ? array_values($config['repositories']) : [];

  // The first repository that holds a package is the only one Composer reads
  // it from, so Packagist's releases don't compete with the copy.
  $repository = [
    'type' => 'path',
    'url' => $tooling_dir,
    'options' => ['symlink' => FALSE, 'versions' => ['drevops/eddy-tooling' => $version]],
  ];
  $config['repositories'] = [$repository, ...$repositories];

  return $config;
}

/**
 * Create the expect script that drives a recording.
 *
 * The script types the job's command at a shell prompt, answers its prompts
 * and exits the shell with the command's exit code. The exit is not
 * recorded, so the recording ends on the prompt the command returns to.
 *
 * @param string $path
 *   Path to write the expect script to.
 * @param string $workspace_dir
 *   Path to the workspace the command runs in.
 * @param array{command: string, dir?: string, path?: string, unset?: list<string>, env?: array<string, string>, steps?: string, timeout?: int} $job
 *   The job definition.
 */
function create_expect_script(string $path, string $workspace_dir, array $job): void {
  $run_dir = isset($job['dir']) ? $workspace_dir . '/' . $job['dir'] : $workspace_dir;
  $env = isset($job['path']) ? sprintf('set env(PATH) [join [list {%s/%s} $env(PATH)] :]', $workspace_dir, $job['path']) . "\n" : '';

  foreach ($job['unset'] ?? [] as $name) {
    $env .= sprintf('unset -nocomplain env(%s)', $name) . "\n";
  }

  foreach ($job['env'] ?? [] as $name => $value) {
    $env .= sprintf('set env(%s) {%s}', $name, $value) . "\n";
  }

  $command = $job['command'];
  $steps = $job['steps'] ?? '';
  $timeout = $job['timeout'] ?? 600;
  $settle_time = SETTLE_TIME;
  $type_delay = TYPE_DELAY;

  $content = <<<EXPECT
#!/usr/bin/env expect

set timeout {$timeout}
log_user 1

expect_after {
    timeout { puts stderr "Timed out waiting for the session."; exit 1 }
    eof { puts stderr "The session ended unexpectedly."; exit 1 }
}

# Expect copies the session's output only while it waits in 'expect', so
# this records everything pending before the next key is sent.
proc settle {} {
    set timeout {$settle_time}
    expect {
        -re {.+} { exp_continue }
        timeout {}
    }
}

proc type_text {text} {
    foreach char [split \$text ""] {
        send -- \$char
        sleep {$type_delay}
    }
}

proc press {key} {
    settle
    send -- \$key
}

cd {{$run_dir}}

# A GitHub setup token of the host would reach GitHub. A job sets its own
# below, with the API URL of the stub.
unset -nocomplain env(EDDY_GITHUB_TOKEN)
unset -nocomplain env(INSTALL_GITHUB_API_URL)
{$env}
# The prompt, the colors tools pick from TERM and the macOS bash banner
# would otherwise depend on the environment this script runs in.
set env(PS1) {\$ }
set env(TERM) xterm-256color
set env(BASH_SILENCE_DEPRECATION_WARNING) 1
spawn -noecho bash --norc --noprofile

# Tcl's UTF-8 decoding mangles characters beyond U+FFFF, such as emoji, so
# the session's bytes pass through undecoded.
fconfigure \$spawn_id -encoding binary
fconfigure \$user_spawn_id -encoding binary

expect "\\$ "
settle
type_text {{$command}}
settle
send "\\r"

{$steps}

expect "\\$ "
log_user 0
send "exit\\r"
expect eof
exit [lindex [wait] 3]

EXPECT;

  file_put_contents($path, $content);
  chmod($path, 0700);
}

/**
 * Record a session with asciinema.
 *
 * @param string $expect_script
 *   Path to the expect script that drives the session.
 * @param string $cast_file
 *   Path to write the recording to.
 *
 * @throws \RuntimeException
 *   When the session fails or leaves no recording.
 */
function record_session(string $expect_script, string $cast_file): void {
  if (!is_file($expect_script)) {
    throw new \RuntimeException('Missing expect script: ' . $expect_script);
  }

  // Without '--return', asciinema exits with 0 whatever the session does.
  // '--headless' keeps it off the terminal this script runs in.
  $command = sprintf(
    'asciinema rec --headless --quiet --return --command=%s --window-size=%dx%d --overwrite %s 2>&1',
    escapeshellarg($expect_script),
    TERMINAL_COLS,
    TERMINAL_ROWS,
    escapeshellarg($cast_file)
  );

  $output = [];
  $exit_code = 0;
  exec($command, $output, $exit_code);

  if (!is_file($cast_file)) {
    throw new \RuntimeException(join_lines(sprintf('No recording was written to %s.', $cast_file), ...$output));
  }

  if ($exit_code !== 0) {
    $tail = session_tail((string) file_get_contents($cast_file));
    throw new \RuntimeException(join_lines(sprintf('The session exited with code %d. Its last output:', $exit_code), $tail, ...$output));
  }
}

/**
 * Read a recording into a single output stream.
 *
 * @param string $content
 *   The recording, in asciicast v3 format.
 *
 * @return array{header: array<mixed>, stream: string, arrivals: array<int, float>}
 *   The decoded header, the joined output, and the time each output event
 *   arrived, keyed by the stream offset it starts at.
 */
function read_cast(string $content): array {
  $lines = explode("\n", $content);
  $header = json_decode(array_shift($lines), TRUE);
  $stream = '';
  $arrivals = [];
  $time = 0.0;

  foreach ($lines as $line) {
    $event = json_decode(trim($line), TRUE);

    if (!is_array($event)) {
      continue;
    }

    if (!isset($event[0], $event[1], $event[2])) {
      continue;
    }

    if (!is_numeric($event[0])) {
      continue;
    }

    if (!is_string($event[2])) {
      continue;
    }

    // Timestamps are relative, so events that draw nothing still add to $time.
    $time += (float) $event[0];

    if ($event[1] !== 'o') {
      continue;
    }

    $arrivals[strlen($stream)] = $time;
    $stream .= $event[2];
  }

  return [
    'header' => is_array($header) ? $header : [],
    'stream' => $stream,
    'arrivals' => $arrivals,
  ];
}

/**
 * Rewrite a recording onto a canonical timeline.
 *
 * A recording's chunks depend on the terminal and their timing on the
 * scheduler, so recording a session twice produces different frames and
 * durations.
 *
 * The output is joined into 1 stream and cut into frames where the session's
 * own output defines them. Every frame gets 1 of 2 fixed delays.
 *
 * The stream opens with the shell prompt and the typed command; each typed
 * character becomes a frame. The rest is cut according to $frames:
 * - 'redraws': before each cursor-up sequence, which starts every widget
 *   redraw. A frame that arrived within MERGE_WINDOW of the previous one
 *   continues its step; a later one starts a new step.
 * - 'lines': after each line break. Every line continues the step that the
 *   command started.
 *
 * @param string $content
 *   The recording, in asciicast v3 format.
 * @param string $command
 *   The command typed at the prompt.
 * @param string $frames
 *   How to cut the output into frames: 'redraws' or 'lines'.
 * @param array<string, string> $replacements
 *   Literal replacements for the output, keyed by the text to replace.
 *
 * @return string
 *   The canonical recording, in asciicast v3 format.
 *
 * @throws \RuntimeException
 *   When the recording is not in asciicast v3 format, or does not open with
 *   the prompt and the typed command.
 */
function canonicalize_cast(string $content, string $command, string $frames, array $replacements = []): string {
  ['header' => $header, 'stream' => $stream, 'arrivals' => $arrivals] = read_cast($content);

  $term = $header['term'] ?? NULL;

  if (($header['version'] ?? NULL) !== 3 || !is_array($term) || !is_int($term['cols'] ?? NULL) || !is_int($term['rows'] ?? NULL)) {
    throw new \RuntimeException('The recording is not in asciicast v3 format.');
  }

  $prompt = strpos($stream, '$ ');

  if ($prompt === FALSE || substr($stream, $prompt + 2, strlen($command)) !== $command) {
    throw new \RuntimeException(sprintf("The recording does not open with the prompt and the typed command '%s'.", $command));
  }

  $offset = $prompt + 2;
  $canonical = [['text' => substr($stream, 0, $offset), 'delay' => 0.0]];

  foreach (mb_str_split($command) as $index => $char) {
    $canonical[] = ['text' => $char, 'delay' => $index === 0 ? STEP_DELAY : FRAME_DELAY];
    $offset += strlen($char);
  }

  $output = substr($stream, $offset);
  $parts = match ($frames) {
    'redraws' => split_redraws($output),
    'lines' => split_lines($output),
    default => throw new \InvalidArgumentException(sprintf("Unknown frame mode '%s'.", $frames)),
  };

  $previous = 0.0;
  $is_first = TRUE;

  foreach ($parts as $part) {
    $arrival = arrival_at($arrivals, $offset);
    $offset += strlen($part);

    // A spinner ticks on a timer, so the number of ticks follows how long the
    // step took. The tick still counts as output for the next frame's delay.
    if ($frames === 'redraws' && is_spinner_tick($part)) {
      $previous = $arrival;

      continue;
    }

    if ($is_first) {
      $delay = STEP_DELAY;
    }
    elseif ($frames === 'lines') {
      $delay = FRAME_DELAY;
    }
    else {
      $delay = $arrival - $previous < MERGE_WINDOW ? FRAME_DELAY : STEP_DELAY;
    }

    $canonical[] = ['text' => $part, 'delay' => $delay];
    $previous = $arrival;
    $is_first = FALSE;
  }

  $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
  $lines = [json_encode(['version' => 3, 'term' => ['cols' => $term['cols'], 'rows' => $term['rows']]], $flags)];

  foreach ($canonical as $frame) {
    $lines[] = json_encode([$frame['delay'], 'o', sanitize_output($frame['text'], $replacements)], $flags);
  }

  $lines[] = json_encode([END_PAUSE, 'o', ' '], $flags);

  return implode("\n", $lines) . "\n";
}

/**
 * Return the time the chunk holding an offset arrived.
 *
 * @param array<int, float> $arrivals
 *   Times the recording captured, keyed by the offset each chunk starts at.
 * @param int $offset
 *   Offset into the stream.
 *
 * @return float
 *   Seconds from the start of the recording.
 */
function arrival_at(array $arrivals, int $offset): float {
  $time = 0.0;

  foreach ($arrivals as $start => $at) {
    if ($start > $offset) {
      break;
    }

    $time = $at;
  }

  return $time;
}

/**
 * Split output into the redraws it is made of.
 *
 * A widget starts every redraw by moving the cursor up, so that sequence
 * marks where one frame ends and the next begins.
 *
 * @param string $data
 *   The output.
 *
 * @return list<string>
 *   1 entry per redraw, in order.
 */
function split_redraws(string $data): array {
  $parts = preg_split('/(?=\x1b\[\d+A)/', $data, -1, PREG_SPLIT_NO_EMPTY);

  return $parts === FALSE ? [$data] : $parts;
}

/**
 * Check whether a redraw only advances the spinner of a running step.
 *
 * @param string $part
 *   A redraw from 'split_redraws()'.
 *
 * @return bool
 *   TRUE when the redraw rewrites 1 line with a spinner glyph and its label.
 */
function is_spinner_tick(string $part): bool {
  return preg_match('/^\x1b\[1A\r(?:\x1b\[[\d;]*m)?[◐◓◑◒](?:\x1b\[[\d;]*m)?  [^\x1b\r\n]*\r\r\n$/u', $part) === 1;
}

/**
 * Split output into lines, keeping each line break.
 *
 * Progress bars and spinners redraw within a line, so only the state a line
 * ends in is drawn.
 *
 * @param string $data
 *   The output.
 *
 * @return list<string>
 *   1 entry per line, in order. Text after the last line break is the last
 *   entry.
 */
function split_lines(string $data): array {
  $parts = preg_split('/(?<=\n)/', $data, -1, PREG_SPLIT_NO_EMPTY);

  return $parts === FALSE ? [$data] : $parts;
}

/**
 * Replace the values in recorded output that differ between runs.
 *
 * @param string $text
 *   The output.
 * @param array<string, string> $replacements
 *   Literal replacements, keyed by the text to replace.
 *
 * @return string
 *   The output with fixed values.
 */
function sanitize_output(string $text, array $replacements): string {
  $text = strtr($text, $replacements);

  foreach (volatile_patterns() as $pattern => $replacement) {
    $text = (string) preg_replace($pattern, $replacement, $text);
  }

  return $text;
}

/**
 * Get the literal paths to replace in recorded output.
 *
 * @param string $workspace_dir
 *   Path to the workspace directory.
 *
 * @return array<string, string>
 *   Replacements keyed by the path to replace.
 */
function path_replacements(string $workspace_dir): array {
  $replacements = [$workspace_dir => '/home/user/project'];

  // Tools print the resolved path, which on macOS gains a '/private' prefix.
  $real_workspace_dir = realpath($workspace_dir);

  if ($real_workspace_dir !== FALSE) {
    $replacements[$real_workspace_dir] = '/home/user/project';
  }

  $home = getenv('HOME');

  if (is_string($home) && strlen($home) > 1) {
    $replacements[$home] = '/home/user';
  }

  return $replacements;
}

/**
 * Get the patterns for values that change on every run.
 *
 * Each value is replaced with a fixed one, so a regeneration differs only
 * where the output does.
 *
 * @return array<string, string>
 *   Replacements keyed by regular expression.
 */
function volatile_patterns(): array {
  return [
    // PHPUnit: 'Time: 00:14.625, Memory: 22.00 MB'.
    '/Time: \d{2}:\d{2}\.\d{3}, Memory:/' => 'Time: 00:14.625, Memory:',
    // PHPCS: 'Time: 230ms; Memory: 18MB'.
    '/Time: \d+ms; Memory:/' => 'Time: 230ms; Memory:',
    // PHPUnit coverage report: 'done [00:00.002]'.
    '/done \[\d{2}:\d{2}\.\d{3}\]/' => 'done [00:00.010]',
    // Jest test duration: '(21 ms)'.
    '/\(\d+ ms\)/' => '(10 ms)',
    // Jest run time: 'Time:        0.705 s, estimated 1 s'.
    '/(Time:(?:\x1b\[[0-9;]*m)?\s+)\d+(?:\.\d+)? s(?:, estimated \d+ s)?/' => '${1}0.705 s',
    // Drupal browser output file: '...FunctionalTest-1-78200526.html'.
    '/(Test-\d+-)\d+(\.html)/' => '${1}58204617${2}',
    // One-time login link: '/user/reset/1/<timestamp>/<hash>/login'.
    '#(/user/reset/\d+/)\d+/[\w-]+(/login)#' => '${1}1790000000/Aq3VnR8sKe1LwZp6Hc0YtJ5uMg9Xb2DfNo7Ti4WkQrE${2}',
    // Webserver port, discovered from the first free port in 8000-8099.
    '#(https?://(?:localhost|0\.0\.0\.0|127\.0\.0\.1)):80\d\d\b#' => '${1}:8000',
  ];
}

/**
 * Get the last lines a recorded session printed.
 *
 * @param string $content
 *   The recording, in asciicast v3 format.
 * @param int $count
 *   The number of lines to return.
 *
 * @return string
 *   The lines, without terminal escape sequences.
 */
function session_tail(string $content, int $count = 10): string {
  $text = (string) preg_replace('/\x1b(?:\[[0-9;?]*[ -\/]*[@-~]|\][^\x07]*\x07)/', '', read_cast($content)['stream']);

  $lines = array_filter(array_map(trim(...), preg_split('/\r?\n|\r/', $text) ?: []), static fn(string $line): bool => $line !== '');

  return implode("\n", array_slice($lines, -$count));
}

/**
 * Join message lines, skipping empty ones.
 *
 * @param string ...$lines
 *   The lines to join.
 *
 * @return string
 *   The lines, separated by line breaks.
 */
function join_lines(string ...$lines): string {
  return implode("\n", array_filter($lines, static fn(string $line): bool => $line !== ''));
}

/**
 * Convert a cast file to an animated SVG.
 *
 * @param string $cast_file
 *   Path to the input cast file.
 * @param string $svg_file
 *   Path to the output SVG file.
 * @param string $assets_dir
 *   Path to the assets directory containing svg-term-render.js.
 */
function convert_to_svg(string $cast_file, string $svg_file, string $assets_dir): void {
  $command = sprintf(
    'node %s %s %s --line-height 1.1 2>&1',
    escapeshellarg($assets_dir . '/svg-term-render.js'),
    escapeshellarg($cast_file),
    escapeshellarg($svg_file)
  );

  $output = [];
  $exit_code = 0;
  exec($command, $output, $exit_code);

  if ($exit_code !== 0) {
    throw new \RuntimeException('Failed to convert cast to SVG: ' . $cast_file . "\n" . implode("\n", $output));
  }
}

/**
 * Remove a directory recursively.
 *
 * @param string $directory
 *   Path to the directory to remove.
 */
function remove_dir(string $directory): void {
  if (!is_dir($directory)) {
    return;
  }

  // Drupal's installer makes 'sites/default' read-only, and files in a
  // read-only directory cannot be deleted.
  exec(sprintf('chmod -R u+w %s 2>&1', escapeshellarg($directory)));
  exec(sprintf('rm -rf %s 2>&1', escapeshellarg($directory)));
}

/**
 * Print an informational message.
 *
 * @param string $message
 *   The message to print.
 */
function info(string $message): void {
  if (getenv('SCRIPT_QUIET') === '1') {
    return;
  }

  print $message . "\n";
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
    fwrite(STDERR, "\n" . 'ERROR: ' . $exception->getMessage() . "\n");
    exit(1);
  }
}
// @codeCoverageIgnoreEnd
