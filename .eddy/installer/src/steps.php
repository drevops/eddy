<?php

/**
 * @file
 * The steps that turn the template into the project.
 */

declare(strict_types=1);

/**
 * Process the project installation.
 *
 * @param string $extension_name
 *   The human-readable extension name.
 * @param string $extension_machine_name
 *   The machine name of the extension.
 * @param string $extension_type
 *   The extension type (module or theme).
 * @param array<string> $drupal_versions
 *   The selected Drupal major versions to target (e.g. '10', '11').
 * @param array<string> $command_wrapper
 *   The selected command wrappers ('ahoy', 'makefile', or both).
 * @param array<string> $tools_remove
 *   The machine names of the development tools to remove.
 * @param bool $remove_examples
 *   Whether to remove the example lifecycle scripts.
 * @param bool $remove_self
 *   Whether to remove this script.
 * @param array<int, string> $branches
 *   The branches the shipped workflows run on, or an empty array to read them
 *   from the committed workflow.
 * @param string|null $repository
 *   The GitHub repository the README badges name, as 'owner/name', or NULL to
 *   read it from the 'origin' remote.
 * @param bool $remove_devcontainer
 *   Whether to remove the dev container.
 * @param bool $renovate_automerge
 *   Whether Renovate merges its updates automatically.
 * @param bool $remove_agents
 *   Whether to remove the agent files.
 */
function process(string $extension_name, string $extension_machine_name, string $extension_type, array $drupal_versions, array $command_wrapper, array $tools_remove, bool $remove_examples, bool $remove_self, array $branches = [], ?string $repository = NULL, bool $remove_devcontainer = TRUE, bool $renovate_automerge = TRUE, bool $remove_agents = FALSE): void {
  // Validate required values.
  if ($extension_name === '') {
    throw new \Exception('Name is required.');
  }

  $machine_name_error = machine_name_error($extension_machine_name);

  if ($machine_name_error !== NULL) {
    throw new \Exception($machine_name_error);
  }

  if ($extension_type === '') {
    throw new \Exception('Type is required.');
  }

  if (!array_key_exists($extension_type, extension_type_specs())) {
    throw new \Exception(sprintf('Unsupported extension type: %s.', $extension_type));
  }

  if ($drupal_versions === []) {
    throw new \Exception('At least one Drupal version is required.');
  }

  // Normalize both sides to strings: PHP casts numeric-string array keys to
  // integers, so 'array_keys()' returns ints that would never strictly match
  // the string selection.
  $supported_majors = array_map(strval(...), array_keys(drupal_version_options()));
  $selected_majors = array_map(strval(...), $drupal_versions);
  $unsupported_majors = array_diff($selected_majors, $supported_majors);

  if ($unsupported_majors !== []) {
    throw new \Exception(sprintf('Unsupported Drupal version: %s.', implode(', ', $unsupported_majors)));
  }

  $settings = [
    'name' => $extension_name,
    'machine_name' => $extension_machine_name,
    'type' => $extension_type,
    'drupal_versions' => $selected_majors,
    'command_wrapper' => $command_wrapper,
    'tools_remove' => $tools_remove,
    'renovate_automerge' => $renovate_automerge,
    'remove_examples' => $remove_examples,
    'remove_devcontainer' => $remove_devcontainer,
    'remove_agents' => $remove_agents,
    'remove_self' => $remove_self,
    'branches' => $branches,
    'repository' => $repository,
  ];

  foreach (install_steps() as [, $action]) {
    $action($settings);
  }
}

/**
 * Define the steps that turn the template into the extension, in order.
 *
 * Each step takes the settings that 'install_settings()' builds and returns
 * the line that reports what it did, or an empty string for none.
 *
 * @return array<string, array{string, \Closure(array): string}>
 *   Map of step key to its label and its action.
 */
function install_steps(): array {
  return [
    'install_agents' => ['Setting up the agent files', install_agents(...)],
    'install_drupal_versions' => ['Targeting the Drupal versions', install_drupal_versions(...)],
    'install_command_wrapper' => ['Setting up the command wrappers', install_command_wrapper(...)],
    'install_tools' => ['Removing the unselected tools', install_tools(...)],
    'install_tooling_defaults' => ['Leaving the tool configuration to the tooling', install_tooling_defaults(...)],
    'install_devcontainer' => ['Setting up the dev container', install_devcontainer(...)],
    'install_extension' => ['Renaming the template', install_extension(...)],
    'install_workflow_branches' => ['Setting the workflow branches', install_workflow_branches(...)],
    'install_cleanup' => ['Cleaning up', install_cleanup(...)],
  ];
}

/**
 * Keep the agent files, or remove them.
 *
 * This step runs first, so the later steps find no 'AGENTS.md' to render and
 * no '.claude/settings.json' to trim.
 *
 * @param array $settings
 *   The settings that 'install_settings()' builds.
 *
 * @return string
 *   Whether the project has the agent files.
 */
