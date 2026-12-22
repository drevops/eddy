<?php

/**
 * @file
 * The development tools of the project.
 */

declare(strict_types=1);

/**
 * Remove deselected development tools from the project.
 *
 * Removing a tool strips its '#;< DEV_<TOOL> ... #;> DEV_<TOOL>' blocks from
 * every project file. Markers for kept tools are stripped later by
 * 'remove_special_comments()'.
 *
 * It also removes the tool's files and directories listed in 'tool_specs()',
 * and the Claude permissions for its commands. The text in the tool's
 * 'replacements' is rewritten.
 *
 * The 'AGENTS.md' note on the quality tools that run in the build names only
 * the languages of the PHP and JavaScript linters that stay.
 *
 * '.eddy/CLAUDE.md' lists the steps for adding a tool.
 *
 * @param array<string> $tools_remove
 *   The machine names of the tools to remove.
 */
function remove_tools(array $tools_remove): void {
  $tools_remove = add_dependent_tools($tools_remove);
  $specs = tool_specs();
  $commands = [];

  foreach ($tools_remove as $tool) {
    if (!isset($specs[$tool])) {
      continue;
    }

    $spec = $specs[$tool];

    remove_tokens_with_content($spec['token']);

    $commands = [...$commands, ...($spec['commands'] ?? [])];

    foreach ($spec['files'] as $file) {
      @unlink($file);
    }

    foreach ($spec['dirs'] as $dir) {
      remove_dir($dir);
    }

    foreach ($spec['replacements'] ?? [] as $search => $replacement) {
      replace_string_content($search, $replacement);
    }
  }

  remove_claude_settings_commands($commands);

  // The NodeJS lint step of CI covers ESLint and Stylelint, so it goes only
  // when both are gone.
  $nodejs_lint = array_diff(['eslint', 'stylelint'], $tools_remove) !== [];

  if (!$nodejs_lint) {
    remove_tokens_with_content('DEV_NODEJS_LINT');
  }

  $php_lint = array_diff(['phpcs', 'phpstan', 'rector', 'twigcs', 'composer_normalize'], $tools_remove) !== [];

  if (!$php_lint && !$nodejs_lint && in_array('cspell', $tools_remove, TRUE)) {
    remove_tokens_with_content('DEV_LINT');
  }

  // '#;< DEV_NO_RELEASE_DRAFTER' marks the release steps that replace the
  // draft release of Release Drafter.
  if (!in_array('release_drafter', $tools_remove, TRUE)) {
    remove_tokens_with_content('DEV_NO_RELEASE_DRAFTER');
  }

  $languages = ['PHP' => $php_lint, 'JavaScript' => $nodejs_lint];
  replace_string_content(quality_tools_note(array_keys($languages)), quality_tools_note(array_keys(array_filter($languages))));

  remove_npm($tools_remove);
}

/**
 * Add the tools that go with the tools to remove.
 *
 * FunctionalJavascript tests run on PHPUnit, so removing PHPUnit removes them.
 *
 * @param array<string> $tools_remove
 *   The machine names of the tools to remove.
 *
 * @return array<string>
 *   The machine names, with the tools that go with them.
 */
function add_dependent_tools(array $tools_remove): array {
  if (in_array('phpunit', $tools_remove, TRUE) && !in_array('functional_javascript', $tools_remove, TRUE)) {
    $tools_remove[] = 'functional_javascript';
  }

  return $tools_remove;
}

/**
 * Render the 'AGENTS.md' note on the quality tools that run in the build.
 *
 * @param array<string> $languages
 *   The languages of the quality tools, such as 'PHP', in the order the note
 *   names them.
 *
 * @return string
 *   The note line with its line break, or an empty string for no languages.
 */
function quality_tools_note(array $languages): string {
  if ($languages === []) {
    return '';
  }

  return '- The ' . join_list($languages) . ' quality tools run from within the `build/` directory' . "\n";
}

