<?php

/**
 * @file
 * Npm and Renovate managers.
 */

declare(strict_types=1);

/**
 * Remove the npm steps when no selected tool runs on npm.
 *
 * Without any tool from 'npm_tools()' nothing runs npm, so the '#;< DEV_NPM'
 * blocks go, and the 'DEBUG' note in 'AGENTS.md' stops naming npm.
 *
 * @param array<string> $tools_remove
 *   The machine names of the tools to remove.
 */
function remove_npm(array $tools_remove): void {
  if (array_diff(npm_tools(), $tools_remove) !== []) {
    return;
  }

  remove_tokens_with_content('DEV_NPM');
  replace_string_content('(Composer, npm, Drush)', '(Composer, Drush)');
}

/**
 * Set the top-level 'automerge' of 'renovate.json'.
 *
 * Each list of scalars stays on 1 line, as the template writes it, so the
 * file changes only on the 'automerge' line.
 *
 * @param bool $automerge
 *   Whether Renovate merges its updates automatically.
 */
function set_renovate_automerge(bool $automerge): void {
  $file = 'renovate.json';
  $config = read_json_file($file);

  if ($config === NULL || ($config['automerge'] ?? NULL) === $automerge) {
    return;
  }

  $config['automerge'] = $automerge;

  write_json_file($file, $config, inline_lists: TRUE);
}

/**
 * Remove the configuration of a Renovate manager from 'renovate.json'.
 *
 * The manager goes from 'enabledManagers' and from the 'matchManagers' of
 * each package rule, and a rule left with no manager goes with it. A custom
 * manager, such as 'custom.regex', also takes the 'customManagers' entries
 * of its type, and the key goes once it's empty.
 *
 * The 'lockFileMaintenance' block goes once every manager left has no lock
 * file. An empty or missing 'enabledManagers' enables every manager, so the
 * block stays then.
 *
 * Each list of scalars stays on 1 line, as the template writes it, so the
 * file changes only where the manager goes.
 *
 * @param string $manager
 *   The manager, such as 'npm'.
 */
function remove_renovate_manager(string $manager): void {
  $file = 'renovate.json';
  $config = read_json_file($file);

  if ($config === NULL) {
    return;
  }

  $managers_without_lock_file = ['custom.regex', 'devcontainer', 'dockerfile', 'github-actions'];
  $without_manager = static fn(array $managers): array => array_values(array_filter($managers, static fn(mixed $item): bool => $item !== $manager));
  $updated = $config;

  if (is_array($updated['enabledManagers'] ?? NULL)) {
    $updated['enabledManagers'] = $without_manager($updated['enabledManagers']);
  }

  if (str_starts_with($manager, 'custom.') && is_array($updated['customManagers'] ?? NULL)) {
    $type = substr($manager, strlen('custom.'));
    $updated['customManagers'] = array_values(array_filter($updated['customManagers'], static fn(mixed $custom): bool => !is_array($custom) || ($custom['customType'] ?? NULL) !== $type));

    if ($updated['customManagers'] === []) {
      unset($updated['customManagers']);
    }
  }

  if (is_array($updated['packageRules'] ?? NULL)) {
    $rules = [];

    foreach ($updated['packageRules'] as $rule) {
      if (is_array($rule) && is_array($rule['matchManagers'] ?? NULL) && in_array($manager, $rule['matchManagers'], TRUE)) {
        $rule['matchManagers'] = $without_manager($rule['matchManagers']);

        if ($rule['matchManagers'] === []) {
          continue;
        }
      }

      $rules[] = $rule;
    }

    $updated['packageRules'] = $rules;
  }

  $managers = is_array($updated['enabledManagers'] ?? NULL) ? $updated['enabledManagers'] : [];
  $managers_with_lock_file = array_filter($managers, static fn(mixed $manager): bool => !in_array($manager, $managers_without_lock_file, TRUE));

  if ($managers !== [] && $managers_with_lock_file === []) {
    unset($updated['lockFileMaintenance']);
  }

  if ($updated === $config) {
    return;
  }

  write_json_file($file, $updated, inline_lists: TRUE);
}

/**
 * List the tools that run on npm.
 *
 * @return list<string>
 *   The machine names of the tools.
 */
function npm_tools(): array {
  return ['eslint', 'stylelint', 'cspell', 'jest'];
}
