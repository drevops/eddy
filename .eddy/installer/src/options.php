<?php

/**
 * @file
 * The options, hints and defaults of the prompts, and the help text.
 */

declare(strict_types=1);

/**
 * Define the selectable extension types.
 *
 * @return array<string, string>
 *   Map of extension type to its label.
 */
function extension_type_options(): array {
  return [
    'module' => 'Module',
    'theme' => 'Theme',
  ];
}

/**
 * Define the hints shown under the focused extension type.
 *
 * @return array<string, string>
 *   Map of extension type to its hint.
 */
function extension_type_hints(): array {
  return [
    'module' => 'Adds features to a site through services, routes, forms and configuration.',
    'theme' => 'Sets how a site looks through Twig templates, CSS and JavaScript.',
  ];
}

/**
 * Define the selectable command wrappers.
 *
 * @return array<string, string>
 *   Map of command wrapper to its label.
 */
function command_wrapper_options(): array {
  return [
    'ahoy' => 'Ahoy',
    'makefile' => 'Makefile',
  ];
}

/**
 * Define the hints shown under the focused command wrapper.
 *
 * @return array<string, string>
 *   Map of command wrapper to its hint.
 */
function command_wrapper_hints(): array {
  return [
    'ahoy' => 'Adds .ahoy.yml for commands such as "ahoy build" and "ahoy test". Contributors install Ahoy to run them.',
    'makefile' => 'Adds a Makefile for commands such as "make build" and "make test". Most macOS and Linux systems already have Make.',
  ];
}

/**
 * Define the selectable development tools.
 *
 * @return array<string, string>
 *   Map of tool machine name to its label.
 */
function tool_options(): array {
  return [
    'phpcs' => 'PHPCS',
    'phpstan' => 'PHPStan',
    'rector' => 'Rector',
    'twigcs' => 'Twig CS Fixer',
    'sdc_devel' => 'SDC Devel',
    'composer_normalize' => 'Composer Normalize',
    'eslint' => 'ESLint',
    'stylelint' => 'Stylelint',
    'cspell' => 'CSpell',
    'jest' => 'Jest',
    'phpunit' => 'PHPUnit',
    'functional_javascript' => 'FunctionalJavascript tests',
    'renovate' => 'Renovate',
    'audit' => 'Audit',
    'release_drafter' => 'Release Drafter',
    'assign_author' => 'Assign author',
    'pr_template' => 'Pull request template',
  ];
}

/**
 * Define the hints shown under the focused development tool.
 *
 * @return array<string, string>
 *   Map of tool machine name to its hint.
 */
function tool_hints(): array {
  return [
    'phpcs' => 'Checks and fixes PHP against the Drupal, DrupalPractice, DrevOps and PHPCompatibility coding standards.',
    'phpstan' => 'Finds bugs in PHP through static analysis, with Drupal-aware rules.',
    'rector' => 'Rewrites deprecated Drupal code and applies PHP upgrade and code quality sets.',
    'twigcs' => 'Checks and fixes the formatting of Twig templates.',
    'sdc_devel' => 'Validates the Single Directory Components in components/ on the provisioned site.',
    'composer_normalize' => 'Checks and fixes the key order and formatting of composer.json.',
    'eslint' => 'Checks and fixes JavaScript, with Prettier formatting.',
    'stylelint' => 'Checks and fixes CSS.',
    'cspell' => 'Checks spelling across the code and documentation.',
    'jest' => 'Runs the JavaScript unit tests.',
    'phpunit' => 'Runs the PHP tests in tests/src.',
    'functional_javascript' => 'Runs browser tests in Chrome, locally or in a Selenium container.',
    'renovate' => 'Opens pull requests that update npm packages, GitHub Actions and other pinned versions.',
    'audit' => 'Uploads OpenSSF Scorecard, CodeQL and Semgrep results to GitHub code scanning.',
    'release_drafter' => 'Keeps a draft GitHub release listing the pull requests merged since the last release.',
    'assign_author' => 'Assigns each pull request without an assignee to its author.',
    'pr_template' => 'Prefills the description of each new pull request.',
  ];
}

/**
 * Define the tools pre-selected in the installation prompt.
 *
 * Themes ship Single Directory Components far more often than modules, so
 * SDC Devel starts checked for a theme only.
 *
 * @param string $type
 *   The extension type: 'module' or 'theme'.
 *
 * @return array<int, string>
 *   The machine names of the tools to start checked.
 */