/**
 * Define the removal footprint for each selectable development tool.
 *
 * A block removes whole lines, so text it can't remove, such as a line that
 * names the tool among other items, is rewritten instead. 'replacements' maps
 * the template text to the text without the tool.
 *
 * 'commands' lists the commands that the tool's blocks define in '.ahoy.yml'
 * and the 'Makefile', aliases included. '.claude/settings.json' holds no
 * blocks, so its permissions for these commands are removed by name.
 *
 * @return array<string, array{
 *   token: string,
 *   files: list<string>,
 *   dirs: list<string>,
 *   commands?: list<string>,
 *   replacements?: array<string, string>,
 *   }>
 *   Map of tool machine name to its removal specification.
 */
function tool_specs(): array {
  return [
    'phpcs' => [
      'token' => 'DEV_PHPCS',
      'files' => [],
      'dirs' => [],
    ],
    'phpstan' => [
      'token' => 'DEV_PHPSTAN',
      'files' => [],
      'dirs' => [],
      'commands' => ['phpstan-baseline'],
    ],
    'rector' => [
      'token' => 'DEV_RECTOR',
      'files' => [],
      'dirs' => [],
    ],
    'twigcs' => [
      'token' => 'DEV_TWIGCS',
      'files' => [],
      'dirs' => [],
    ],
    'sdc_devel' => [
      'token' => 'DEV_SDC',
      'files' => [],
      'dirs' => [],
      'commands' => ['lint-sdc'],
    ],
    'composer_normalize' => [
      'token' => 'DEV_COMPOSER_NORMALIZE',
      'files' => [],
      'dirs' => [],
    ],
    'eslint' => [
      'token' => 'DEV_ESLINT',
      'files' => [],
      'dirs' => [],
    ],
    'stylelint' => [
      'token' => 'DEV_STYLELINT',
      'files' => [],
      'dirs' => [],
    ],
    'cspell' => [
      'token' => 'DEV_CSPELL',
      'files' => [],
      'dirs' => [],
    ],
    'jest' => [
      'token' => 'DEV_JEST',
      'files' => ['js/your_extension.test.js'],
      'dirs' => [],
      'commands' => ['test-javascript', 'test-js'],
    ],
    'phpunit' => [
      'token' => 'DEV_PHPUNIT',
      'files' => [],
      'dirs' => ['tests'],
      'commands' => ['test-unit', 'test-kernel', 'test-functional'],
    ],
    'functional_javascript' => [
      'token' => 'DEV_FUNCTIONAL_JAVASCRIPT',
      'files' => [],
      'dirs' => ['tests/src/FunctionalJavascript'],
      'commands' => ['test-functional-javascript', 'browser-start', 'browser-stop'],
      'replacements' => [
        'XDebug state, WebDriver port, build directory' => 'XDebug state, build directory',
        'PHPUnit tests (Unit/, FunctionalJavascript/)' => 'PHPUnit tests (Unit/)',
        ', plus a FunctionalJavascript smoke test example with the theme installed as the default theme' => '',
        ' and the browser that the FunctionalJavascript tests use,' => '',
        // The export opens a backslash-continued recipe line in the 'Makefile',
        // so a closing marker after it would join the shell command.
        "\t" . 'export WEBDRIVER_PORT="$$(vendor/bin/eddy-info webdriver-port)" && \\' . "\n" => '',
      ],
    ],
    'renovate' => [
      'token' => 'DEV_RENOVATE',
      'files' => ['renovate.json'],
      'dirs' => [],
    ],
    'audit' => [
      'token' => 'DEV_AUDIT',
      'files' => ['.github/workflows/audit.yml'],
      'dirs' => [],
    ],
    'release_drafter' => [
      'token' => 'DEV_RELEASE_DRAFTER',
      'files' => ['.github/workflows/draft-release-notes.yml', '.github/release-drafter.yml'],
      'dirs' => [],
    ],
    'assign_author' => [
      'token' => 'DEV_ASSIGN_AUTHOR',
      'files' => ['.github/workflows/assign-author.yml'],
      'dirs' => [],
    ],
    'pr_template' => [
      'token' => 'DEV_PR_TEMPLATE',
      'files' => ['.github/PULL_REQUEST_TEMPLATE.md'],
      'dirs' => [],
    ],
  ];
}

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
 * List the tools that run on npm.
 *
 * @return list<string>
 *   The machine names of the tools.
 */
function npm_tools(): array {
  return ['eslint', 'stylelint', 'cspell', 'jest'];
}
