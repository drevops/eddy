<?php

/**
 * @file
 * The entry function of the installer.
 */

declare(strict_types=1);

use AlexSkrypnyk\Prompty\Prompty;

/**
 * Main functionality.
 *
 * @param array<string> $argv
 *   Array of arguments.
 *
 * @return int
 *   The exit code.
 */
function main(array $argv): int {
  if (array_intersect(['help', '--help', '-h', '-?'], $argv)) {
    print_help($argv[0] ?? 'install.php');

    return 0;
  }

  if (in_array('--version', $argv, TRUE)) {
    print_version();

    return 0;
  }

  if (($argv[1] ?? '') === 'github') {
    return github_command(array_slice($argv, 2));
  }

  $dir = (string) getcwd();

  $entries = directory_entries($dir, installer_file());

  if ($entries === []) {
    return install_from_archive($dir, installer_file());
  }

  // The prompts rewrite the template in place, so a directory without it gets
  // nothing but the placeholder logo.
  if (!is_file('your_extension.info.yml')) {
    // A large directory, such as a home directory, would flood the message.
    $listed = array_slice($entries, 0, 5);

    if (count($entries) > 5) {
      $listed[] = sprintf('%d more', count($entries) - 5);
    }

    throw new \Exception(sprintf('The current directory holds no copy of the template and is not empty: %s. Run the installer from the root of a copy of the template, or in an empty directory to download the template there.', join_list($listed)));
  }

  return install_project();
}

/**
 * Ask the questions and install the template in the current directory.
 *
 * @param bool $downloaded
 *   Whether the installer downloaded the template, and so has drawn the intro.
 *
 * @return int
 *   The exit code.
 */
function install_project(bool $downloaded = FALSE): int {
  $branches = parse_branch_list((string) getenv('INSTALL_BRANCHES'));
  $repository = parse_github_repository((string) getenv('INSTALL_GITHUB_REPOSITORY'));

  $flow = Prompty::flow()
    ->text('name', 'Extension name', default: 'My Extension', description: 'The human-readable name that Drupal shows in its admin pages and the README uses as its title.')
    ->text(
      'machine_name',
      'Machine name',
      default: static fn(array $answers): string => convert_string((string) $answers['name'], 'file_name'),
      description: 'Files, classes and services are renamed after it. It starts with a lowercase letter and holds only lowercase letters, digits and underscores.',
      validate: machine_name_error(...),
    )
    ->select('type', 'Extension type', options: extension_type_options(), description: 'The installer keeps only the files that this type uses.', hints: extension_type_hints())
    ->multiselect(
      'drupal_version',
      'Target Drupal versions',
      options: drupal_version_options(),
      default: drupal_version_default(),
      description: 'CI runs against every selected major. Check any other major you also support.',
      required: 'Select at least 1 Drupal version.',
    )
    ->multiselect(
      'command_wrapper',
      'Command wrapper',
      options: command_wrapper_options(),
      description: "Short commands that your project's contributors run to build, lint and test it. Select 1, both to let each contributor use the one they have, or neither to run the tooling commands directly.",
      hints: command_wrapper_hints(),
    )
    ->multiselect(
      'tools',
      'Tools',
      options: tool_options(),
      default: static fn(array $answers): array => tool_default((string) $answers['type']),
      description: static fn(array $answers): string => $answers['type'] === 'theme' ? 'All tools are included by default. Uncheck any to remove from your project.' : 'All tools but SDC Devel are included by default. Check or uncheck any to change your project.',
      hints: tool_hints(),
    )
    ->confirm(
      'renovate_automerge',
      'Automerge Renovate updates',
      default: TRUE,
      description: 'GitHub merges each Renovate pull request after it meets the branch protection rules, such as required checks. On a branch with no required checks, it can merge as soon as the pull request opens.',
    )
    ->when(static fn(array $answers): bool => in_array('renovate', (array) $answers['tools'], TRUE))
    ->confirm(
      'examples',
      'Keep example lifecycle scripts',
      default: FALSE,
      description: 'Sample hooks that only print a marker line when each build phase runs. Keep them as a starting point for your own scripts.',
    )
    ->confirm(
      'devcontainer',
      'Add a dev container',
      default: FALSE,
      description: 'A .devcontainer/devcontainer.json for Codespaces, DevPod and VS Code. It starts an image with PHP, Composer, Node.js and Chromium, so the build needs nothing installed on your machine.',
    )
    ->confirm(
      'agents',
      'Keep AI agent files',
      default: TRUE,
      description: 'AGENTS.md, CLAUDE.md and .claude/settings.json tell AI coding agents, such as Claude Code, how to build, check and update the project.',
    )
    ->confirm(
      'github',
      'Configure the GitHub repository',
      default: FALSE,
      description: sprintf('Apply the repository settings, labels, security settings, release environment and rulesets on GitHub with the token in %s. It can create the repository and push the project.', GITHUB_TOKEN_VARIABLE),
    )
    ->when(static fn(): bool => github_token() !== '')
    ->children();

  github_prompts($flow, static fn(array $answers): string => $repository ?? origin_github_repository() ?? github_default_repository((string) $answers['machine_name']), TRUE, static fn(array $answers): bool => $answers['github'] === TRUE)
    ->end()
    ->confirm('remove_self', 'Remove this script', description: 'Deletes install.php when the installation finishes. Your project has no use for it afterwards.')
    ->confirm('proceed', 'Proceed with installation', cancel_on_no: TRUE);

  foreach (install_steps() as $step => [$label, $action]) {
    $flow->task($step, $label, static fn(array $answers): string => $action(install_settings($answers, $branches, $repository)), success: static fn(string $message): string => $message)->unnumbered();
  }

  // The GitHub step changes only the repository on GitHub, so it runs once the
  // project files are final, and the initial commit holds them. A failure
  // leaves the project in place: an installer in an empty directory removes
  // the project of a failed install.
  $flow->task('install_github', 'Configuring the GitHub repository', static fn(array $answers): array => github_install_step(github_settings($answers)), success: static fn(array $lines): string => github_lines_failed($lines) ? 'GitHub repository setup finished with errors' : 'Configured the GitHub repository')
    ->when(static fn(array $answers): bool => ($answers['github'] ?? NULL) === TRUE)
    ->unnumbered();

  try {
    $results = $flow
      ->note(static fn(array $answers): string => next_steps((array) $answers['command_wrapper'], github_committed()))
      ->run(
        intro: $downloaded ? NULL : 'Eddy - Drupal extension scaffold',
        outro: static fn(array $answers): string => sprintf('%s (%s) is ready.', $answers['name'], $answers['machine_name']),
        cancelled: 'Cancelled.',
        failed: 'Failed.',
        numbering: TRUE,
        env_prefix: 'INSTALL_',
        // Without a terminal, a prompt that no variable answers takes its
        // default.
        interactive: 'auto',
      );
  }
  catch (\Exception $exception) {
    if (!Prompty::isDrawn($exception)) {
      throw $exception;
    }

    return 1;
  }

  return $results === NULL ? 1 : 0;
}

/**
 * Get the path of the running installer.
 *
 * In the built installer, '__FILE__' is a 'phar://' path inside the PHAR, so
 * the PHAR names its own file. Code that runs from 'src/' names the entry
 * script.
 *
 * @return string
 *   The path of the installer.
 */
function installer_file(): string {
  $phar = \Phar::running(FALSE);

  return $phar !== '' ? $phar : implode(DIRECTORY_SEPARATOR, [dirname(__DIR__), 'bin', 'installer.php']);
}