function tool_default(string $type): array {
  $tools = array_keys(tool_options());

  return $type === 'theme' ? $tools : array_values(array_diff($tools, ['sdc_devel']));
}

/**
 * Check a machine name.
 *
 * @param string $machine_name
 *   The machine name.
 *
 * @return string|null
 *   The reason the machine name is not valid, or NULL when it is.
 */
function machine_name_error(string $machine_name): ?string {
  if ($machine_name === '') {
    return 'Machine name is required.';
  }

  if (!preg_match('/^[a-z][a-z0-9_]*$/', $machine_name)) {
    return 'Machine name must start with a lowercase letter and contain only lowercase letters, digits, and underscores.';
  }

  return NULL;
}

/**
 * Build the installation settings from the answers to the prompts.
 *
 * @param array $answers
 *   The answers, keyed by prompt.
 * @param array<int, string> $branches
 *   The branches the shipped workflows run on, or an empty array to read them
 *   from the committed workflow.
 * @param string|null $repository
 *   The GitHub repository the README badges name, as 'owner/name', or NULL to
 *   read it from the 'origin' remote.
 *
 * @return array
 *   The settings that the steps of 'install_steps()' take: 'name',
 *   'machine_name', 'type', 'drupal_versions', 'command_wrapper',
 *   'tools_remove', 'renovate_automerge', 'remove_examples',
 *   'remove_devcontainer', 'remove_agents', 'remove_self', 'branches' and
 *   'repository'.
 */
function install_settings(array $answers, array $branches, ?string $repository): array {
  return [
    'name' => (string) $answers['name'],
    'machine_name' => (string) $answers['machine_name'],
    'type' => (string) $answers['type'],
    'drupal_versions' => array_map(strval(...), (array) $answers['drupal_version']),
    'command_wrapper' => array_map(strval(...), (array) $answers['command_wrapper']),
    'tools_remove' => array_values(array_diff(array_keys(tool_options()), (array) $answers['tools'])),
    // A project without Renovate skips the prompt, which answers NULL.
    'renovate_automerge' => ($answers['renovate_automerge'] ?? TRUE) !== FALSE,
    // The prompt asks whether to keep the example scripts.
    'remove_examples' => !$answers['examples'],
    // The prompt asks whether to add the dev container.
    'remove_devcontainer' => !$answers['devcontainer'],
    // The prompt asks whether to keep the agent files.
    'remove_agents' => !$answers['agents'],
    'remove_self' => (bool) $answers['remove_self'],
    'branches' => $branches,
    // A configured GitHub repository is the one the badges name.
    'repository' => parse_github_repository((string) ($answers['github_repository'] ?? '')) ?? $repository,
  ];
}

/**
 * Render the next steps for a new project.
 *
 * @param array<string> $command_wrapper
 *   The selected command wrappers.
 * @param bool $committed
 *   Whether the installer committed the project, as it does for a GitHub
 *   repository it creates.
 *
 * @return string
 *   The next steps, 1 per line.
 */
function next_steps(array $command_wrapper, bool $committed = FALSE): string {
  $binaries = array_values(array_intersect_key(command_wrapper_binaries(), array_flip($command_wrapper)));
  $binary = $binaries[0] ?? NULL;

  $lines = ['Next steps:'];

  if (!$committed) {
    $lines[] = sprintf('  %d. Commit: git init && git add -A && git commit -m "Initial commit."', count($lines));
  }

  if ($binary === NULL) {
    $lines[] = sprintf('  %d. Build and check: follow the commands in CONTRIBUTING.md', count($lines));
  }
  else {
    $lines[] = sprintf('  %d. Build: %s build', count($lines), $binary);
    $lines[] = sprintf('  %1$d. Check: %2$s lint && %2$s test', count($lines), $binary);
  }

  $lines[] = sprintf('  %d. Docs: https://eddy.drevops.com', count($lines));

  return implode("\n", $lines);
}

/**
 * Define the selectable Drupal major versions.
 *
 * The canonical list of supported majors, used both to build the
 * installation prompt and to prune deselected majors in 'process()'.
 *
 * Extending support takes a new entry here and '#;< DRUPAL_<major>' blocks
 * wherever the existing majors have them. '.eddy/CLAUDE.md' lists every step.
 *
 * @return non-empty-array<int, string>
 *   Map of major version to its human-readable label. PHP casts the
 *   numeric-string keys to integers.
 */