function install_agents(array $settings): string {
  if (!$settings['remove_agents']) {
    return 'Kept the agent files';
  }

  @unlink('AGENTS.md');
  @unlink('CLAUDE.md');
  @unlink('.claude/settings.json');
  // 'rmdir()' leaves a '.claude' that holds the project's own files.
  @rmdir('.claude');
  remove_tokens_with_content('DEV_AGENTS');

  return 'No agent files';
}

/**
 * Target the selected Drupal majors and record the template version.
 *
 * @param array $settings
 *   The settings that 'install_settings()' builds.
 *
 * @return string
 *   The targeted majors.
 *
 * @throws \Exception
 *   When no major is selected.
 */
function install_drupal_versions(array $settings): string {
  // Normalize both sides to strings: PHP casts numeric-string array keys to
  // integers, so 'array_keys()' returns ints that would never strictly match
  // the string selection.
  $supported_majors = array_map(strval(...), array_keys(drupal_version_options()));
  $selected_majors = array_map(strval(...), $settings['drupal_versions']);

  if ($selected_majors === []) {
    throw new \Exception('At least one Drupal version is required.');
  }

  process_drupal_version_text($selected_majors);

  // 'process_drupal_version_text()' finds the majors with a PHPUnit
  // configuration of their own by their files, so the files go after it.
  remove_drupal_versions(array_diff($supported_majors, $selected_majors));

  return join_list(array_intersect_key(drupal_version_options(), array_flip($selected_majors)));
}

/**
 * Keep the selected command wrappers and remove the others.
 *
 * @param array $settings
 *   The settings that 'install_settings()' builds.
 *
 * @return string
 *   The kept command wrappers.
 */
function install_command_wrapper(array $settings): string {
  $command_wrapper = $settings['command_wrapper'];

  // Remove unwanted command wrappers and their wrapper-specific documentation
  // blocks (marked with '#;< DEV_AHOY' / '#;< DEV_MAKEFILE').
  if (!in_array('ahoy', $command_wrapper, TRUE)) {
    @unlink('.ahoy.yml');
    remove_tokens_with_content('DEV_AHOY');
  }

  if (!in_array('makefile', $command_wrapper, TRUE)) {
    @unlink('Makefile');
    remove_tokens_with_content('DEV_MAKEFILE');
  }

  // '#;< DEV_COMMAND_WRAPPER' marks documentation for any kept wrapper.
  // '#;< DEV_NO_COMMAND_WRAPPER' marks the direct commands that replace it
  // when no wrapper is kept.
  if ($command_wrapper === []) {
    remove_tokens_with_content('DEV_COMMAND_WRAPPER');
  }
  else {
    remove_tokens_with_content('DEV_NO_COMMAND_WRAPPER');
  }

  process_command_wrapper_text($command_wrapper);

  trim_claude_settings_permissions($command_wrapper);

  $kept = array_intersect_key(command_wrapper_options(), array_flip($command_wrapper));

  return $kept === [] ? 'No command wrapper, so the commands run directly' : 'Kept ' . join_list($kept);
}

/**
 * Remove the unselected development tools, and set Renovate automerge.
 *
 * @param array $settings
 *   The settings that 'install_settings()' builds.
 *
 * @return string
 *   The removed tools.
 */
function install_tools(array $settings): string {
  remove_tools($settings['tools_remove']);

  set_renovate_automerge($settings['renovate_automerge']);

  $removed = array_intersect_key(tool_options(), array_flip(add_dependent_tools($settings['tools_remove'])));

  return $removed === [] ? 'Kept every tool' : 'Removed ' . join_list($removed);
}

/**
 * Leave the dev dependencies and the tool configuration to the tooling.
 *
 * The tooling ships every tool configuration file and the npm manifest, and
 * 'eddy-assemble' places each in the build unless the project has its own.
 *
 * @param array $settings
 *   The settings that 'install_settings()' builds.
 *
 * @return string
 *   What the project leaves to the tooling.
 */
function install_tooling_defaults(array $settings): string {
  // Without 'package.json', the project has no npm dependencies to update.
  remove_renovate_manager('npm');

  return 'Left the dev dependencies and the tool configuration to the tooling';
}

/**
 * Keep the dev container, or remove it.
 *
 * Its '#;< DEV_DEVCONTAINER' blocks must go before 'process_internal()'
 * removes the marker lines of the blocks that stay, so this step runs before
 * the template is renamed.
 *
 * @param array $settings
 *   The settings that 'install_settings()' builds.
 *
 * @return string
 *   Whether the project has the dev container.
 */
function install_devcontainer(array $settings): string {
  if (!$settings['remove_devcontainer']) {
    replace_devcontainer_image(array_map(strval(...), $settings['drupal_versions']));
    // 'install_extension()' writes the name after the bulk replacements of
    // 'process_internal()', which would rewrite a name that holds 'Your
    // Extension'.
    replace_devcontainer_name('Your Extension', DEVCONTAINER_NAME_TOKEN);

    return 'Added the dev container';
  }

  remove_dir('.devcontainer');
  remove_tokens_with_content('DEV_DEVCONTAINER');
  remove_renovate_manager('devcontainer');

  return 'No dev container';
}

