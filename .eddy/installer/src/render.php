<?php

/**
 * @file
 * Text rendered from the answers, and the Claude Code settings.
 */

declare(strict_types=1);

/**
 * Render the text that follows from the targeted Drupal majors.
 *
 * The template names every supported major in the 'core_version_requirement'
 * of the extension, and its README shows a badge for every PHP version they
 * support. Each is replaced with the same text for the selected majors.
 *
 * @param array<string> $majors
 *   The selected Drupal majors.
 */
function process_drupal_version_text(array $majors): void {
  $supported = array_map(strval(...), array_keys(drupal_version_options()));

  replace_string_content(core_version_requirement($supported), core_version_requirement($majors));
  replace_string_content(php_badges($supported), php_badges($majors));
}

/**
 * Remove deselected Drupal majors from the project.
 *
 * Removing a major strips its '#;< DRUPAL_<major> ... #;> DRUPAL_<major>'
 * blocks from every project file. Markers for kept majors are stripped later
 * by 'remove_special_comments()'.
 *
 * @param array<string> $majors
 *   The Drupal majors to remove.
 */
function remove_drupal_versions(array $majors): void {
  foreach ($majors as $major) {
    remove_tokens_with_content('DRUPAL_' . $major);
  }
}

/**
 * Remove the unselected extension types from the project.
 *
 * Removing a type strips its '#;< EXTENSION_<TYPE> ... #;> EXTENSION_<TYPE>'
 * blocks from every project file. Markers for the kept type are stripped later
 * by 'remove_special_comments()'.
 *
 * It also removes the type's files listed in 'extension_type_specs()', with
 * each directory that the removal leaves empty.
 *
 * @param array<string> $types
 *   The extension types to remove.
 */
function remove_extension_types(array $types): void {
  $specs = extension_type_specs();

  foreach ($types as $type) {
    remove_tokens_with_content('EXTENSION_' . strtoupper($type));

    foreach ($specs[$type]['files'] ?? [] as $file) {
      remove_file($file);
    }
  }
}

/**
 * Render the text that names the selected command wrappers.
 *
 * The template names both wrappers in phrases such as "`make build` or
 * `ahoy build`". Each is replaced with the same phrase for the selected
 * wrappers. Without a wrapper, these phrases sit in 'DEV_COMMAND_WRAPPER'
 * blocks instead, so only the 'AGENTS.md' note on what runs the tooling
 * installer changes.
 *
 * The Ahoy prerequisite in 'CONTRIBUTING.md' is optional only next to `make`,
 * so it loses that note when `make` is not kept.
 *
 * @param array<string> $command_wrapper
 *   The selected command wrappers.
 */
function process_command_wrapper_text(array $command_wrapper): void {
  if ($command_wrapper === []) {
    replace_string_content('The command wrappers and CI run it', 'CI runs it');

    return;
  }

  $wrappers = array_keys(command_wrapper_binaries());

  foreach (['', 'build', 'eject <file>', 'info', 'lint', 'test'] as $command) {
    replace_string_content(command_wrapper_text($wrappers, $command), command_wrapper_text($command_wrapper, $command));
  }

  if (!in_array('makefile', $command_wrapper, TRUE)) {
    replace_string_content(', optional, as an alternative to `make`', '');
  }
}

/**
 * Render the text that follows the extension type.
 *
 * The template names the directories of both extension types in the docs,
 * where no marker block fits. Each mention is replaced with the directory of
 * the extension's type.
 *
 * The FunctionalJavascript base class enables the extension as a module, with
 * Stark as the default theme. A theme cannot be enabled as a module, so its
 * base class installs it as the default theme instead.
 *
 * @param string $extension_type
 *   The extension type: 'module' or 'theme'.
 */
function process_extension_type_text(string $extension_type): void {
  $dir = $extension_type === 'theme' ? 'themes' : 'modules';

  replace_string_content(' (`web/themes/custom/` for a theme)', '');
  replace_string_content('`build/web/modules/custom/` (module) or `build/web/themes/custom/` (theme)', '`build/web/' . $dir . '/custom/`');
  replace_string_content('web/modules/custom/your_extension/tests/', 'web/' . $dir . '/custom/your_extension/tests/');

  if ($extension_type === 'theme') {
    $module_setup = implode("\n", [
      "  protected \$defaultTheme = 'stark';",
      '',
      '  /**',
      '   * {@inheritdoc}',
      '   */',
      "  protected static \$modules = ['your_extension'];",
    ]);

    replace_string_content($module_setup, "  protected \$defaultTheme = 'your_extension';");
  }
}