function drupal_version_options(): array {
  return [
    '11' => 'Drupal 11',
    '12' => 'Drupal 12',
  ];
}

/**
 * Define the Drupal majors pre-selected in the installation prompt.
 *
 * A new extension targets current Drupal, so only the newest stable major
 * starts checked; older majors and a pre-release major are opted into. The
 * highest of these majors is the newest one with a stable release, which the
 * tooling's 'DRUPAL_STABLE_MAJOR' names as well.
 *
 * @return non-empty-list<string>
 *   The majors to start checked.
 */
function drupal_version_default(): array {
  return ['12'];
}

/**
 * Define the 'core_version_requirement' constraint of each Drupal major.
 *
 * A major starts at its lowest release with security support.
 *
 * @return non-empty-array<int, string>
 *   Map of Drupal major to its Composer constraint. PHP casts the
 *   numeric-string keys to integers.
 */
function drupal_version_constraints(): array {
  return [
    '11' => '^11.4',
    '12' => '^12',
  ];
}

/**
 * Define the PHP versions that each Drupal major supports.
 *
 * The 'test' matrix of '.github/workflows/test.yml' runs each major on the
 * lowest and the highest of its versions.
 *
 * @return non-empty-array<int, non-empty-list<string>>
 *   Map of Drupal major to its PHP versions, in ascending order. PHP casts the
 *   numeric-string keys to integers.
 */
function drupal_version_php_versions(): array {
  return [
    '11' => ['8.3', '8.4', '8.5'],
    '12' => ['8.5'],
  ];
}

/**
 * Define the removal footprint of each extension type beyond its blocks.
 *
 * An 'EXTENSION_<TYPE>' block holds the lines that only that type has. 'files'
 * lists the template files that only that type uses.
 *
 * The example extension is a module, so the files of its service, its settings
 * form and their tests are the module's. A theme's own file is its '.theme'
 * file.
 *
 * '.eddy/CLAUDE.md' describes what a theme keeps.
 *
 * @return array<string, array{
 *   files: list<string>,
 *   }>
 *   Map of extension type to its removal specification.
 */
function extension_type_specs(): array {
  return [
    'module' => [
      'files' => [
        'your_extension.install',
        'your_extension.links.menu.yml',
        'your_extension.module',
        'your_extension.routing.yml',
        'your_extension.services.yml',
        'config/schema/your_extension.schema.yml',
        'src/Form/YourExtensionForm.php',
        'src/YourExtensionService.php',
        'tests/src/Functional/YourExtensionFunctionalTest.php',
        'tests/src/Kernel/YourExtensionFormKernelTest.php',
        'tests/src/Kernel/YourExtensionHooksKernelTest.php',
        'tests/src/Kernel/YourExtensionServiceKernelTest.php',
        'tests/src/Unit/YourExtensionServiceUnitTest.php',
      ],
    ],
    'theme' => [
      'files' => ['your_extension.theme', 'tests/src/Unit/YourExtensionPreprocessUnitTest.php'],
    ],
  ];
}

/**
 * Print help.
 *
 * @param string $script
 *   The path of the installer, as it was run.
 */