/**
 * Point the dev container at the image of the selected majors.
 *
 * The template names the image of the lowest PHP version of every supported
 * major, at the tag of an Eddy release, which the project keeps. A patch
 * release can name the images of an earlier release of its minor, so the tag
 * is not always the template version. A digest that Renovate pins after the
 * tag belongs to that image only, so the rendered image has none.
 *
 * @param array<int|string> $majors
 *   The selected Drupal majors.
 */
function replace_devcontainer_image(array $majors): void {
  $file = '.devcontainer/devcontainer.json';
  $content = @file_get_contents($file);

  if ($content === FALSE) {
    return;
  }

  $content = (string) preg_replace_callback(DEVCONTAINER_IMAGE_PATTERN, static fn(array $matches): string => devcontainer_image($majors, $matches['tag']), $content);
  file_put_contents($file, $content);
}

/**
 * Replace the name in the dev container, written as a JSON string.
 *
 * The generic replacements insert a name as it is, so a quote or a backslash
 * in it would break the JSON.
 *
 * @param string $from
 *   The name to replace.
 * @param string $to
 *   The name that replaces it.
 */
function replace_devcontainer_name(string $from, string $to): void {
  $file = '.devcontainer/devcontainer.json';
  $content = @file_get_contents($file);

  if ($content === FALSE) {
    return;
  }

  $encode = static fn(string $name): string => json_encode($name, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
  file_put_contents($file, str_replace('"name": ' . $encode($from), '"name": ' . $encode($to), $content));
}

/**
 * Rename and rewrite the template as the extension.
 *
 * @param array $settings
 *   The settings that 'install_settings()' builds.
 *
 * @return string
 *   The extension type and machine name.
 */
function install_extension(array $settings): string {
  process_readme($settings['name']);

  // 'extension_type_specs()' names the template files, so they go before
  // 'process_internal()' renames them.
  remove_extension_types(extension_types_remove($settings['type']));

  process_extension_type_text($settings['type']);

  // The running installer stays until 'install_cleanup()' removes it.
  process_internal($settings['name'], $settings['machine_name'], $settings['type'], $settings['repository'] ?? origin_github_repository(), installer_file());

  replace_devcontainer_name(DEVCONTAINER_NAME_TOKEN, $settings['name']);

  return sprintf('Named the %s %s', $settings['type'], $settings['machine_name']);
}

/**
 * Set the branches that the shipped workflows run on.
 *
 * @param array $settings
 *   The settings that 'install_settings()' builds.
 *
 * @return string
 *   The branches.
 */
function install_workflow_branches(array $settings): string {
  return 'Set to ' . join_list(process_workflow_branches($settings['branches']));
}

/**
 * Remove the example scripts and the installer, and the unused CSpell words.
 *
 * @param array $settings
 *   The settings that 'install_settings()' builds.
 *
 * @return string
 *   What was removed, or an empty string for nothing.
 */
function install_cleanup(array $settings): string {
  $removed = [];

  // Remove the sample lifecycle hooks. They demonstrate the naming convention
  // and print a marker line, so they carry no project behaviour. The 'scripts'
  // directory itself stays as the home for project-local hooks.
  if ($settings['remove_examples']) {
    @unlink('scripts/assemble-example.sh');
    @unlink('scripts/provision-example.sh');
    @unlink('scripts/start-example.sh');
    @unlink('scripts/stop-example.sh');
    $removed[] = 'the example scripts';
  }

  if ($settings['remove_self']) {
    // @codeCoverageIgnoreStart
    remove_installer(installer_file());
    $removed[] = 'this installer';
    // @codeCoverageIgnoreEnd
  }

  return $removed === [] ? '' : 'Removed ' . join_list($removed);
}

/**
 * Remove the running installer and the directories it leaves empty.
 *
 * Windows keeps the name of an open file until the process ends, so an
 * installer inside the project moves to the project root before it is
 * removed, and its directories can go at once.
 *
 * @param string $installer
 *   The path of the installer.
 */
function remove_installer(string $installer): void {
  $root = realpath((string) getcwd());
  $path = realpath($installer);

  if ($root === FALSE || $path === FALSE) {
    return;
  }

  $dir = dirname($path);

  if ($dir === $root || !is_path_within($path, $root)) {
    @unlink($path);

    return;
  }

  $moved = $root . DIRECTORY_SEPARATOR . '.eddy-installer-' . getmypid() . '.php';

  if (!@rename($path, $moved)) {
    // @codeCoverageIgnoreStart
    $moved = $path;
    // @codeCoverageIgnoreEnd
  }

  @unlink($moved);

  while ($dir !== $root && is_path_within($dir, $root) && @rmdir($dir)) {
    $dir = dirname($dir);
  }
}

/**
 * List the extension types other than the given one.
 *
 * @param string $extension_type
 *   The extension type.
 *
 * @return array<int, string>
 *   The other extension types.
 */
function extension_types_remove(string $extension_type): array {
  return array_values(array_diff(array_keys(extension_type_specs()), [$extension_type]));
}