/**
 * Render the 'core_version_requirement' of an extension.
 *
 * @param array<int|string> $majors
 *   The Drupal majors, in any order.
 *
 * @return string
 *   The line, such as 'core_version_requirement: ^11.4 || ^12'.
 */
function core_version_requirement(array $majors): string {
  $known = drupal_version_constraints();
  $constraints = array_map(static fn(string $major): string => $known[(int) $major] ?? '^' . $major, sort_drupal_majors($majors));

  return 'core_version_requirement: ' . implode(' || ', $constraints);
}

/**
 * Render the image that the dev container of a project starts.
 *
 * The name holds the lowest PHP version that the Drupal majors support, which
 * the 'test-php-min-*' jobs of '.github/workflows/test.yml' run, so Renovate
 * never moves a project to another PHP version.
 *
 * @param array<int|string> $majors
 *   The Drupal majors, in any order.
 * @param string $tag
 *   The image tag, such as '5.3.0'.
 *
 * @return string
 *   The image, such as 'ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0'.
 */
function devcontainer_image(array $majors, string $tag): string {
  $php_versions = drupal_version_php_versions();
  $versions = [];

  foreach ($majors as $major) {
    $versions[] = $php_versions[(int) $major][0] ?? NULL;
  }

  $versions = sort_php_versions(array_values(array_filter($versions, is_string(...))));

  return 'ghcr.io/drevops/eddy-devcontainer-php' . ($versions[0] ?? '') . ':' . $tag;
}

/**
 * Render the README badges of the PHP versions that Drupal majors support.
 *
 * @param array<int|string> $majors
 *   The Drupal majors, in any order.
 *
 * @return string
 *   The badge lines, 1 per PHP version in ascending order, or an empty string
 *   for no majors.
 */
function php_badges(array $majors): string {
  $php_versions = drupal_version_php_versions();
  $versions = [];

  foreach ($majors as $major) {
    $versions = array_merge($versions, $php_versions[(int) $major] ?? []);
  }

  $badges = array_map(static fn(string $version): string => '![PHP ' . $version . '](https://img.shields.io/badge/PHP-' . $version . '-777BB4.svg)', sort_php_versions($versions));

  return implode("\n", $badges);
}

/**
 * Sort Drupal majors in numeric order and drop duplicates.
 *
 * @param array<int|string> $majors
 *   The Drupal majors.
 *
 * @return list<string>
 *   The sorted majors.
 */
function sort_drupal_majors(array $majors): array {
  $majors = array_unique(array_map(intval(...), $majors));
  sort($majors);

  return array_map(strval(...), $majors);
}

/**
 * Sort PHP versions in ascending order and drop duplicates.
 *
 * @param array<string> $versions
 *   The PHP versions, such as '8.3'.
 *
 * @return list<string>
 *   The sorted versions.
 */
function sort_php_versions(array $versions): array {
  $versions = array_unique($versions);
  sort($versions, SORT_NATURAL);

  return $versions;
}

/**
 * Map each command wrapper to the binary that runs it.
 *
 * @return array<string, string>
 *   The binaries, keyed by wrapper, in the order the template names them.
 */
function command_wrapper_binaries(): array {
  return [
    'makefile' => 'make',
    'ahoy' => 'ahoy',
  ];
}

/**
 * Render a command for each of the given command wrappers.
 *
 * @param array<string> $command_wrapper
 *   The command wrappers.
 * @param string $command
 *   The command, or an empty string for the binaries alone.
 *
 * @return string
 *   The commands, such as "`make build` or `ahoy build`".
 */
function command_wrapper_text(array $command_wrapper, string $command = ''): string {
  $commands = [];

  foreach (command_wrapper_binaries() as $wrapper => $binary) {
    if (in_array($wrapper, $command_wrapper, TRUE)) {
      $commands[] = '`' . ($command === '' ? $binary : $binary . ' ' . $command) . '`';
    }
  }

  return join_list($commands, 'or');
}

