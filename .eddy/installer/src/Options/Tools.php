<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Options;

/**
 * The development tools that a project can keep.
 */
class Tools {

  /**
   * Define the selectable development tools.
   *
   * @return array<string, string>
   *   Map of tool machine name to its label.
   */
  public static function options(): array {
    return [
      'phpcs' => 'PHPCS',
      'phpstan' => 'PHPStan',
      'rector' => 'Rector',
      'twigcs' => 'Twig CS Fixer',
      'twigstan' => 'TwigStan',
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
  public static function hints(): array {
    return [
      'phpcs' => 'Checks and fixes PHP against the Drupal, DrupalPractice, DrevOps and PHPCompatibility coding standards.',
      'phpstan' => 'Finds bugs in PHP through static analysis, with Drupal-aware rules.',
      'rector' => 'Rewrites deprecated Drupal code and applies PHP upgrade and code quality sets.',
      'twigcs' => 'Checks and fixes the formatting of Twig templates.',
      'twigstan' => 'Finds bugs in the Twig templates that declare their variables in a {% types %} tag.',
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
   * Themes ship templates and Single Directory Components far more often than
   * modules, so TwigStan and SDC Devel start checked for a theme only.
   *
   * @param string $type
   *   The extension type: 'module' or 'theme'.
   *
   * @return array<int, string>
   *   The machine names of the tools to start checked.
   */
  public static function defaults(string $type): array {
    $tools = array_keys(self::options());

    return $type === 'theme' ? $tools : array_values(array_diff($tools, ['twigstan', 'sdc_devel']));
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
  public static function specs(): array {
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
      'twigstan' => [
        'token' => 'DEV_TWIGSTAN',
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
          // The export opens a backslash-continued recipe line in the
          // 'Makefile', so a closing marker after it would join the shell
          // command.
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
   * Define the marks that show which development tools a project has.
   *
   * 1 mark is enough. A project of an earlier release holds the configuration
   * file of a tool, and a later one only its CI step or its line in the docs.
   * 'paths' lists files and directories, 'steps' the names of the steps in
   * '.github/workflows/test.yml', 'lines' the lines of 'CONTRIBUTING.md' and
   * 'packages' the 'require-dev' packages of 'composer.dev.json'.
   *
   * @return array<string, array{
   *   paths?: list<string>,
   *   steps?: list<string>,
   *   lines?: list<string>,
   *   packages?: list<string>,
   *   }>
   *   Map of tool machine name to its marks.
   */
  public static function marks(): array {
    return [
      'phpcs' => ['paths' => ['phpcs.xml'], 'steps' => ['Lint code with PHPCS']],
      'phpstan' => ['paths' => ['phpstan.neon'], 'steps' => ['Lint code with PHPStan']],
      'rector' => ['paths' => ['rector.php'], 'steps' => ['Lint code with Rector']],
      'twigcs' => ['paths' => ['.twig-cs-fixer.php'], 'steps' => ['Lint code with Twig CS Fixer']],
      'twigstan' => ['paths' => ['twigstan.php'], 'steps' => ['Lint code with TwigStan']],
      'sdc_devel' => ['steps' => ['Validate Single Directory Components'], 'packages' => ['drupal/sdc_devel']],
      'composer_normalize' => ['steps' => ['Lint composer.json with Composer Normalize']],
      'eslint' => [
        'paths' => ['.eslintrc.json', 'eslint.config.mjs'],
        'lines' => ['- ESLint checks JavaScript code.', '- JavaScript code analysis with ESLint.'],
      ],
      'stylelint' => [
        'paths' => ['.stylelintrc.js'],
        'lines' => ['- Stylelint checks CSS code.', '- CSS code analysis with Stylelint.'],
      ],
      'cspell' => ['paths' => ['.cspell.json'], 'steps' => ['Lint code with CSpell']],
      'jest' => ['paths' => ['jest.config.js'], 'steps' => ['Run JavaScript tests']],
      'phpunit' => ['paths' => ['phpunit.xml'], 'steps' => ['Run tests']],
      'functional_javascript' => ['paths' => ['tests/src/FunctionalJavascript']],
      'renovate' => ['paths' => ['renovate.json']],
      'audit' => ['paths' => ['.github/workflows/audit.yml']],
      'release_drafter' => ['paths' => ['.github/workflows/draft-release-notes.yml']],
      'assign_author' => ['paths' => ['.github/workflows/assign-author.yml']],
      'pr_template' => ['paths' => ['.github/PULL_REQUEST_TEMPLATE.md']],
    ];
  }

  /**
   * List the tools that run on npm.
   *
   * @return list<string>
   *   The machine names of the tools.
   */
  public static function npm(): array {
    return ['eslint', 'stylelint', 'cspell', 'jest'];
  }

  /**
   * Add the tools that go with the tools to remove.
   *
   * FunctionalJavascript tests run on PHPUnit, so removing PHPUnit removes
   * them.
   *
   * @param array<string> $tools_remove
   *   The machine names of the tools to remove.
   *
   * @return array<string>
   *   The machine names, with the tools that go with them.
   */
  public static function withDependents(array $tools_remove): array {
    if (in_array('phpunit', $tools_remove, TRUE) && !in_array('functional_javascript', $tools_remove, TRUE)) {
      $tools_remove[] = 'functional_javascript';
    }

    return $tools_remove;
  }

}