function print_help(string $script = 'install.php'): void {
  $out = <<<EOF
Eddy - project installation.
----------------------------

Usage:
  php {$script}
  php {$script} github
  php {$script} github --dry-run

Run it from the root of a copy of the template. In an empty directory, it
downloads its own version of the template first.

The github command configures the GitHub repository of an existing project
and leaves its files untouched. It needs EDDY_GITHUB_TOKEN.

Options:
  --help                This help.
  --version             The Eddy version that the installer installs.
  --dry-run             With the github command: read the selected settings,
                        change nothing and print 1 line per difference on
                        stdout. Exits with 0 when the repository matches and
                        with 2 when the plan holds a difference or a setting
                        the token can't read.

Environment variables (to pre-fill prompts):
  Without a terminal, such as in CI, each prompt without its variable takes
  its default.

  INSTALL_NAME            Extension name. Defaults to My Extension.
  INSTALL_MACHINE_NAME    Extension machine name. Defaults to the extension
                          name in lowercase, with underscores for spaces.
  INSTALL_TYPE            Extension type: module or theme. Defaults to module.
  INSTALL_DRUPAL_VERSION  Target Drupal majors: comma-separated (e.g. 12).
                          Drupal 12 is targeted by default; CI runs against
                          every selected major. One or more of: 11, 12.
  INSTALL_COMMAND_WRAPPER Command wrapper: ahoy, makefile, or both
                          (comma-separated). Defaults to neither.
  INSTALL_TOOLS           Tools to keep: comma-separated. All are kept by
                          default, apart from sdc_devel for a module; list
                          only the ones to keep to drop the rest. One or more
                          of: phpcs, phpstan, rector, twigcs, sdc_devel,
                          composer_normalize, eslint, stylelint, cspell, jest,
                          phpunit, functional_javascript, renovate, audit,
                          release_drafter, assign_author, pr_template.
  INSTALL_RENOVATE_AUTOMERGE
                          Automerge Renovate updates: true or false. Defaults
                          to true. Read only when Renovate is kept.
  INSTALL_EXAMPLES        Keep example lifecycle scripts: true or false. They
                          are removed by default.
  INSTALL_DEVCONTAINER    Add a dev container: true or false. It is left out
                          by default.
  INSTALL_AGENTS          Keep AI agent files (AGENTS.md, CLAUDE.md and
                          .claude/settings.json): true or false. They are kept
                          by default.
  INSTALL_GITHUB          Configure the GitHub repository: true or false.
                          Defaults to false. Read only when EDDY_GITHUB_TOKEN
                          is set.
  INSTALL_GITHUB_REPOSITORY
                          GitHub repository to configure, as owner/name
                          (e.g. drevops/eddy). The README badges name it too.
                          Defaults to the GitHub origin remote of the clone
                          this directory is the root of, or to the token's
                          login and the machine name. Without the GitHub
                          setup, the badges default to the machine name.
  INSTALL_GITHUB_CREATE   Create the repository when it does not exist or
                          holds no commits, then commit the project and push
                          it: true or false. Defaults to true in an
                          installation and to false in the github command.
  INSTALL_GITHUB_VISIBILITY
                          Visibility of a created repository: public or
                          private. Defaults to public.
  INSTALL_GITHUB_SETTINGS Repository settings to apply: comma-separated. All
                          are applied by default. One or more of: general,
                          labels, security, immutable_releases,
                          release_environment, tag_ruleset, branch_ruleset.
  INSTALL_GITHUB_LABELS_PRUNE
                          Delete labels not in the list: true or false.
                          Defaults to false.
  INSTALL_REMOVE_SELF     Remove this script: true or false. Defaults to true.
  INSTALL_PROCEED         Proceed with installation: true or false. Defaults
                          to true.

Other environment variables:
  EDDY_GITHUB_TOKEN       GitHub token of the repository setup. Only this
                          variable is read, never GITHUB_TOKEN.
  INSTALL_BRANCHES        Branches the workflows run on: comma-separated names
                          or patterns (e.g. 1.x,2.x or main,[0-9]+.x).
                          Defaults to the push branches of the committed
                          .github/workflows/test.yml, or to [0-9]+.x after
                          the default branch of origin and the current
                          branch that [0-9]+.x doesn't match.
  INSTALL_GITHUB_API_URL  GitHub REST API URL. Defaults to
                          https://api.github.com.
  INSTALL_GITHUB_URL      URL that git pushes a created repository to.
                          Defaults to https://github.com.
  INSTALL_TEMPLATE_ARCHIVE
                          The .tar.gz archive to download in an empty
                          directory, as a URL or a path, with the template in
                          1 top-level directory, as GitHub builds it. Defaults
                          to the release archive of the installer's version,
                          or to the GitHub archive of a version without one.
  INSTALL_TEMPLATE_ARCHIVE_SHA256
                          The SHA-256 checksum that the archive in
                          INSTALL_TEMPLATE_ARCHIVE must match. Without it, the
                          installer warns that the archive is not verified.

EOF;
  print $out;
}

/**
 * Print the version of the template that the installer installs.
 *
 * A build without a version, such as one from a clone, prints 'development'.
 */
function print_version(): void {
  print (template_version(TEMPLATE_VERSION) ?? 'development') . "\n";
}