/**
 * Join items into a list for a sentence, such as 'A, B and C'.
 *
 * @param array<string> $items
 *   The items.
 * @param string $conjunction
 *   The word before the last item.
 *
 * @return string
 *   The list, or an empty string for no items.
 */
function join_list(array $items, string $conjunction = 'and'): string {
  $items = array_values($items);
  $last = array_pop($items);

  if ($last === NULL) {
    return '';
  }

  if ($items === []) {
    return $last;
  }

  return implode(', ', $items) . ' ' . $conjunction . ' ' . $last;
}

/**
 * Trim wrapper-specific permissions from Claude settings to match selection.
 *
 * @param array<string> $command_wrapper
 *   The selected command wrappers ('ahoy', 'makefile', or both).
 */
function trim_claude_settings_permissions(array $command_wrapper): void {
  filter_claude_settings_permissions(static function (mixed $permission) use ($command_wrapper): bool {
    // A settings file of an earlier install allows each wrapper as a whole,
    // such as 'Bash(make:*)'.
    $wrapper = match (TRUE) {
      is_string($permission) && preg_match('/^Bash\(ahoy[ :]/', $permission) === 1 => 'ahoy',
      is_string($permission) && preg_match('/^Bash\(make[ :]/', $permission) === 1 => 'makefile',
      default => NULL,
    };

    return $wrapper === NULL || in_array($wrapper, $command_wrapper, TRUE);
  });
}

/**
 * Remove the Claude permissions for wrapper commands that no longer exist.
 *
 * @param array<string> $commands
 *   The names of the removed 'ahoy' and 'make' commands, such as 'lint-sdc'.
 */
function remove_claude_settings_commands(array $commands): void {
  if ($commands === []) {
    return;
  }

  filter_claude_settings_permissions(static function (mixed $permission) use ($commands): bool {
    // Matches 'Bash(ahoy lint-sdc)' and a prefix rule such as
    // 'Bash(make lint-sdc:*)'.
    if (!is_string($permission) || preg_match('/^Bash\((?:ahoy|make) ([^\s:)]+)/', $permission, $matches) !== 1) {
      return TRUE;
    }

    return !in_array($matches[1], $commands, TRUE);
  });
}

/**
 * Keep the Claude permissions that a filter accepts.
 *
 * @param \Closure(mixed): bool $keep
 *   Returns whether to keep a permission of the 'allow' list.
 */
function filter_claude_settings_permissions(\Closure $keep): void {
  $file = '.claude/settings.json';

  if (!file_exists($file)) {
    return;
  }

  $raw = file_get_contents($file);

  if ($raw === FALSE) {
    // @codeCoverageIgnoreStart
    return;
    // @codeCoverageIgnoreEnd
  }

  $config = json_decode($raw, TRUE, 512, JSON_THROW_ON_ERROR);

  if (!is_array($config) || !isset($config['permissions']) || !is_array($config['permissions']) || !isset($config['permissions']['allow']) || !is_array($config['permissions']['allow'])) {
    throw new \RuntimeException('Invalid .claude/settings.json structure.');
  }

  $config['permissions']['allow'] = array_values(array_filter($config['permissions']['allow'], $keep));

  $encoded = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

  if (file_put_contents($file, $encoded . "\n") === FALSE) {
    // @codeCoverageIgnoreStart
    throw new \RuntimeException('Unable to write .claude/settings.json.');
    // @codeCoverageIgnoreEnd
  }
}

/**
 * Process the README and CONTRIBUTING files and download placeholder logo.
 *
 * @param string $extension_name
 *   The human-readable extension name.
 */
function process_readme(string $extension_name): void {
  @rename('README.dist.md', 'README.md');
  @rename('CONTRIBUTING.dist.md', 'CONTRIBUTING.md');

  $url = 'https://placehold.jp/000000/ffffff/200x200.png?text=' . str_replace(' ', '+', $extension_name) . '&css=%7B%22border-radius%22%3A%22%20100px%22%7D';
  $logo = @file_get_contents($url);

  if ($logo !== FALSE && $logo !== '') {
    file_put_contents('logo.png', $logo);
  }
}
