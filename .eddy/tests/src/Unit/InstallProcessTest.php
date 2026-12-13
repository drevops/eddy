<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Tests\Traits\GitTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

use function get_files;
use function main;
use function process;

/**
 * In-process tests for the high-level orchestration functions in install.php.
 *
 * The functional 'InstallTest' exercises these paths end-to-end via a
 * subprocess and PCOV cannot capture coverage from there. The tests in
 * this class run the same logic in-process so PCOV records it.
 *
 * 'remove_self' is always passed as FALSE: '__FILE__' inside 'install.php'
 * resolves to the path of the loaded project root copy, not the copy inside
 * SUT. Passing TRUE would delete the source 'install.php'.
 */
#[Group('p6')]
final class InstallProcessTest extends UnitTestCase {

  use GitTrait;

  public static function setUpBeforeClass(): void {
    self::envSet('SCRIPT_RUN_SKIP', '1');
    require_once self::rootDir() . '/install.php';
    parent::setUpBeforeClass();
  }

  protected function setUp(): void {
    parent::setUp();
    $project_root = self::rootDir();
    self::locationsCopy($project_root, self::$sut, [], [
      '.idea',
      '.logs',
      '.phpunit.cache',
      '.artifacts',
      'build',
      '.eddy',
    ]);
    // No step reads '.eddy', so 1 file stands in for its hundreds and the
    // cases can still assert that the directory goes.
    File::copy($project_root . '/.eddy/CLAUDE.md', self::$sut . '/.eddy/CLAUDE.md');
    chdir(self::$sut);
  }

  /**
   * @param array<string> $command_wrapper
   * @param array<string> $expected_present
   * @param array<string> $expected_absent
   * @param array<string> $expected_claude_allow
   */
  #[DataProvider('dataProviderProcess')]
  public function testProcess(string $name, string $machine_name, string $type, array $command_wrapper, array $expected_present, array $expected_absent, array $expected_claude_allow): void {
    process($name, $machine_name, $type, ['10', '11'], $command_wrapper, [], FALSE, FALSE);

    foreach ($expected_present as $path) {
      $this->assertFileExists(self::$sut . '/' . $path, 'Expected to exist: ' . $path);
    }

    foreach ($expected_absent as $path) {
      $this->assertFileDoesNotExist(self::$sut . '/' . $path, 'Expected not to exist: ' . $path);
    }

    $paths = array_map(static fn(string $path): string => substr($path, strlen(self::$sut) + 1), File::scandir(self::$sut, [], TRUE));
    $this->assertSame([], array_values(preg_grep('/your_extension|YourExtension/', $paths) ?: []), 'Every path named after the template extension is renamed.');

    $claude_path = self::$sut . '/.claude/settings.json';
    $decoded = json_decode(File::read($claude_path), TRUE);
    $this->assertSame(['permissions' => ['allow' => $expected_claude_allow, 'deny' => []]], $decoded);

    $info_path = self::$sut . '/' . $machine_name . '.info.yml';
    $info = File::read($info_path);
    $this->assertStringNotContainsString('your_extension', $info);

    $readme = File::read(self::$sut . '/README.md');
    $this->assertStringContainsString($name, $readme);
    $this->assertStringContainsString('[Eddy](https://github.com/drevops/eddy)', $readme);
    $this->assertStringNotContainsString('img.shields.io/github/license', $readme, 'The README badge reads the license from GitHub, which finds no license file in the project.');
  }

  public static function dataProviderProcess(): \Iterator {
    $module_exists = [
      'my_extension.info.yml',
      'my_extension.install',
      'my_extension.libraries.yml',
      'my_extension.links.menu.yml',
      'my_extension.module',
      'my_extension.routing.yml',
      'my_extension.services.yml',
      'config/schema/my_extension.schema.yml',
      'src/Form/MyExtensionForm.php',
      'src/MyExtensionService.php',
      'tests/src/Unit/MyExtensionServiceUnitTest.php',
      'tests/src/Kernel/MyExtensionFormKernelTest.php',
      'tests/src/Kernel/MyExtensionHooksKernelTest.php',
      'tests/src/Kernel/MyExtensionServiceKernelTest.php',
      'tests/src/Functional/MyExtensionFunctionalTest.php',
      'tests/src/FunctionalJavascript/MyExtensionFunctionalJavascriptTestBase.php',
      'tests/src/FunctionalJavascript/MyExtensionSmokeFunctionalJavascriptTest.php',
      'css/my_extension.css',
      'js/my_extension.js',
      'js/my_extension.test.js',
      'README.md',
      'CONTRIBUTING.md',
      'RELEASING.md',
      'SECURITY.md',
      '.npmrc',
      '.github/workflows/audit.yml',
      'install.php',
    ];

    $module_not_exists = [
      'my_extension.theme',
      'your_extension.theme',
      'tests/src/Unit/MyExtensionPreprocessUnitTest.php',
      'your_extension.info.yml',
      'your_extension.install',
      'your_extension.module',
      'src/YourExtensionService.php',
      'src/Form/YourExtensionForm.php',
      'README.dist.md',
      'CONTRIBUTING.dist.md',
      'RELEASING.dist.md',
      'SECURITY.dist.md',
      'LICENSE.txt',
      'MIGRATION.md',
      'logo.svg',
      '.github/CODEOWNERS',
      '.github/workflows/eddy-test.yml',
      '.eddy',
    ];

    yield 'module, gha, ahoy' => [
      'My Extension', 'my_extension', 'module', ['ahoy'],
      array_merge($module_exists, ['.github/workflows', '.ahoy.yml']),
      array_merge($module_not_exists, ['.circleci', 'Makefile']),
      self::claudeAllow(['ahoy']),
    ];

    yield 'theme' => [
      'My Theme', 'my_theme', 'theme', ['ahoy'],
      [
        'my_theme.info.yml',
        'my_theme.libraries.yml',
        'my_theme.theme',
        'tests/src/Unit/MyThemePreprocessUnitTest.php',
        'tests/src/FunctionalJavascript/MyThemeFunctionalJavascriptTestBase.php',
        'tests/src/FunctionalJavascript/MyThemeSmokeFunctionalJavascriptTest.php',
        'css/my_theme.css',
        'js/my_theme.js',
        'js/my_theme.test.js',
        'README.md',
        'CONTRIBUTING.md',
        'RELEASING.md',
        'SECURITY.md',
        '.github/workflows',
        '.ahoy.yml',
      ],
      [
        'your_extension.info.yml',
        'my_theme.install',
        'my_theme.module',
        'my_theme.routing.yml',
        'my_theme.services.yml',
        'my_theme.links.menu.yml',
        'src',
        'config',
        'tests/src/Unit/MyThemeServiceUnitTest.php',
        'tests/src/Kernel',
        'tests/src/Functional',
        'your_extension.install',
        'your_extension.module',
        '.circleci',
        'Makefile',
      ],
      self::claudeAllow(['ahoy']),
    ];

    yield 'module, gha, makefile only' => [
      'My Extension', 'my_extension', 'module', ['makefile'],
      array_merge($module_exists, ['.github/workflows', 'Makefile']),
      array_merge($module_not_exists, ['.circleci', '.ahoy.yml']),
      self::claudeAllow(['make']),
    ];

    yield 'module, gha, both wrappers' => [
      'My Extension', 'my_extension', 'module', ['ahoy', 'makefile'],
      array_merge($module_exists, ['.github/workflows', '.ahoy.yml', 'Makefile']),
      array_merge($module_not_exists, ['.circleci']),
      self::claudeAllow(['ahoy', 'make']),
    ];

    yield 'module, gha, no wrappers' => [
      'My Extension', 'my_extension', 'module', [],
      array_merge($module_exists, ['.github/workflows']),
      array_merge($module_not_exists, ['.circleci', '.ahoy.yml', 'Makefile']),
      self::claudeAllow([]),
    ];
  }

  /**
   * List the template's Claude permission rules for the selected wrappers.
   *
   * @param array<int, string> $wrappers
   *   The commands of the selected wrappers: 'ahoy', 'make' or both.
   *
   * @return array<int, string>
   *   The rules of the template's '.claude/settings.json' for those wrappers,
   *   in their order there.
   */
  protected static function claudeAllow(array $wrappers): array {
    $settings = json_decode(File::read(self::rootDir() . '/.claude/settings.json'), TRUE);
    $permissions = is_array($settings) ? ($settings['permissions'] ?? NULL) : NULL;
    $allow = is_array($permissions) && is_array($permissions['allow'] ?? NULL) ? $permissions['allow'] : [];

    return array_values(array_filter($allow, static fn(mixed $rule): bool => is_string($rule) && in_array(strtok(substr($rule, 5), ' '), $wrappers, TRUE)));
  }

  /**
   * The '.info.yml' holds the keys of the extension type only.
   *
   * @param array<string, mixed> $expected
   */
  #[DataProvider('dataProviderProcessRendersInfoFile')]
  public function testProcessRendersInfoFile(string $name, string $machine_name, string $type, array $expected): void {
    process($name, $machine_name, $type, ['10', '11'], ['ahoy'], [], FALSE, FALSE);

    $this->assertSame($expected, Yaml::parse(File::read(self::$sut . '/' . $machine_name . '.info.yml')));
  }

  public static function dataProviderProcessRendersInfoFile(): \Iterator {
    yield 'module' => [
      'My Extension', 'my_extension', 'module',
      [
        'name' => 'My Extension',
        'type' => 'module',
        'description' => 'My Extension example.',
        'package' => 'Testing',
        'core_version_requirement' => '^10 || ^11',
        'dependencies' => ['drupal:config', 'drupal:user'],
      ],
    ];

    yield 'theme' => [
      'My Theme', 'my_theme', 'theme',
      [
        'name' => 'My Theme',
        'type' => 'theme',
        'description' => 'My Theme example.',
        'package' => 'Testing',
        'core_version_requirement' => '^10 || ^11',
        'base theme' => FALSE,
        'libraries' => ['my_theme/global'],
      ],
    ];
  }

  /**
   * The FunctionalJavascript base class installs a theme as the default theme
   * and enables a module.
   *
   * @param array<string> $expected_present
   * @param array<string> $expected_absent
   */
  #[DataProvider('dataProviderProcessRendersFunctionalJavascriptBase')]
  public function testProcessRendersFunctionalJavascriptBase(string $type, string $machine_name, string $class_name, array $expected_present, array $expected_absent): void {
    process('My Extension', $machine_name, $type, ['10', '11'], ['ahoy'], [], FALSE, FALSE);

    $base = File::read(self::$sut . '/tests/src/FunctionalJavascript/' . $class_name . 'FunctionalJavascriptTestBase.php');

    foreach ($expected_present as $needle) {
      $this->assertStringContainsString($needle, $base);
    }

    foreach ($expected_absent as $needle) {
      $this->assertStringNotContainsString($needle, $base);
    }
  }

  public static function dataProviderProcessRendersFunctionalJavascriptBase(): \Iterator {
    yield 'module' => ['module', 'my_extension', 'MyExtension', ["  protected \$defaultTheme = 'stark';\n", "  protected static \$modules = ['my_extension'];\n"], []];
    yield 'theme' => ['theme', 'my_theme', 'MyTheme', ["  protected \$defaultTheme = 'my_theme';\n\n  /**\n   * {@inheritdoc}\n   */\n  protected function setUp(): void {\n"], ['stark', '$modules']];
  }

  /**
   * The 'AGENTS.md' notes describe the extension type only.
   *
   * @param array<string> $tools_remove
   * @param array<string> $expected_present
   * @param array<string> $expected_absent
   */
  #[DataProvider('dataProviderProcessRendersExtensionTypeNotes')]
  public function testProcessRendersExtensionTypeNotes(string $type, string $machine_name, array $tools_remove, array $expected_present, array $expected_absent): void {
    process('My Extension', $machine_name, $type, ['10', '11'], ['ahoy'], $tools_remove, FALSE, FALSE);

    $agents = File::read(self::$sut . '/AGENTS.md');

    foreach ($expected_present as $line) {
      $this->assertMatchesRegularExpression('/^' . preg_quote($line, '/') . '/m', $agents, 'AGENTS.md misses the line: ' . $line);
    }

    foreach ($expected_absent as $line) {
      $this->assertStringNotContainsString($line, $agents);
    }
  }

  public static function dataProviderProcessRendersExtensionTypeNotes(): \Iterator {
    $module = [
      '- `src/` - Extension source code (services, forms, etc.)',
      '- `config/schema/` - Configuration schema definitions',
      '- **Service-based architecture**: Main functionality in services registered via `*.services.yml`',
      '- **Form integration**: Admin forms in `src/Form/` for configuration',
      '2. Develop My Extension code in `src/`',
    ];
    $module_tests = [
      '- `tests/src/` - PHPUnit tests (Unit/, Kernel/, Functional/)',
      '- **Test coverage**: Unit, kernel, and functional test examples provided',
    ];
    $theme = [
      "- `css/` and `js/` - Stylesheets and JavaScript behaviors of the theme's global library",
      '- **No base theme**: `base theme: false`',
      '- **Theme hooks**: `my_theme.theme` adds a `div[data-my_theme-time]` element to every page, which `js/my_theme.js` fills with the page load time',
      '- **Global library**: The `libraries` key in `my_theme.info.yml` attaches the `global` library from `my_theme.libraries.yml` to every page',
      '2. Develop your theme: Twig templates in `templates/`, hooks in `my_theme.theme`',
    ];
    $theme_tests = [
      '- `tests/src/` - PHPUnit tests (Unit/, FunctionalJavascript/)',
      '- **Test coverage**: Unit test example for the theme hooks provided, plus a FunctionalJavascript smoke test example with the theme installed as the default theme',
    ];
    $theme_unit_tests = [
      "- `tests/src/` - PHPUnit tests (Unit/)\n",
      "- **Test coverage**: Unit test example for the theme hooks provided\n",
    ];

    yield 'module' => ['module', 'my_extension', [], [...$module, ...$module_tests], [...$theme, ...$theme_tests, ...$theme_unit_tests]];
    yield 'theme' => ['theme', 'my_theme', [], [...$theme, ...$theme_tests], [...$module, ...$module_tests, ...$theme_unit_tests]];
    yield 'theme without FunctionalJavascript' => ['theme', 'my_theme', ['functional_javascript'], [...$theme, ...$theme_unit_tests], [...$module, ...$module_tests, ...$theme_tests]];
    yield 'theme without PHPUnit' => ['theme', 'my_theme', ['phpunit'], $theme, [...$module, ...$module_tests, ...$theme_tests, ...$theme_unit_tests]];
  }

  /**
   * A theme drops the module's directories, and keeps a directory that still
   * holds a project file.
   *
   * @param array<string> $tools_remove
   * @param array<string> $project_files
   * @param array<string> $expected_present
   * @param array<string> $expected_absent
   */
  #[DataProvider('dataProviderProcessRemovesThemeDirectories')]
  public function testProcessRemovesThemeDirectories(array $tools_remove, array $project_files, array $expected_present, array $expected_absent): void {
    foreach ($project_files as $path) {
      File::dump(self::$sut . '/' . $path, "<?php\n");
    }

    process('My Theme', 'my_theme', 'theme', ['10', '11'], ['ahoy'], $tools_remove, FALSE, FALSE);

    foreach ($expected_present as $dir) {
      $this->assertDirectoryExists(self::$sut . '/' . $dir);
    }

    foreach ($expected_absent as $dir) {
      $this->assertDirectoryDoesNotExist(self::$sut . '/' . $dir);
    }

    foreach ($project_files as $path) {
      $this->assertFileExists(self::$sut . '/' . $path);
    }
  }

  public static function dataProviderProcessRemovesThemeDirectories(): \Iterator {
    $module_dirs = ['src', 'config', 'tests/src/Kernel', 'tests/src/Functional'];

    yield 'every tool' => [[], [], ['tests/src/FunctionalJavascript', 'tests/src/Unit', 'css', 'js'], $module_dirs];
    yield 'no FunctionalJavascript' => [['functional_javascript'], [], ['tests/src/Unit', 'css', 'js'], [...$module_dirs, 'tests/src/FunctionalJavascript']];
    yield 'no PHPUnit' => [['phpunit'], [], ['css', 'js'], [...$module_dirs, 'tests']];
    yield 'project files' => [[], ['src/Helper.php', 'tests/src/Unit/HelperUnitTest.php'], ['src', 'tests/src/Unit'], ['src/Form', 'config', 'tests/src/Kernel', 'tests/src/Functional']];
  }

  /**
   * @param array<string> $tools_remove
   * @param array<string> $expected_absent
   * @param array<string> $expected_composer_dev_absent
   * @param array<string> $expected_package_json_absent
   * @param array<string> $expected_pipeline_absent
   */
  #[DataProvider('dataProviderProcessRemovesTools')]
  public function testProcessRemovesTools(array $tools_remove, array $expected_absent, array $expected_composer_dev_absent, array $expected_package_json_absent, array $expected_pipeline_absent): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy', 'makefile'], $tools_remove, FALSE, FALSE);

    foreach ($expected_absent as $path) {
      $this->assertFileDoesNotExist(self::$sut . '/' . $path, 'Expected removed: ' . $path);
    }

    $composer_dev = File::read(self::$sut . '/composer.dev.json');
    foreach ($expected_composer_dev_absent as $needle) {
      $this->assertStringNotContainsString($needle, $composer_dev, 'composer.dev.json should not contain: ' . $needle);
    }

    $package_json = File::exists(self::$sut . '/package.json') ? File::read(self::$sut . '/package.json') : '';
    foreach ($expected_package_json_absent as $needle) {
      $this->assertStringNotContainsString($needle, $package_json, 'package.json should not contain: ' . $needle);
    }

    $ahoy = File::read(self::$sut . '/.ahoy.yml');
    $makefile = File::read(self::$sut . '/Makefile');
    $gha = File::read(self::$sut . '/.github/workflows/test.yml');
    foreach ($expected_pipeline_absent as $needle) {
      $this->assertStringNotContainsString($needle, $ahoy, '.ahoy.yml should not contain: ' . $needle);
      $this->assertStringNotContainsString($needle, $makefile, 'Makefile should not contain: ' . $needle);
      $this->assertStringNotContainsString($needle, $gha, 'test.yml should not contain: ' . $needle);
    }
  }

  public static function dataProviderProcessRemovesTools(): \Iterator {
    yield 'phpcs' => [
      ['phpcs'],
      ['phpcs.xml'],
      ['drupal/coder', 'drevops/phpcs-standard', 'phpcompatibility/php-compatibility'],
      [],
      ['vendor/bin/phpcs', 'vendor/bin/phpcbf'],
    ];

    yield 'phpstan' => [
      ['phpstan'],
      ['phpstan.neon'],
      ['mglaman/phpstan-drupal', 'phpstan/extension-installer'],
      [],
      ['vendor/bin/phpstan', 'eddy-phpstan-baseline', 'phpstan-baseline'],
    ];

    yield 'rector' => [
      ['rector'],
      ['rector.php'],
      ['palantirnet/drupal-rector'],
      [],
      ['vendor/bin/rector'],
    ];

    yield 'twigcs' => [
      ['twigcs'],
      ['.twig-cs-fixer.php'],
      ['vincentlanglet/twig-cs-fixer'],
      [],
      ['vendor/bin/twig-cs-fixer'],
    ];

    yield 'sdc_devel' => [
      ['sdc_devel'],
      [],
      ['drupal/sdc_devel'],
      [],
      ['eddy-lint-sdc', 'lint-sdc', 'CI_IS_SDC_RUNNER', 'CI_SDC_DEVEL_IGNORE_FAILURE'],
    ];

    yield 'all php lint tools' => [
      ['phpcs', 'phpstan', 'rector', 'twigcs'],
      ['phpcs.xml', 'phpstan.neon', 'rector.php', '.twig-cs-fixer.php'],
      ['drupal/coder', 'mglaman/phpstan-drupal', 'palantirnet/drupal-rector', 'vincentlanglet/twig-cs-fixer'],
      [],
      ['vendor/bin/phpcs', 'vendor/bin/phpcbf', 'vendor/bin/phpstan', 'vendor/bin/rector', 'vendor/bin/twig-cs-fixer'],
    ];

    yield 'eslint' => [
      ['eslint'],
      ['.eslintrc.json', '.eslintignore', '.prettierrc.json', '.prettierignore'],
      ['[web-root]/.eslintrc.json', 'drupal-scaffold'],
      ['eslint-config-airbnb-base', 'eslint-plugin-prettier', '"prettier"', 'lint-js'],
      [],
    ];

    yield 'stylelint' => [
      ['stylelint'],
      ['.stylelintrc.js'],
      [],
      ['stylelint-config-standard', 'stylelint-order', 'lint-css'],
      [],
    ];

    yield 'cspell' => [
      ['cspell'],
      ['.cspell.json', '.cspell-project-words.txt'],
      [],
      ['"cspell"', 'lint-spell'],
      ['npm run lint-spell'],
    ];

    yield 'jest' => [
      ['jest'],
      ['jest.config.js', 'js/my_extension.test.js'],
      [],
      ['jest-environment-jsdom'],
      ['npm test'],
    ];

    yield 'eslint and stylelint' => [
      ['eslint', 'stylelint'],
      ['.eslintrc.json', '.stylelintrc.js'],
      [],
      ['"eslint"', '"stylelint"', 'npm run lint-js', 'npm run lint-css'],
      ['Running ESLint', 'NodeJS linters'],
    ];

    yield 'all npm tools' => [
      ['eslint', 'stylelint', 'cspell', 'jest'],
      ['.eslintrc.json', '.stylelintrc.js', '.cspell.json', '.cspell-project-words.txt', 'jest.config.js', 'js/my_extension.test.js', 'package.json', 'package-lock.json'],
      [],
      [],
      ['Running ESLint', 'NodeJS linters', 'npm run lint-spell', 'npm test', 'Setup Node.js', 'npm ci'],
    ];

    // Removing PHPUnit also removes FunctionalJavascript and its Selenium
    // driver, per the normalisation in 'remove_tools()'.
    yield 'phpunit' => [
      ['phpunit'],
      ['phpunit.xml', 'phpunit.d10.xml', 'tests'],
      ['phpunit/phpunit', 'phpspec/prophecy-phpunit', 'mikey179/vfsstream', 'lullabot/mink-selenium2-driver', 'behat/mink'],
      [],
      ['vendor/bin/phpunit', 'selenium'],
    ];

    yield 'functional_javascript' => [
      ['functional_javascript'],
      ['tests/src/FunctionalJavascript'],
      ['lullabot/mink-selenium2-driver'],
      [],
      ['selenium', 'functional-javascript'],
    ];

    yield 'renovate' => [
      ['renovate'],
      ['renovate.json'],
      [],
      [],
      [],
    ];

    yield 'audit' => [
      ['audit'],
      ['.github/workflows/audit.yml'],
      [],
      [],
      [],
    ];

    yield 'release_drafter' => [
      ['release_drafter'],
      ['.github/workflows/draft-release-notes.yml', '.github/release-drafter.yml'],
      [],
      [],
      [],
    ];

    yield 'assign_author' => [
      ['assign_author'],
      ['.github/workflows/assign-author.yml'],
      [],
      [],
      [],
    ];

    yield 'pr_template' => [
      ['pr_template'],
      ['.github/PULL_REQUEST_TEMPLATE.md'],
      [],
      [],
      [],
    ];
  }

  /**
   * Removing a tool removes exactly its 'require-dev' packages.
   *
   * @param array<string> $tools_remove
   * @param array<string> $expected
   */
  #[DataProvider('dataProviderProcessRemovesComposerDevPackages')]
  public function testProcessRemovesComposerDevPackages(array $tools_remove, array $expected): void {
    $before = self::composerDevPackages();

    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], $tools_remove, FALSE, FALSE);

    $removed = array_values(array_diff($before, self::composerDevPackages()));
    sort($removed);
    sort($expected);

    $this->assertSame($expected, $removed);
  }

  public static function dataProviderProcessRemovesComposerDevPackages(): \Iterator {
    $phpunit = [
      'phpunit/phpunit',
      'phpspec/prophecy-phpunit',
      'mikey179/vfsstream',
      'behat/mink',
      'behat/mink-browserkit-driver',
      'symfony/browser-kit',
      'symfony/css-selector',
      'symfony/dom-crawler',
    ];

    yield 'no tool' => [[], []];
    yield 'functional_javascript' => [['functional_javascript'], ['lullabot/mink-selenium2-driver']];
    yield 'sdc_devel' => [['sdc_devel'], ['drupal/sdc_devel']];
    yield 'phpunit' => [['phpunit'], [...$phpunit, 'lullabot/mink-selenium2-driver']];
    yield 'phpunit and functional_javascript' => [['phpunit', 'functional_javascript'], [...$phpunit, 'lullabot/mink-selenium2-driver']];
  }

  /**
   * Removing a tool or an extension type removes exactly the CSpell words no
   * file uses any more.
   *
   * @param array<string> $tools_remove
   * @param array<string> $expected
   */
  #[DataProvider('dataProviderProcessRemovesCspellWords')]
  public function testProcessRemovesCspellWords(array $tools_remove, array $expected, string $name = 'My Extension', bool $keep_script = FALSE, string $type = 'module'): void {
    if (!$keep_script) {
      File::remove(self::$sut . '/install.php');
    }

    $before = self::cspellWords();

    process($name, strtolower(str_replace(' ', '_', $name)), $type, ['10', '11', '12'], ['ahoy', 'makefile'], $tools_remove, FALSE, FALSE);

    // The rename of the extension rewrites these placeholders.
    $removed = array_values(array_diff($before, self::cspellWords(), ['alexskrypnyk', 'yournamespace', 'yourproject']));
    sort($removed);
    sort($expected);

    $this->assertSame($expected, $removed);
  }

  public static function dataProviderProcessRemovesCspellWords(): \Iterator {
    $phpcs = ['dealerdirect', 'phpcbf', 'phpcodesniffer', 'phpcompatibility', 'phpcs', 'squiz'];
    $phpstan = ['jangregor', 'mglaman'];
    $rector = ['palantirnet'];
    $twigcs = ['twigcsfixer', 'vincentlanglet'];
    $phpunit = ['behat', 'browserkit', 'codecov', 'mikey', 'phpspec', 'vfsstream'];
    $functional_javascript = ['chromedriver', 'headful', 'lullabot', 'webdriver'];
    $renovate = ['renovatebot'];
    $audit = ['sarif', 'semgrep'];
    $every_tool_but_cspell = ['phpcs', 'phpstan', 'rector', 'twigcs', 'sdc_devel', 'eslint', 'stylelint', 'jest', 'phpunit', 'functional_javascript', 'renovate', 'audit', 'release_drafter', 'assign_author', 'pr_template'];

    yield 'no tool' => [[], []];
    yield 'phpcs' => [['phpcs'], $phpcs];
    yield 'phpstan' => [['phpstan'], $phpstan];
    yield 'rector' => [['rector'], $rector];
    yield 'twigcs' => [['twigcs'], $twigcs];
    yield 'npm tools but CSpell' => [['eslint', 'stylelint', 'jest'], []];
    yield 'functional_javascript' => [['functional_javascript'], $functional_javascript];
    yield 'phpunit' => [['phpunit'], [...$phpunit, ...$functional_javascript]];
    yield 'renovate' => [['renovate'], $renovate];
    yield 'audit' => [['audit'], $audit];
    yield 'every tool but CSpell' => [$every_tool_but_cspell, [...$phpcs, ...$phpstan, ...$rector, ...$twigcs, ...$phpunit, ...$functional_javascript, ...$renovate, ...$audit]];
    yield 'word in the extension name' => [['phpunit'], [...array_diff($phpunit, ['behat']), ...$functional_javascript], 'Behat Tools'];
    yield 'kept install.php' => [['phpunit'], [], 'My Extension', TRUE];
    yield 'theme' => [[], ['noscript'], 'My Theme', FALSE, 'theme'];
    yield 'theme without PHPUnit' => [['phpunit'], [...$phpunit, ...$functional_javascript, 'noscript'], 'My Theme', FALSE, 'theme'];
    yield 'theme, kept install.php' => [[], [], 'My Theme', TRUE, 'theme'];
  }

  /**
   * The WebDriver settings in the PHPUnit files follow FunctionalJavascript.
   *
   * @param array<string> $tools_remove
   */
  #[DataProvider('dataProviderProcessRemovesWebdriverSettings')]
  public function testProcessRemovesWebdriverSettings(array $tools_remove, bool $expect): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], $tools_remove, FALSE, FALSE);

    foreach (['phpunit.xml', 'phpunit.d10.xml'] as $file) {
      $content = File::read(self::$sut . '/' . $file);
      $document = new \DOMDocument();
      $this->assertTrue($document->loadXML($content), $file . ' is not valid XML.');

      $this->assertSame($expect ? 1 : 0, self::countNodes($content, '//php/env[@name="MINK_DRIVER_ARGS_WEBDRIVER"]'), $file . ' MINK_DRIVER_ARGS_WEBDRIVER presence mismatch.');
      $this->assertSame($expect ? 1 : 0, self::countNodes($content, '//testsuite[@name="functional-javascript"]'), $file . ' functional-javascript suite presence mismatch.');
      $this->assertSame($expect, stripos($content, 'webdriver') !== FALSE, $file . ' WebDriver text presence mismatch.');
      // 'BrowserTestBase' reads these for Functional tests too.
      $this->assertSame(1, self::countNodes($content, '//php/env[@name="MINK_DRIVER_CLASS"]'), $file . ' misses MINK_DRIVER_CLASS.');
      $this->assertSame(1, self::countNodes($content, '//php/env[@name="MINK_DRIVER_ARGS"]'), $file . ' misses MINK_DRIVER_ARGS.');
      $this->assertStringNotContainsString('#;', $content, $file . ' keeps a marker line.');
    }
  }

  public static function dataProviderProcessRemovesWebdriverSettings(): \Iterator {
    yield 'FunctionalJavascript' => [[], TRUE];
    yield 'no FunctionalJavascript' => [['functional_javascript'], FALSE];
  }

  /**
   * The 'info' lines in 'AGENTS.md' name the WebDriver port only with
   * FunctionalJavascript.
   *
   * @param array<string> $tools_remove
   * @param array<string> $command_wrapper
   */
  #[DataProvider('dataProviderProcessRendersInfoText')]
  public function testProcessRendersInfoText(array $tools_remove, array $command_wrapper, bool $expect): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], $command_wrapper, $tools_remove, FALSE, FALSE);

    $agents = File::read(self::$sut . '/AGENTS.md');
    $items = $expect ? 'XDebug state, WebDriver port, build directory' : 'XDebug state, build directory';

    preg_match_all('/^- `[^`]+` - Print a read-only summary of .+$/m', $agents, $matches);
    $this->assertCount(max(1, count($command_wrapper)), $matches[0], 'AGENTS.md info line count mismatch.');

    foreach ($matches[0] as $line) {
      $this->assertStringContainsString('site URL, ' . $items . ', database path', $line);
    }

    $this->assertSame($expect, stripos($agents, 'webdriver') !== FALSE, 'AGENTS.md WebDriver text presence mismatch.');
  }

  public static function dataProviderProcessRendersInfoText(): \Iterator {
    $wrappers = ['both wrappers' => ['ahoy', 'makefile'], 'ahoy only' => ['ahoy'], 'makefile only' => ['makefile'], 'no wrappers' => []];

    foreach ($wrappers as $name => $command_wrapper) {
      yield $name . ', FunctionalJavascript' => [[], $command_wrapper, TRUE];
      yield $name . ', no FunctionalJavascript' => [['functional_javascript'], $command_wrapper, FALSE];
      yield $name . ', no PHPUnit' => [['phpunit'], $command_wrapper, FALSE];
    }
  }

  /**
   * The 'reset' note in 'CONTRIBUTING.md' names the browser only with
   * FunctionalJavascript.
   *
   * @param array<string> $tools_remove
   * @param array<string> $command_wrapper
   * @param array<string> $expected
   */
  #[DataProvider('dataProviderProcessRendersResetText')]
  public function testProcessRendersResetText(array $tools_remove, array $command_wrapper, array $expected): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], $command_wrapper, $tools_remove, FALSE, FALSE);

    $contributing = File::read(self::$sut . '/CONTRIBUTING.md');

    preg_match_all('/The `reset` command .+$/m', $contributing, $matches);
    $this->assertSame($expected, $matches[0], 'CONTRIBUTING.md reset note mismatch.');
  }

  public static function dataProviderProcessRendersResetText(): \Iterator {
    $wrappers = ['both wrappers' => ['ahoy', 'makefile'], 'ahoy only' => ['ahoy'], 'makefile only' => ['makefile'], 'no wrappers' => []];
    $browser = 'The `reset` command stops the development server and the browser that the FunctionalJavascript tests use, and removes the `build`, `.logs` and `vendor` directories.';
    $server = 'The `reset` command stops the development server and removes the `build`, `.logs` and `vendor` directories.';

    foreach ($wrappers as $name => $command_wrapper) {
      $wrapped = $command_wrapper !== [];
      yield $name . ', FunctionalJavascript' => [[], $command_wrapper, $wrapped ? [$browser] : []];
      yield $name . ', no FunctionalJavascript' => [['functional_javascript'], $command_wrapper, $wrapped ? [$server] : []];
      yield $name . ', no PHPUnit' => [['phpunit'], $command_wrapper, $wrapped ? [$server] : []];
    }
  }

  /**
   * The 'CONTRIBUTING.md' intro to the list of checking tools goes with the
   * last tool of the list.
   *
   * @param array<string> $tools_remove
   */
  #[DataProvider('dataProviderProcessRendersLintIntro')]
  public function testProcessRendersLintIntro(array $tools_remove, bool $expected): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy', 'makefile'], $tools_remove, FALSE, FALSE);

    $contributing = File::read(self::$sut . '/CONTRIBUTING.md');

    $this->assertSame($expected, str_contains($contributing, 'The following tools check the codebase'), 'CONTRIBUTING.md lint intro presence mismatch.');
  }

  public static function dataProviderProcessRendersLintIntro(): \Iterator {
    $linters = ['phpcs', 'phpstan', 'rector', 'twigcs', 'eslint', 'stylelint', 'cspell'];

    yield 'all tools' => [[], TRUE];
    yield 'only a PHP linter' => [array_values(array_diff($linters, ['phpstan'])), TRUE];
    yield 'only a Node.js linter' => [array_values(array_diff($linters, ['stylelint'])), TRUE];
    yield 'only CSpell' => [array_values(array_diff($linters, ['cspell'])), TRUE];
    yield 'no linters' => [$linters, FALSE];
  }

  /**
   * The 'AGENTS.md' notes on the quality tools and on 'DEBUG' name only the
   * toolchains of the selected tools.
   *
   * @param array<string> $tools_remove
   */
  #[DataProvider('dataProviderProcessRendersToolchainNotes')]
  public function testProcessRendersToolchainNotes(array $tools_remove, string $expected_languages, string $expected_commands): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], $tools_remove, FALSE, FALSE);

    $agents = File::read(self::$sut . '/AGENTS.md');

    preg_match_all('/^- The .* quality tools run from within the `build\/` directory$/m', $agents, $matches);
    $expected_note = $expected_languages === '' ? [] : ['- The ' . $expected_languages . ' quality tools run from within the `build/` directory'];
    $this->assertSame($expected_note, $matches[0], 'AGENTS.md quality tools note mismatch.');

    $this->assertStringContainsString('- `DEBUG` - Set to `1` to stream the full output of the underlying commands (' . $expected_commands . '). By default', $agents);
  }

  public static function dataProviderProcessRendersToolchainNotes(): \Iterator {
    $php_lint = ['phpcs', 'phpstan', 'rector', 'twigcs'];
    $npm = ['eslint', 'stylelint', 'cspell', 'jest'];

    yield 'every tool' => [[], 'PHP and JavaScript', 'Composer, npm, Drush'];
    yield 'no ESLint' => [['eslint'], 'PHP and JavaScript', 'Composer, npm, Drush'];
    yield 'no Stylelint' => [['stylelint'], 'PHP and JavaScript', 'Composer, npm, Drush'];
    yield 'no ESLint and Stylelint' => [['eslint', 'stylelint'], 'PHP', 'Composer, npm, Drush'];
    yield 'no npm tools' => [$npm, 'PHP', 'Composer, Drush'];
    yield 'no PHPCS' => [['phpcs'], 'PHP and JavaScript', 'Composer, npm, Drush'];
    yield 'no PHP lint tools' => [$php_lint, 'JavaScript', 'Composer, npm, Drush'];
    yield 'no PHP or JavaScript lint tools' => [[...$php_lint, 'eslint', 'stylelint'], '', 'Composer, npm, Drush'];
    yield 'no tools' => [[...$php_lint, ...$npm, 'sdc_devel', 'phpunit', 'functional_javascript', 'renovate', 'audit', 'release_drafter', 'assign_author', 'pr_template'], '', 'Composer, Drush'];
  }

  /**
   * The 'Makefile' 'test' recipe exports the WebDriver port, and installs the
   * tooling to read it, only with FunctionalJavascript.
   *
   * @param array<string> $tools_remove
   */
  #[DataProvider('dataProviderProcessRendersMakefileTestRecipe')]
  public function testProcessRendersMakefileTestRecipe(array $tools_remove, bool $expect_phpunit, bool $expect_webdriver): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], ['makefile'], $tools_remove, FALSE, FALSE);

    $makefile = File::read(self::$sut . '/Makefile');
    $export = "\t" . 'export WEBDRIVER_PORT="$$(vendor/bin/eddy-info webdriver-port)" && \\' . "\n";
    $phpunit = "\t" . 'pushd "build" >/dev/null || exit 1 && \\' . "\n\t" . 'php -d pcov.directory=.. vendor/bin/phpunit $(RUN_ARGS) && \\' . "\n\t" . 'popd >/dev/null || exit 1' . "\n";
    $recipe = "\t" . '$(call title,Running PHPUnit)' . "\n" . ($expect_webdriver ? $export : '') . $phpunit;

    $this->assertSame($expect_phpunit, str_contains($makefile, $recipe), 'Makefile PHPUnit recipe line mismatch.');
    $this->assertSame($expect_webdriver, stripos($makefile, 'webdriver') !== FALSE, 'Makefile WebDriver text presence mismatch.');
    $this->assertSame($expect_webdriver, preg_match('/^(?:[\w-]+ )*test(?: [\w-]+)*: tooling$/m', $makefile) === 1, 'Makefile test tooling prerequisite mismatch.');
  }

  public static function dataProviderProcessRendersMakefileTestRecipe(): \Iterator {
    yield 'FunctionalJavascript' => [[], TRUE, TRUE];
    yield 'no FunctionalJavascript' => [['functional_javascript'], TRUE, FALSE];
    yield 'no PHPUnit' => [['phpunit'], FALSE, FALSE];
  }

  /**
   * The browser setup in CI and in '.gitignore' follows FunctionalJavascript.
   *
   * @param array<string> $tools_remove
   */
  #[DataProvider('dataProviderProcessRemovesBrowserSetup')]
  public function testProcessRemovesBrowserSetup(array $tools_remove, bool $expect): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], $tools_remove, FALSE, FALSE);

    $workflow = File::read(self::$sut . '/.github/workflows/test.yml');
    $gitignore = File::read(self::$sut . '/.gitignore');

    $this->assertSame($expect, str_contains($workflow, "\n    services:\n"), 'test.yml services presence mismatch.');
    $this->assertSame($expect, str_contains($workflow, 'selenium'), 'test.yml Selenium presence mismatch.');
    $this->assertStringNotContainsString("\n\n\n", $workflow, 'test.yml holds a double blank line.');
    $this->assertSame($expect, preg_match('/^\/\.chromedriver$/m', $gitignore) === 1, '.gitignore chromedriver entry presence mismatch.');
    $this->assertStringNotContainsString('#;', $workflow . $gitignore, 'A file keeps a marker line.');
  }

  public static function dataProviderProcessRemovesBrowserSetup(): \Iterator {
    yield 'FunctionalJavascript' => [[], TRUE];
    yield 'no FunctionalJavascript' => [['functional_javascript'], FALSE];
    yield 'no PHPUnit' => [['phpunit'], FALSE];
  }

  /**
   * The example opt-out removes only the example lifecycle scripts.
   */
  #[DataProvider('dataProviderProcessExamples')]
  public function testProcessExamples(bool $remove_examples, bool $expect_exists): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], [], $remove_examples, FALSE);

    foreach (['assemble', 'provision', 'start', 'stop'] as $phase) {
      $path = self::$sut . '/scripts/' . $phase . '-example.sh';
      if ($expect_exists) {
        $this->assertFileExists($path, 'Expected to keep: ' . $path);
      }
      else {
        $this->assertFileDoesNotExist($path, 'Expected removed: ' . $path);
      }
    }

    // The 'scripts' directory stays as the location for project-local scripts.
    $this->assertDirectoryExists(self::$sut . '/scripts');
  }

  public static function dataProviderProcessExamples(): \Iterator {
    yield 'keep' => [FALSE, TRUE];
    yield 'remove' => [TRUE, FALSE];
  }

  /**
   * Files of an existing project outside the template stay untouched.
   *
   * @param array<string> $tools_remove
   */
  #[DataProvider('dataProviderProcessKeepsProjectFiles')]
  public function testProcessKeepsProjectFiles(array $tools_remove): void {
    // 'process()' rewrites each of these tokens in a file it walks.
    $content = "your_extension YourExtension type: module\n#;< META\nblock\n#;> META\n";
    $paths = [
      '.claude/settings.local.json',
      '.claude/skills/update-consumer-eddy/SKILL.md',
      '.claude/skills/project-skill/SKILL.md',
      '.chromedriver/chromedriver.log',
      'build/web/core/modules/system/system.info.yml',
      '.logs/your_extension.log',
      '.env',
    ];

    foreach ($paths as $path) {
      File::dump(self::$sut . '/' . $path, $content);
    }

    process('My Theme', 'my_theme', 'theme', ['10', '11'], ['ahoy'], $tools_remove, FALSE, FALSE);

    foreach ($paths as $path) {
      $this->assertSame($content, File::read(self::$sut . '/' . $path), 'Expected untouched: ' . $path);
    }

    $this->assertFileContainsString(self::$sut . '/my_theme.info.yml', 'type: theme');
  }

  public static function dataProviderProcessKeepsProjectFiles(): \Iterator {
    yield 'every tool' => [[]];
    // Without FunctionalJavascript, '.gitignore' does not list
    // '.chromedriver'.
    yield 'no FunctionalJavascript' => [['functional_javascript']];
  }

  /**
   * The 'AGENTS.md' wrapper blocks follow the command wrapper selection.
   *
   * @param array<string> $command_wrapper
   */
  #[DataProvider('dataProviderProcessRemovesWrapperDocs')]
  public function testProcessRemovesWrapperDocs(array $command_wrapper, bool $expect_make, bool $expect_ahoy): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], $command_wrapper, [], FALSE, FALSE);

    $agents = File::read(self::$sut . '/AGENTS.md');

    $make_rule = '`make lint` / `make lint-fix` - never `vendor/bin/phpcs`';
    $ahoy_rule = '`ahoy lint` / `ahoy lint-fix` - never `vendor/bin/phpcs`';
    $make_command = '- `make build` - Complete build';
    $ahoy_command = '- `ahoy build` - Complete build';

    $this->assertSame($expect_make, str_contains($agents, $make_rule), 'AGENTS.md make rule block presence mismatch.');
    $this->assertSame($expect_ahoy, str_contains($agents, $ahoy_rule), 'AGENTS.md ahoy rule block presence mismatch.');
    $this->assertSame($expect_make, str_contains($agents, $make_command), 'AGENTS.md make command list presence mismatch.');
    $this->assertSame($expect_ahoy, str_contains($agents, $ahoy_command), 'AGENTS.md ahoy command list presence mismatch.');
    $this->assertSame($expect_make, preg_match('/\bmake\b/i', $agents) === 1, 'AGENTS.md mentions make without the Makefile, or omits it with the Makefile.');
    $this->assertSame($expect_ahoy, preg_match('/\bahoy\b/i', $agents) === 1, 'AGENTS.md mentions Ahoy without it, or omits it with it.');
    $this->assertStringNotContainsString('(default)', $agents, 'AGENTS.md calls a wrapper the default.');
    $this->assertStringNotContainsString('(alternative)', $agents, 'AGENTS.md calls a wrapper the alternative.');
  }

  public static function dataProviderProcessRemovesWrapperDocs(): \Iterator {
    yield 'both wrappers' => [['ahoy', 'makefile'], TRUE, TRUE];
    yield 'ahoy only' => [['ahoy'], FALSE, TRUE];
    yield 'makefile only' => [['makefile'], TRUE, FALSE];
    yield 'no wrappers' => [[], FALSE, FALSE];
  }

  /**
   * The 'CONTRIBUTING.md' commands follow the command wrapper selection.
   *
   * @param array<string> $command_wrapper
   */
  #[DataProvider('dataProviderProcessRemovesContributingCommands')]
  public function testProcessRemovesContributingCommands(array $command_wrapper, bool $expect_make, bool $expect_ahoy): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], $command_wrapper, [], FALSE, FALSE);

    $contributing = File::read(self::$sut . '/CONTRIBUTING.md');
    $expect_wrapper = $expect_make || $expect_ahoy;
    $commands = '(build|assemble|start|provision|debug|lint|test)';

    $this->assertSame($expect_make, preg_match('/\bmake ' . $commands . '/', $contributing) === 1, 'CONTRIBUTING.md make command presence mismatch.');
    $this->assertSame($expect_ahoy, preg_match('/\bahoy ' . $commands . '/', $contributing) === 1, 'CONTRIBUTING.md ahoy command presence mismatch.');
    $this->assertSame($expect_wrapper, str_contains($contributing, 'The `build` command is a wrapper'), 'CONTRIBUTING.md wrapper text presence mismatch.');
    $this->assertSame(!$expect_wrapper, str_contains($contributing, 'vendor/bin/eddy-assemble'), 'CONTRIBUTING.md direct command presence mismatch.');
    $this->assertStringNotContainsString('#;', $contributing, 'CONTRIBUTING.md keeps a marker line.');
  }

  public static function dataProviderProcessRemovesContributingCommands(): \Iterator {
    yield from self::dataProviderProcessRemovesWrapperDocs();
  }

  /**
   * The 'CONTRIBUTING.md' prerequisites list the kept command wrappers, and
   * Ahoy is optional only next to Make.
   *
   * @param array<string> $command_wrapper
   * @param array<string> $expected
   */
  #[DataProvider('dataProviderProcessRendersContributingWrapperPrerequisites')]
  public function testProcessRendersContributingWrapperPrerequisites(array $command_wrapper, array $expected): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], $command_wrapper, [], FALSE, FALSE);

    $contributing = File::read(self::$sut . '/CONTRIBUTING.md');
    preg_match_all('/^   - (?:Make|\[Ahoy\].*)$/m', $contributing, $matches);

    $this->assertSame($expected, $matches[0]);
  }

  public static function dataProviderProcessRendersContributingWrapperPrerequisites(): \Iterator {
    yield 'both wrappers' => [['ahoy', 'makefile'], ['   - Make', '   - [Ahoy](https://github.com/ahoy-cli/ahoy), optional, as an alternative to `make`']];
    yield 'ahoy only' => [['ahoy'], ['   - [Ahoy](https://github.com/ahoy-cli/ahoy)']];
    yield 'makefile only' => [['makefile'], ['   - Make']];
    yield 'no wrappers' => [[], []];
  }

  /**
   * The 'AGENTS.md' text that names the command wrappers follows the selection.
   *
   * @param array<string> $command_wrapper
   * @param array<string> $expected_lines
   * @param array<string> $expected_phrases
   */
  #[DataProvider('dataProviderProcessRendersWrapperText')]
  public function testProcessRendersWrapperText(array $command_wrapper, array $expected_lines, array $expected_phrases): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], $command_wrapper, [], FALSE, FALSE);

    $agents = File::read(self::$sut . '/AGENTS.md');

    foreach ($expected_lines as $line) {
      $this->assertMatchesRegularExpression('/^' . preg_quote($line, '/') . '$/m', $agents, 'AGENTS.md misses the line: ' . $line);
    }

    foreach ($expected_phrases as $phrase) {
      $this->assertStringContainsString($phrase, $agents);
    }
  }

  public static function dataProviderProcessRendersWrapperText(): \Iterator {
    $tooling = static fn(string $runners): string => '- `scripts/eddy-tooling` - Installs the tooling package into `vendor/` from the constraint in `composer.dev.json`. ' . $runners . ' before the tooling commands';
    $wrapper_rule = static fn(string $binaries): array => ['When ' . $binaries . ' exposes a command for a task', 'extend the ' . $binaries . ' target'];

    yield 'both wrappers' => [
      ['ahoy', 'makefile'],
      [
        '**Using Make:**',
        '**Using Ahoy:**',
        '1. Build environment: `make build` or `ahoy build`',
        '3. Check standards: `make lint` or `ahoy lint`',
        '4. Run tests: `make test` or `ahoy test`',
        '5. Access site at the URL that `make info` or `ahoy info` reports',
        $tooling('The command wrappers and CI run it'),
      ],
      $wrapper_rule('`make` or `ahoy`'),
    ];

    yield 'ahoy only' => [
      ['ahoy'],
      [
        '**Using Ahoy:**',
        '1. Build environment: `ahoy build`',
        '3. Check standards: `ahoy lint`',
        '4. Run tests: `ahoy test`',
        '5. Access site at the URL that `ahoy info` reports',
        $tooling('The command wrappers and CI run it'),
      ],
      $wrapper_rule('`ahoy`'),
    ];

    yield 'makefile only' => [
      ['makefile'],
      [
        '**Using Make:**',
        '1. Build environment: `make build`',
        '3. Check standards: `make lint`',
        '4. Run tests: `make test`',
        '5. Access site at the URL that `make info` reports',
        $tooling('The command wrappers and CI run it'),
      ],
      $wrapper_rule('`make`'),
    ];

    yield 'no wrappers' => [
      [],
      [
        '- `scripts/eddy-tooling` - Install the tooling commands into `vendor/bin/`. Run it before the commands below',
        '- `vendor/bin/eddy-assemble` - Assemble codebase with dependencies',
        '- `build/vendor/bin/drush -l "$(vendor/bin/eddy-info site-url)" <command>` - Run Drush commands',
        'Run the linters and the tests with the commands that `CONTRIBUTING.md` lists.',
        '1. Build environment: `scripts/eddy-tooling`, then `vendor/bin/eddy-assemble`, `vendor/bin/eddy-start` and `vendor/bin/eddy-provision`',
        '3. Check standards: run the linters that `CONTRIBUTING.md` lists',
        '4. Run tests: run the tests that `CONTRIBUTING.md` lists',
        '5. Access site at the URL that `vendor/bin/eddy-info site-url` prints',
        $tooling('CI runs it'),
      ],
      ['**HARD RULE - run each tool exactly as `CONTRIBUTING.md` shows.** This project has no command wrapper'],
    ];
  }

  /**
   * The '.gitattributes' and '.editorconfig' wrapper entries follow the
   * command wrapper selection.
   *
   * @param array<string> $command_wrapper
   */
  #[DataProvider('dataProviderProcessRemovesWrapperConfig')]
  public function testProcessRemovesWrapperConfig(array $command_wrapper, bool $expect_make, bool $expect_ahoy): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], $command_wrapper, [], FALSE, FALSE);

    $gitattributes = File::read(self::$sut . '/.gitattributes');
    $editorconfig = File::read(self::$sut . '/.editorconfig');

    $this->assertSame($expect_make, preg_match('/^Makefile +export-ignore$/m', $gitattributes) === 1, '.gitattributes Makefile entry presence mismatch.');
    $this->assertSame($expect_ahoy, preg_match('/^\.ahoy\.yml +export-ignore$/m', $gitattributes) === 1, '.gitattributes .ahoy.yml entry presence mismatch.');
    $this->assertSame($expect_make, str_contains($editorconfig, '[Makefile*]'), '.editorconfig Makefile section presence mismatch.');
    $this->assertStringNotContainsString('#;', $gitattributes . $editorconfig, 'A wrapper config file keeps a marker line.');
    $this->assertStringEndsNotWith("\n\n", $editorconfig, '.editorconfig ends with a blank line.');
  }

  public static function dataProviderProcessRemovesWrapperConfig(): \Iterator {
    yield from self::dataProviderProcessRemovesWrapperDocs();
  }

  /**
   * The 'AGENTS.md' overview describes the extension rather than the template.
   */
  #[DataProvider('dataProviderProcessRendersOverview')]
  public function testProcessRendersOverview(string $name, string $machine_name, string $type, string $expected): void {
    process($name, $machine_name, $type, ['10', '11'], ['ahoy'], [], FALSE, FALSE);

    $agents = File::read(self::$sut . '/AGENTS.md');
    $overview = preg_match('/^## Overview\n(.*?)^## /ms', $agents, $matches) === 1 ? $matches[1] : '';

    $this->assertStringStartsWith("\n" . $expected . ' The project provides', $overview);
    $this->assertStringNotContainsStringIgnoringCase('template', $overview);
  }

  public static function dataProviderProcessRendersOverview(): \Iterator {
    yield 'module' => ['My Extension', 'my_extension', 'module', 'My Extension (`my_extension`) is a Drupal module.'];
    yield 'theme' => ['My Theme', 'my_theme', 'theme', 'My Theme (`my_theme`) is a Drupal theme.'];
  }

  /**
   * Removed blocks and lines leave no run of blank lines in a project file.
   *
   * @param array<string> $drupal_versions
   * @param array<string> $command_wrapper
   * @param array<string> $tools_remove
   */
  #[DataProvider('dataProviderProcessLeavesNoDoubleBlankLines')]
  public function testProcessLeavesNoDoubleBlankLines(array $drupal_versions, array $command_wrapper, array $tools_remove, string $type = 'module'): void {
    process('My Extension', 'my_extension', $type, $drupal_versions, $command_wrapper, $tools_remove, FALSE, FALSE);

    $files = get_files();
    $this->assertNotSame([], $files, 'The project holds no file.');

    foreach ($files as $file) {
      $content = File::read($file);
      $path = substr($file, strlen(File::cwd()) + 1);

      $this->assertStringNotContainsString("\n\n\n", $content, $path . ' holds a double blank line.');
      $this->assertStringStartsNotWith("\n", $content, $path . ' starts with a blank line.');
      $this->assertStringEndsNotWith("\n\n", $content, $path . ' ends with a blank line.');
    }
  }

  public static function dataProviderProcessLeavesNoDoubleBlankLines(): \Iterator {
    $tools = ['phpcs', 'phpstan', 'rector', 'twigcs', 'sdc_devel', 'eslint', 'stylelint', 'cspell', 'jest', 'phpunit', 'functional_javascript', 'renovate', 'audit', 'release_drafter', 'assign_author', 'pr_template'];

    yield 'both wrappers' => [['10', '11'], ['ahoy', 'makefile'], []];
    yield 'ahoy only' => [['10', '11'], ['ahoy'], []];
    yield 'makefile only' => [['10', '11'], ['makefile'], []];
    yield 'no wrappers' => [['10', '11'], [], []];
    yield 'all majors' => [['10', '11', '12'], ['ahoy'], []];
    yield 'd10 only' => [['10'], ['ahoy'], []];
    yield 'd11 only' => [['11'], ['ahoy'], []];
    yield 'd12 only' => [['12'], ['ahoy'], []];
    yield 'no FunctionalJavascript' => [['10', '11'], ['ahoy', 'makefile'], ['functional_javascript']];
    yield 'no PHPUnit' => [['10', '11'], ['ahoy', 'makefile'], ['phpunit']];
    yield 'd11 only, no PHPUnit' => [['11'], ['ahoy', 'makefile'], ['phpunit']];
    yield 'no Jest' => [['10', '11'], ['ahoy', 'makefile'], ['jest']];
    yield 'no PHP lint tools' => [['10', '11'], ['ahoy', 'makefile'], ['phpcs', 'phpstan', 'rector', 'twigcs']];
    yield 'no npm tools' => [['10', '11'], ['ahoy', 'makefile'], ['eslint', 'stylelint', 'cspell', 'jest']];
    yield 'no tools' => [['10', '11'], ['ahoy', 'makefile'], $tools];
    yield 'no tools, no wrappers' => [['10', '11'], [], $tools];
    yield 'theme' => [['10', '11'], ['ahoy', 'makefile'], [], 'theme'];
    yield 'theme, no FunctionalJavascript' => [['10', '11'], ['ahoy', 'makefile'], ['functional_javascript'], 'theme'];
    yield 'theme, no tools, no wrappers' => [['10', '11'], [], $tools, 'theme'];
  }

  /**
   * A kept 'install.php' keeps its marker syntax and stays valid PHP.
   *
   * @param array<string> $drupal_versions
   * @param array<string> $command_wrapper
   * @param array<string> $tools_remove
   */
  #[DataProvider('dataProviderProcessKeepsInstaller')]
  public function testProcessKeepsInstaller(string $type, array $drupal_versions, array $command_wrapper, array $tools_remove): void {
    $expected = self::installerMarkerLines();
    $this->assertNotSame([], $expected, 'install.php holds no "#;" line.');

    process('My Extension', 'my_extension', $type, $drupal_versions, $command_wrapper, $tools_remove, FALSE, FALSE);

    $this->assertSame($expected, self::installerMarkerLines(), 'install.php lost a line that holds "#;".');

    $lint = new Process([PHP_BINARY, '-l', 'install.php'], self::$sut);
    $lint->run();
    $this->assertTrue($lint->isSuccessful(), 'install.php is not valid PHP: ' . $lint->getOutput() . $lint->getErrorOutput());
  }

  public static function dataProviderProcessKeepsInstaller(): \Iterator {
    $tools = ['phpcs', 'phpstan', 'rector', 'twigcs', 'sdc_devel', 'eslint', 'stylelint', 'cspell', 'jest', 'phpunit', 'functional_javascript', 'renovate', 'audit', 'release_drafter', 'assign_author', 'pr_template'];

    yield 'module, all majors, both wrappers, every tool' => ['module', ['10', '11', '12'], ['ahoy', 'makefile'], []];
    yield 'module, Drupal 12, no wrapper, no tools' => ['module', ['12'], [], $tools];
    yield 'theme, Drupal 11, Makefile' => ['theme', ['11'], ['makefile'], []];
  }

  /**
   * @param array<string> $tools_remove
   * @param array<string> $expected_absent
   */
  #[DataProvider('dataProviderProcessRemovesGitattributes')]
  public function testProcessRemovesGitattributes(array $tools_remove, array $expected_absent): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], $tools_remove, FALSE, FALSE);

    $gitattributes = File::read(self::$sut . '/.gitattributes');
    foreach ($expected_absent as $needle) {
      $this->assertStringNotContainsString($needle, $gitattributes, '.gitattributes should not export-ignore: ' . $needle);
    }
  }

  public static function dataProviderProcessRemovesGitattributes(): \Iterator {
    yield 'phpcs' => [['phpcs'], ['phpcs.xml']];
    yield 'phpstan' => [['phpstan'], ['phpstan.neon']];
    yield 'rector' => [['rector'], ['rector.php']];
    yield 'twigcs' => [['twigcs'], ['.twig-cs-fixer.php']];
    yield 'eslint' => [['eslint'], ['.eslintrc.json', '.eslintignore', '.prettierrc.json', '.prettierignore']];
    yield 'stylelint' => [['stylelint'], ['.stylelintrc.js']];
    yield 'cspell' => [['cspell'], ['.cspell.json', '.cspell-project-words.txt']];
    yield 'jest' => [['jest'], ['jest.config.js']];
    yield 'phpunit' => [['phpunit'], ['phpunit.xml', 'phpunit.d10.xml']];
    yield 'renovate' => [['renovate'], ['renovate.json']];
    yield 'all npm tools' => [['eslint', 'stylelint', 'cspell', 'jest'], ['.npmrc', '.skip_npm_build', 'package-lock.json', 'package.json']];
  }

  /**
   * A project gets its own release guide and security policy, not Eddy's.
   */
  public function testProcessRendersProjectGuides(): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], [], FALSE, FALSE, [], NULL, 'owner/my_extension');

    $releasing = File::read(self::$sut . '/RELEASING.md');
    $security = File::read(self::$sut . '/SECURITY.md');

    $this->assertStringStartsWith("# Release My Extension\n", $releasing);
    $this->assertStringContainsString('`git@git.drupal.org:project/my_extension.git`', $releasing);
    $this->assertStringNotContainsString('installer-signing', $releasing, 'RELEASING.md is the release guide of Eddy.');
    $this->assertStringContainsString('Drupal Security Team', $security);
    $this->assertStringNotContainsString('alex@drevops.com', $security, 'SECURITY.md is the security policy of Eddy.');
    $this->assertFileDoesNotExist(self::$sut . '/RELEASING.dist.md');
    $this->assertFileDoesNotExist(self::$sut . '/SECURITY.dist.md');
  }

  /**
   * The Scorecard badge goes with the code scanning workflow.
   *
   * @param array<string> $tools_remove
   */
  #[DataProvider('dataProviderProcessRemovesScorecardBadge')]
  public function testProcessRemovesScorecardBadge(array $tools_remove, bool $expect): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], $tools_remove, FALSE, FALSE, [], NULL, 'owner/my_extension');

    $readme = File::read(self::$sut . '/README.md');
    $contributing = File::read(self::$sut . '/CONTRIBUTING.md');

    $this->assertSame($expect, str_contains($readme, '[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/owner/my_extension/badge)](https://scorecard.dev/viewer/?uri=github.com/owner/my_extension)'), 'README.md Scorecard badge presence mismatch.');
    $this->assertSame($expect, str_contains($contributing, 'The `Audit` workflow, `audit.yml`'), 'CONTRIBUTING.md code scanning note presence mismatch.');
    $this->assertSame($expect, File::exists(self::$sut . '/.github/workflows/audit.yml'), 'audit.yml presence mismatch.');
  }

  public static function dataProviderProcessRemovesScorecardBadge(): \Iterator {
    yield 'code scanning' => [[], TRUE];
    yield 'no code scanning' => [['audit'], FALSE];
  }

  /**
   * The GitHub automations and their notes go with their tools.
   *
   * @param array<string> $tools_remove
   */
  #[DataProvider('dataProviderProcessRemovesGithubAutomations')]
  public function testProcessRemovesGithubAutomations(array $tools_remove, bool $expect_release_drafter, bool $expect_assign_author, bool $expect_pr_template): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], $tools_remove, FALSE, FALSE);

    $releasing = File::read(self::$sut . '/RELEASING.md');
    $agents = File::read(self::$sut . '/AGENTS.md');

    $this->assertSame($expect_release_drafter, File::exists(self::$sut . '/.github/workflows/draft-release-notes.yml'), 'draft-release-notes.yml presence mismatch.');
    $this->assertSame($expect_release_drafter, File::exists(self::$sut . '/.github/release-drafter.yml'), 'release-drafter.yml presence mismatch.');
    $this->assertSame($expect_release_drafter, str_contains($releasing, '| `Draft release notes` | `draft-release-notes.yml` |'), 'RELEASING.md Draft release notes row presence mismatch.');
    $this->assertSame($expect_release_drafter, str_contains($releasing, 'click **Edit** on the draft release'), 'RELEASING.md draft release step presence mismatch.');
    $this->assertSame(!$expect_release_drafter, str_contains($releasing, 'click **Draft a new release**'), 'RELEASING.md new release step presence mismatch.');
    $this->assertSame(1, preg_match_all('/^3\. On the \*\*Releases\*\* page/m', $releasing), 'RELEASING.md holds more or fewer than 1 release step.');
    $this->assertSame($expect_release_drafter, str_contains($agents, '`.github/workflows/draft-release-notes.yml`'), 'AGENTS.md release notes note presence mismatch.');

    $this->assertSame($expect_assign_author, File::exists(self::$sut . '/.github/workflows/assign-author.yml'), 'assign-author.yml presence mismatch.');
    $this->assertSame($expect_assign_author, str_contains($agents, '`.github/workflows/assign-author.yml`'), 'AGENTS.md pull request assignment note presence mismatch.');

    $this->assertSame($expect_pr_template, File::exists(self::$sut . '/.github/PULL_REQUEST_TEMPLATE.md'), 'PULL_REQUEST_TEMPLATE.md presence mismatch.');
    $this->assertSame($expect_pr_template, str_contains($agents, '`.github/PULL_REQUEST_TEMPLATE.md`'), 'AGENTS.md pull request template note presence mismatch.');

    $this->assertStringNotContainsString('#;', $releasing . $agents, 'A file keeps a marker line.');
  }

  public static function dataProviderProcessRemovesGithubAutomations(): \Iterator {
    yield 'every automation' => [[], TRUE, TRUE, TRUE];
    yield 'no Release Drafter' => [['release_drafter'], FALSE, TRUE, TRUE];
    yield 'no assign author' => [['assign_author'], TRUE, FALSE, TRUE];
    yield 'no pull request template' => [['pr_template'], TRUE, TRUE, FALSE];
    yield 'no automation' => [['release_drafter', 'assign_author', 'pr_template'], FALSE, FALSE, FALSE];
  }

  /**
   * The npm manifests and the Node.js lint setup stay while any npm tool does.
   *
   * @param array<string> $tools_remove
   */
  #[DataProvider('dataProviderProcessRemovesNpm')]
  public function testProcessRemovesNpm(array $tools_remove, bool $expect_npm): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy', 'makefile'], $tools_remove, FALSE, FALSE);

    $workflow = File::read(self::$sut . '/.github/workflows/test.yml');
    $gitattributes = File::read(self::$sut . '/.gitattributes');
    $editorconfig = File::read(self::$sut . '/.editorconfig');

    $this->assertSame($expect_npm, File::exists(self::$sut . '/package.json'), 'package.json presence mismatch.');
    $this->assertSame($expect_npm, File::exists(self::$sut . '/package-lock.json'), 'package-lock.json presence mismatch.');
    $this->assertSame($expect_npm, File::exists(self::$sut . '/.npmrc'), '.npmrc presence mismatch.');
    $this->assertSame($expect_npm, str_contains($workflow, '- name: Setup Node.js'), 'test.yml Node.js setup presence mismatch.');
    $this->assertSame($expect_npm, str_contains($workflow, 'run: npm ci --ignore-scripts'), 'test.yml npm install presence mismatch.');
    $this->assertSame($expect_npm, preg_match('/^package\.json +export-ignore$/m', $gitattributes) === 1, '.gitattributes package.json entry presence mismatch.');
    $this->assertSame($expect_npm, str_contains($editorconfig, '[package.json]'), '.editorconfig package.json section presence mismatch.');
    $this->assertStringNotContainsString("\n\n\n", $editorconfig, '.editorconfig holds a double blank line.');
    $this->assertStringNotContainsString('#;', $workflow . $gitattributes . $editorconfig, 'A file keeps a marker line.');
  }

  public static function dataProviderProcessRemovesNpm(): \Iterator {
    yield 'every npm tool' => [['eslint', 'stylelint', 'cspell', 'jest'], FALSE];
    yield 'every tool' => [['phpcs', 'phpstan', 'rector', 'twigcs', 'sdc_devel', 'eslint', 'stylelint', 'cspell', 'jest', 'phpunit', 'functional_javascript', 'renovate', 'audit', 'release_drafter', 'assign_author', 'pr_template'], FALSE];
    yield 'all npm tools but ESLint' => [['stylelint', 'cspell', 'jest'], TRUE];
    yield 'all npm tools but Stylelint' => [['eslint', 'cspell', 'jest'], TRUE];
    yield 'all npm tools but CSpell' => [['eslint', 'stylelint', 'jest'], TRUE];
    yield 'all npm tools but Jest' => [['eslint', 'stylelint', 'cspell'], TRUE];
    yield 'ESLint only' => [['eslint'], TRUE];
    yield 'no npm tool' => [['phpcs', 'phpstan'], TRUE];
    yield 'no tool' => [[], TRUE];
  }

  /**
   * The npm configuration of 'renovate.json' stays while any npm tool does.
   *
   * @param array<string> $tools_remove
   */
  #[DataProvider('dataProviderProcessRemovesRenovateNpm')]
  public function testProcessRemovesRenovateNpm(array $tools_remove, bool $expect_npm): void {
    // The dev container keeps its manager, so only the npm configuration and
    // the image managers can go.
    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], $tools_remove, FALSE, FALSE, remove_devcontainer: FALSE);

    $renovate = File::read(self::$sut . '/renovate.json');
    $config = json_decode($renovate, TRUE);
    $this->assertIsArray($config);
    $rules = $config['packageRules'] ?? NULL;
    $this->assertIsArray($rules);

    $this->assertSame($expect_npm, str_contains($renovate, 'npm'), 'renovate.json npm presence mismatch.');
    $this->assertSame($expect_npm, array_key_exists('lockFileMaintenance', $config), 'renovate.json lock file maintenance presence mismatch.');
    $this->assertSame($expect_npm, $config === self::renovateWithoutEddyManagers(), 'renovate.json differs from the template without its image managers only without npm.');
    $this->assertSame($expect_npm ? ['github-actions', 'npm', 'devcontainer'] : ['github-actions', 'devcontainer'], $config['enabledManagers'] ?? NULL, 'renovate.json enabled managers mismatch.');
    $this->assertContains(['matchPackageNames' => ['*'], 'groupName' => 'all dependencies', 'groupSlug' => 'all'], $rules, 'renovate.json keeps the rule that groups every update.');
    $this->assertSame('3 days', $config['minimumReleaseAge'] ?? NULL, 'renovate.json keeps the 3-day release age.');
    $this->assertSame($expect_npm, in_array(['matchManagers' => ['npm'], 'matchDepTypes' => ['dependencies'], 'groupName' => 'runtime dependencies', 'groupSlug' => 'runtime', 'automerge' => FALSE], $rules, TRUE), 'renovate.json keeps the runtime dependencies out of automerge while npm stays.');
  }

  #[DataProvider('dataProviderProcessRenovateAutomerge')]
  public function testProcessRenovateAutomerge(bool $automerge): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], [], FALSE, FALSE, remove_devcontainer: FALSE, renovate_automerge: $automerge);

    $config = json_decode(File::read(self::$sut . '/renovate.json'), TRUE);
    $this->assertIsArray($config);

    $this->assertSame($automerge, $config['automerge'] ?? NULL, 'renovate.json automerge mismatch.');
    $this->assertSame(['automerge' => $automerge] + self::renovateWithoutEddyManagers(), ['automerge' => $automerge] + $config, 'renovate.json differs from the template in more than its automerge.');
    $lock_file_maintenance = $config['lockFileMaintenance'] ?? NULL;
    $this->assertIsArray($lock_file_maintenance);
    $this->assertFalse($lock_file_maintenance['automerge'] ?? NULL, 'renovate.json keeps lock file maintenance out of automerge.');
    $this->assertSame('3 days', $config['minimumReleaseAge'] ?? NULL, 'renovate.json keeps the 3-day release age.');
  }

  public static function dataProviderProcessRenovateAutomerge(): \Iterator {
    yield 'on' => [TRUE];
    yield 'off' => [FALSE];
  }

  public static function dataProviderProcessRemovesRenovateNpm(): \Iterator {
    yield 'every npm tool' => [['eslint', 'stylelint', 'cspell', 'jest'], FALSE];
    yield 'every tool but Renovate' => [['phpcs', 'phpstan', 'rector', 'twigcs', 'sdc_devel', 'eslint', 'stylelint', 'cspell', 'jest', 'phpunit', 'functional_javascript'], FALSE];
    yield 'all npm tools but ESLint' => [['stylelint', 'cspell', 'jest'], TRUE];
    yield 'all npm tools but Stylelint' => [['eslint', 'cspell', 'jest'], TRUE];
    yield 'all npm tools but CSpell' => [['eslint', 'stylelint', 'jest'], TRUE];
    yield 'all npm tools but Jest' => [['eslint', 'stylelint', 'cspell'], TRUE];
    yield 'no npm tool' => [['phpcs', 'phpstan'], TRUE];
    yield 'no tool' => [[], TRUE];
  }

  /**
   * Read the template's 'renovate.json' without the managers of its image.
   *
   * The 'dockerfile' and 'custom.regex' managers update only the template's
   * own image, so every project loses them, their package rules and the
   * custom managers.
   *
   * @return array<mixed>
   *   The configuration.
   */
  protected static function renovateWithoutEddyManagers(): array {
    $config = json_decode(File::read(self::rootDir() . '/renovate.json'), TRUE);
    self::assertIsArray($config);
    $eddy = ['dockerfile', 'custom.regex'];

    $other = static fn(mixed $manager): bool => !in_array($manager, $eddy, TRUE);

    $config['enabledManagers'] = array_values(array_filter((array) $config['enabledManagers'], $other));
    $config['packageRules'] = array_values(array_filter((array) $config['packageRules'], static fn(mixed $rule): bool => !is_array($rule) || array_filter((array) ($rule['matchManagers'] ?? ['*']), $other) !== []));
    unset($config['customManagers']);

    return $config;
  }

  /**
   * The 'package.json' description names the extension once.
   */
  public function testProcessRendersPackageDescription(): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], [], FALSE, FALSE);

    $package = json_decode(File::read(self::$sut . '/package.json'), TRUE);
    $this->assertIsArray($package);

    $this->assertSame('Provides my_extension functionality.', $package['description'] ?? NULL);
  }

  /**
   * Deselecting a Drupal major prunes its CI matrix corners.
   *
   * @param array<string> $drupal_versions
   * @param array<string> $expected_present
   * @param array<string> $expected_absent
   */
  #[DataProvider('dataProviderProcessRemovesDrupalVersions')]
  public function testProcessRemovesDrupalVersions(array $drupal_versions, string $ci_file, array $expected_present, array $expected_absent): void {
    process('My Extension', 'my_extension', 'module', $drupal_versions, ['ahoy'], [], FALSE, FALSE);

    $content = File::read(self::$sut . '/' . $ci_file);

    foreach ($expected_present as $needle) {
      $this->assertStringContainsString($needle, $content, $ci_file . ' should contain corner: ' . $needle);
    }

    foreach ($expected_absent as $needle) {
      $this->assertStringNotContainsString($needle, $content, $ci_file . ' should not contain corner: ' . $needle);
    }

    $this->assertStringNotContainsString('#;', $content, $ci_file . ' should not retain special-comment markers.');
  }

  public static function dataProviderProcessRemovesDrupalVersions(): \Iterator {
    $d10 = ['lint-d10', 'test-php-min-d10-stable', 'test-php-max-d10-stable'];
    $d11 = ['lint-d11', 'test-php-min-d11-stable', 'test-php-max-d11-stable', 'test-php-min-d11-legacy', 'test-php-max-d11-canary'];
    $d12 = ['lint-d12', 'test-php-min-d12-stable', 'test-php-max-d12-stable', 'test-php-min-d12-legacy', 'test-php-max-d12-canary'];

    $ci_file = '.github/workflows/test.yml';

    yield 'all majors' => [['10', '11', '12'], $ci_file, array_merge($d10, $d11, $d12), []];
    yield 'd10 and d11' => [['10', '11'], $ci_file, array_merge($d10, $d11), $d12];
    yield 'd11 and d12' => [['11', '12'], $ci_file, array_merge($d11, $d12), $d10];
    yield 'd10 only' => [['10'], $ci_file, $d10, array_merge($d11, $d12)];
    yield 'd11 only' => [['11'], $ci_file, $d11, array_merge($d10, $d12)];
    yield 'd12 only' => [['12'], $ci_file, $d12, array_merge($d10, $d11)];
  }

  /**
   * The README shows a badge for every selected Drupal major and for every
   * PHP version they support.
   *
   * @param array<string> $drupal_versions
   * @param array<string> $expected
   */
  #[DataProvider('dataProviderProcessRendersBadges')]
  public function testProcessRendersBadges(array $drupal_versions, array $expected): void {
    process('My Extension', 'my_extension', 'module', $drupal_versions, ['ahoy'], [], FALSE, FALSE);

    $readme = File::read(self::$sut . '/README.md');

    preg_match_all('/^!\[((?:PHP|Drupal) [^\]]+)\]\(/m', $readme, $matches);

    $this->assertSame($expected, $matches[1], 'README.md badges mismatch.');
    $this->assertStringNotContainsString('#;', $readme, 'README.md should not retain special-comment markers.');
  }

  public static function dataProviderProcessRendersBadges(): \Iterator {
    yield 'all majors' => [['10', '11', '12'], ['PHP 8.3', 'PHP 8.4', 'PHP 8.5', 'Drupal 10', 'Drupal 11', 'Drupal 12']];
    yield 'd10 and d11' => [['10', '11'], ['PHP 8.3', 'PHP 8.4', 'PHP 8.5', 'Drupal 10', 'Drupal 11']];
    yield 'd10 and d12' => [['10', '12'], ['PHP 8.3', 'PHP 8.4', 'PHP 8.5', 'Drupal 10', 'Drupal 12']];
    yield 'd11 and d12' => [['11', '12'], ['PHP 8.3', 'PHP 8.4', 'PHP 8.5', 'Drupal 11', 'Drupal 12']];
    yield 'd10 only' => [['10'], ['PHP 8.3', 'PHP 8.4', 'Drupal 10']];
    yield 'd11 only' => [['11'], ['PHP 8.3', 'PHP 8.4', 'PHP 8.5', 'Drupal 11']];
    yield 'd12 only' => [['12'], ['PHP 8.5', 'Drupal 12']];
  }

  /**
   * Deselecting Drupal 10 removes 'phpunit.d10.xml' and every mention of it.
   *
   * @param array<string> $drupal_versions
   */
  #[DataProvider('dataProviderProcessRemovesDrupalVersionFiles')]
  public function testProcessRemovesDrupalVersionFiles(array $drupal_versions, bool $expect): void {
    // The kept 'install.php' names every file it can remove.
    File::remove(self::$sut . '/install.php');

    process('My Extension', 'my_extension', 'module', $drupal_versions, ['ahoy'], [], FALSE, FALSE);

    $gitattributes = File::read(self::$sut . '/.gitattributes');
    $contributing = File::read(self::$sut . '/CONTRIBUTING.md');
    $sentence = $expect ? ', and `phpunit.d10.xml` replaces it in a Drupal 10 build. Both use' : '. It uses';

    $this->assertSame($expect, File::exists(self::$sut . '/phpunit.d10.xml'), 'phpunit.d10.xml presence mismatch.');
    $this->assertSame($expect, preg_match('/^phpunit\.d10\.xml +export-ignore$/m', $gitattributes) === 1, '.gitattributes phpunit.d10.xml entry presence mismatch.');
    $this->assertMatchesRegularExpression('/^phpunit\.xml +export-ignore$/m', $gitattributes, '.gitattributes misses the phpunit.xml entry.');
    $this->assertStringContainsString('The `phpunit.xml` file configures PHPUnit to run the tests' . $sentence . " Drupal core's bootstrap file", $contributing, 'CONTRIBUTING.md PHPUnit configuration text mismatch.');
    $this->assertStringNotContainsString('#;', $gitattributes . $contributing, 'A file keeps a marker line.');

    if ($expect) {
      return;
    }

    foreach (get_files() as $file) {
      $this->assertFileNotContainsString($file, 'phpunit.d10.xml', substr($file, strlen(File::cwd()) + 1) . ' names phpunit.d10.xml.');
    }
  }

  public static function dataProviderProcessRemovesDrupalVersionFiles(): \Iterator {
    yield 'all majors' => [['10', '11', '12'], TRUE];
    yield 'd10 and d11' => [['10', '11'], TRUE];
    yield 'd10 only' => [['10'], TRUE];
    yield 'd11 and d12' => [['11', '12'], FALSE];
    yield 'd11 only' => [['11'], FALSE];
    yield 'd12 only' => [['12'], FALSE];
  }

  /**
   * The text that names the Drupal majors follows the selection.
   *
   * @param array<string> $drupal_versions
   * @param array<string> $expected_matrix
   */
  #[DataProvider('dataProviderProcessRendersDrupalVersionText')]
  public function testProcessRendersDrupalVersionText(array $drupal_versions, string $expected_requirement, string $expected_phpunit_comment, array $expected_matrix): void {
    process('My Extension', 'my_extension', 'module', $drupal_versions, ['ahoy'], [], FALSE, FALSE);

    $info = File::read(self::$sut . '/my_extension.info.yml');
    $this->assertSame([$expected_requirement], array_values(preg_grep('/^core_version_requirement:/', explode("\n", $info)) ?: []), 'my_extension.info.yml core_version_requirement mismatch.');

    $phpunit = explode("\n", File::read(self::$sut . '/phpunit.xml'));
    $this->assertSame($expected_phpunit_comment, $phpunit[1], 'phpunit.xml opening comment mismatch.');

    preg_match_all('/^  - (Drupal \d+ on PHP .+)$/m', File::read(self::$sut . '/AGENTS.md'), $matches);
    $this->assertSame($expected_matrix, $matches[1], 'AGENTS.md matrix mismatch.');
  }

  public static function dataProviderProcessRendersDrupalVersionText(): \Iterator {
    $d10 = 'Drupal 10 on PHP 8.3-8.4';
    $d11 = 'Drupal 11 on PHP 8.3-8.5';
    $d12 = 'Drupal 12 on PHP 8.5';

    yield 'all majors' => [['10', '11', '12'], 'core_version_requirement: ^10 || ^11 || ^12', '<!-- Drupal 11 and 12 PHPUnit configuration. -->', [$d10, $d11, $d12]];
    yield 'd10 and d11' => [['10', '11'], 'core_version_requirement: ^10 || ^11', '<!-- Drupal 11 PHPUnit configuration. -->', [$d10, $d11]];
    yield 'd10 and d12' => [['10', '12'], 'core_version_requirement: ^10 || ^12', '<!-- Drupal 12 PHPUnit configuration. -->', [$d10, $d12]];
    yield 'd11 and d12' => [['11', '12'], 'core_version_requirement: ^11 || ^12', '<!-- Drupal 11 and 12 PHPUnit configuration. -->', [$d11, $d12]];
    yield 'd10 only' => [['10'], 'core_version_requirement: ^10', '<!-- PHPUnit configuration. -->', [$d10]];
    yield 'd11 only' => [['11'], 'core_version_requirement: ^11', '<!-- Drupal 11 PHPUnit configuration. -->', [$d11]];
    yield 'd12 only' => [['12'], 'core_version_requirement: ^12', '<!-- Drupal 12 PHPUnit configuration. -->', [$d12]];
    yield 'unordered selection' => [['12', '10'], 'core_version_requirement: ^10 || ^12', '<!-- Drupal 12 PHPUnit configuration. -->', [$d10, $d12]];
  }

  /**
   * The local build default is the highest selected major with a stable
   * release.
   *
   * @param array<string> $drupal_versions
   */
  #[DataProvider('dataProviderProcessSetsBuildDefault')]
  public function testProcessSetsBuildDefault(array $drupal_versions, string $expected_default): void {
    process('My Extension', 'my_extension', 'module', $drupal_versions, ['ahoy'], [], FALSE, FALSE);

    $content = File::read(self::$sut . '/composer.dev.json');
    $config = json_decode($content, TRUE);
    $this->assertIsArray($config);
    /** @var array{'require-dev'?: array<string, string>, extra?: array{eddy?: array{'drupal-version'?: string}}} $config */

    $this->assertSame($expected_default, $config['extra']['eddy']['drupal-version'] ?? NULL);
    $this->assertArrayHasKey('drevops/eddy-tooling', $config['require-dev'] ?? [], 'The tooling constraint is kept.');
    $this->assertStringContainsString('"patches": {}', $content, 'The empty patches map stays a JSON object.');
  }

  public static function dataProviderProcessSetsBuildDefault(): \Iterator {
    yield 'd12 only keeps 12' => [['12'], '12'];
    yield 'd11 and d12 keep 12' => [['11', '12'], '12'];
    yield 'all majors keep 12' => [['10', '11', '12'], '12'];
    yield 'd10 and d12 keep 12' => [['12', '10'], '12'];
    yield 'd10 and d11 narrow to 11' => [['10', '11'], '11'];
    yield 'd11 only narrows to 11' => [['11'], '11'];
    yield 'd10 only narrows to 10' => [['10'], '10'];
  }

  /**
   * The shipped workflows take the given branches, or a project's committed
   * branches, or '1.x'.
   *
   * @param array<int, string> $branches
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderProcessSetsWorkflowBranches')]
  public function testProcessSetsWorkflowBranches(array $branches, ?string $committed, array $expected): void {
    $workflow = self::$sut . '/.github/workflows/test.yml';

    if ($committed !== NULL) {
      // A scaffold update leaves the template's copy in the working tree and
      // the project's copy in 'HEAD'.
      $template = File::read($workflow);
      File::dump($workflow, $committed);
      self::gitInit(self::$sut);
      self::gitRun(self::$sut, ['add', '.github/workflows/test.yml']);
      self::gitRun(self::$sut, ['commit', '--message', 'Project workflow']);
      File::dump($workflow, $template);
    }

    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], [], FALSE, FALSE, $branches);

    $this->assertSame($expected, self::triggerBranches($workflow, 'push'), 'test.yml push branches mismatch.');
    $this->assertSame($expected, self::triggerBranches($workflow, 'pull_request'), 'test.yml pull_request branches mismatch.');
    $this->assertSame($expected, self::triggerBranches(self::$sut . '/.github/workflows/draft-release-notes.yml', 'push'), 'draft-release-notes.yml push branches mismatch.');
  }

  public static function dataProviderProcessSetsWorkflowBranches(): \Iterator {
    $project = "on:\n  push:\n    branches:\n      - 2.x\n";

    yield 'new project' => [[], NULL, ['1.x']];
    yield 'project branch' => [[], $project, ['2.x']];
    yield 'project branches' => [[], "on:\n  push:\n    branches:\n      - 1.x\n      - 2.x\n", ['1.x', '2.x']];
    yield 'project without a push branch filter' => [[], "on: [push, pull_request]\n", ['1.x']];
    yield 'given branches on a new project' => [['2.x', '3.x'], NULL, ['2.x', '3.x']];
    yield 'given branches over the committed ones' => [['3.x'], $project, ['3.x']];
  }

  /**
   * Every branch filter of a workflow that a project gets holds the given
   * branches.
   */
  #[DataProvider('dataProviderProcessSetsBranchesOfShippedWorkflow')]
  public function testProcessSetsBranchesOfShippedWorkflow(string $file): void {
    $template = self::workflowBranchFilters(self::$sut . '/.github/workflows/' . $file);
    $expected = array_map(static fn(mixed $branches): ?array => $branches === NULL ? NULL : ['2.x'], $template);

    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], [], FALSE, FALSE, ['2.x']);

    $this->assertSame($expected, self::workflowBranchFilters(self::$sut . '/.github/workflows/' . $file), sprintf('The branch filters of %s are not the ones that process_workflow_branches() sets.', $file));
  }

  public static function dataProviderProcessSetsBranchesOfShippedWorkflow(): \Iterator {
    foreach (glob(self::rootDir() . '/.github/workflows/*.yml') ?: [] as $path) {
      // A project gets every workflow but the 'eddy-' ones.
      if (!str_starts_with(basename($path), 'eddy-')) {
        yield basename($path) => ['file' => basename($path)];
      }
    }
  }

  /**
   * The README badges name the given GitHub repository, as given.
   */
  #[DataProvider('dataProviderProcessRendersGithubRepository')]
  public function testProcessRendersGithubRepository(?string $repository, string $expected): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], [], FALSE, FALSE, [], NULL, $repository);

    $readme = File::read(self::$sut . '/README.md');

    $this->assertStringContainsString('https://img.shields.io/github/issues/' . $expected . '.svg', $readme);
    $this->assertStringContainsString('https://github.com/' . $expected . '/actions/workflows/test.yml', $readme);
    $this->assertStringContainsString('https://codecov.io/gh/' . $expected . '/graph/badge.svg', $readme);
    $this->assertStringContainsString('https://img.shields.io/github/v/release/' . $expected . ')', $readme);
    $this->assertStringNotContainsString('__GITHUB_REPOSITORY__', $readme);
    $this->assertStringContainsString('[Eddy](https://github.com/drevops/eddy)', $readme);
  }

  public static function dataProviderProcessRendersGithubRepository(): \Iterator {
    yield 'no repository' => [NULL, 'my_extension/my_extension'];
    yield 'repository' => ['AlexSkrypnyk/drupal_helpers', 'AlexSkrypnyk/drupal_helpers'];
    yield 'owner spelled like a placeholder' => ['alexskrypnyk/drupal_helpers', 'alexskrypnyk/drupal_helpers'];
    yield 'name spelled like a placeholder' => ['acme/your_extension', 'acme/your_extension'];
  }

  /**
   * Without a given repository, the badges name the 'origin' remote.
   */
  #[DataProvider('dataProviderProcessReadsGithubRepositoryFromOrigin')]
  public function testProcessReadsGithubRepositoryFromOrigin(?string $repository, string $expected): void {
    self::gitRun(self::$sut, ['init']);
    self::gitRun(self::$sut, ['remote', 'add', 'origin', 'git@github.com:acme/widget.git']);

    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], [], FALSE, FALSE, [], NULL, $repository);

    $this->assertFileContainsString(self::$sut . '/README.md', 'https://github.com/' . $expected . '/actions/workflows/test.yml');
  }

  public static function dataProviderProcessReadsGithubRepositoryFromOrigin(): \Iterator {
    yield 'origin' => [NULL, 'acme/widget'];
    yield 'given repository over the origin' => ['drevops/eddy', 'drevops/eddy'];
  }

  /**
   * The paths in the docs follow the extension type.
   */
  #[DataProvider('dataProviderProcessRendersExtensionTypeText')]
  public function testProcessRendersExtensionTypeText(string $type, string $machine_name, string $dir): void {
    process('My Extension', $machine_name, $type, ['10', '11'], ['ahoy', 'makefile'], [], FALSE, FALSE);

    $contributing = File::read(self::$sut . '/CONTRIBUTING.md');
    $agents = File::read(self::$sut . '/AGENTS.md');
    $other_dir = $dir === 'themes' ? 'modules' : 'themes';

    $this->assertStringContainsString("a test path starts at the extension's symlink in the assembled site:", $contributing);
    $this->assertStringContainsString('make test-unit web/' . $dir . '/custom/' . $machine_name . '/tests/src/Unit/MyUnitTest.php', $contributing);
    $this->assertStringContainsString('ahoy test-unit web/' . $dir . '/custom/' . $machine_name . '/tests/src/Unit/MyUnitTest.php', $contributing);
    $this->assertStringContainsString('  web/' . $dir . '/custom/' . $machine_name . '/tests/src/Unit/MyUnitTest.php', $contributing);
    $this->assertStringNotContainsString('web/' . $other_dir . '/custom/', $contributing);
    $this->assertStringContainsString('- Extension files are symlinked from root into `build/web/' . $dir . "/custom/`\n", $agents);
    $this->assertStringNotContainsString('build/web/' . $other_dir . '/custom/', $agents);
  }

  public static function dataProviderProcessRendersExtensionTypeText(): \Iterator {
    yield 'module' => ['module', 'my_extension', 'modules'];
    yield 'theme' => ['theme', 'my_theme', 'themes'];
  }

  /**
   * The camelCase identifiers follow the machine name.
   *
   * @param array<string, string> $expected
   */
  #[DataProvider('dataProviderProcessRendersCamelCaseName')]
  public function testProcessRendersCamelCaseName(string $type, string $machine_name, array $expected): void {
    // The copy of 'install.php' holds the placeholder.
    File::remove(self::$sut . '/install.php');

    process('My Extension', $machine_name, $type, ['10', '11'], ['ahoy'], [], FALSE, FALSE);

    foreach (get_files() as $file) {
      $path = substr($file, strlen(File::cwd()) + 1);
      $this->assertStringNotContainsString('yourExtension', File::read($file), $path . ' holds the camelCase placeholder.');
    }

    foreach ($expected as $path => $needle) {
      $this->assertStringContainsString($needle, File::read(self::$sut . '/' . $path), $path . ' names the extension in camelCase.');
    }
  }

  public static function dataProviderProcessRendersCamelCaseName(): \Iterator {
    yield 'module' => ['module', 'my_extension', [
      'js/my_extension.js' => 'Drupal.behaviors.myExtension = {',
      'js/my_extension.test.js' => 'Drupal.behaviors.myExtension',
      'tests/src/FunctionalJavascript/MyExtensionSmokeFunctionalJavascriptTest.php' => 'typeof Drupal.behaviors.myExtension !== "undefined"',
      'src/Form/MyExtensionForm.php' => 'protected MyExtensionService $myExtensionService,',
      'tests/src/Kernel/MyExtensionServiceKernelTest.php' => '$this->myExtensionService->getText()',
    ]];
    yield 'theme' => ['theme', 'my_theme', [
      'js/my_theme.js' => 'Drupal.behaviors.myTheme = {',
      'js/my_theme.test.js' => 'Drupal.behaviors.myTheme',
      'tests/src/FunctionalJavascript/MyThemeSmokeFunctionalJavascriptTest.php' => 'typeof Drupal.behaviors.myTheme !== "undefined"',
    ]];
    yield 'module, 3 words and a digit' => ['module', 'my_big_module2', [
      'js/my_big_module2.js' => 'Drupal.behaviors.myBigModule2 = {',
      'src/Form/MyBigModule2Form.php' => 'protected MyBigModule2Service $myBigModule2Service,',
    ]];
  }

  /**
   * A project names only the custom directory of its own extension type.
   *
   * @param array<string> $tools_remove
   * @param array<string> $expected
   */
  #[DataProvider('dataProviderProcessNamesOwnCustomDirectory')]
  public function testProcessNamesOwnCustomDirectory(string $type, array $tools_remove, array $expected): void {
    // The copy of 'install.php' names both directories.
    File::remove(self::$sut . '/install.php');

    process('My Extension', 'my_extension', $type, ['10', '11'], ['ahoy', 'makefile'], $tools_remove, FALSE, FALSE);

    $own = $type === 'theme' ? 'web/themes/custom' : 'web/modules/custom';
    $other = $type === 'theme' ? 'web/modules/custom' : 'web/themes/custom';
    $naming_own = [];

    foreach (get_files() as $file) {
      $content = File::read($file);
      $path = substr($file, strlen(File::cwd()) + 1);

      $this->assertStringNotContainsString($other, $content, $path . ' names the custom directory of the other extension type.');

      if (str_contains($content, $own)) {
        $naming_own[] = $path;
      }
    }

    sort($naming_own);

    $this->assertSame($expected, $naming_own);
  }

  public static function dataProviderProcessNamesOwnCustomDirectory(): \Iterator {
    $configs = ['.twig-cs-fixer.php', 'AGENTS.md', 'CONTRIBUTING.md', 'jest.config.js', 'package.json', 'phpcs.xml', 'phpstan.neon', 'phpunit.d10.xml', 'phpunit.xml', 'rector.php'];
    $tools = ['phpcs', 'phpstan', 'rector', 'twigcs', 'sdc_devel', 'eslint', 'stylelint', 'cspell', 'jest', 'phpunit', 'functional_javascript', 'renovate', 'audit', 'release_drafter', 'assign_author', 'pr_template'];

    yield 'module' => ['module', [], $configs];
    yield 'theme' => ['theme', [], $configs];
    yield 'module, no tools' => ['module', $tools, ['AGENTS.md']];
    yield 'theme, no tools' => ['theme', $tools, ['AGENTS.md']];
  }

  /**
   * The template version, when known, is recorded next to the build default.
   */
  #[DataProvider('dataProviderProcessRecordsVersion')]
  public function testProcessRecordsVersion(?string $version): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], [], FALSE, FALSE, [], $version);

    $config = json_decode(File::read(self::$sut . '/composer.dev.json'), TRUE);
    $this->assertIsArray($config);
    /** @var array{extra?: array{eddy?: array<string, string>}} $config */

    $expected = ['drupal-version' => '11'];

    if ($version !== NULL) {
      $expected['version'] = $version;
    }

    $this->assertSame($expected, $config['extra']['eddy'] ?? NULL);
  }

  public static function dataProviderProcessRecordsVersion(): \Iterator {
    yield 'release' => ['5.0.0'];
    yield 'commit after a release' => ['5.0.0-3-g1a2b3c4'];
    yield 'unknown' => [NULL];
  }

  /**
   * @param class-string<\Throwable> $exception
   *   The expected exception class.
   */
  #[DataProvider('dataProviderProcessThrowsOnInvalidClaudeSettings')]
  public function testProcessThrowsOnInvalidClaudeSettings(string $settings, string $exception, ?string $message): void {
    File::dump(self::$sut . '/.claude/settings.json', $settings);

    $this->expectException($exception);

    if ($message !== NULL) {
      $this->expectExceptionMessage($message);
    }

    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], [], FALSE, FALSE);
  }

  public static function dataProviderProcessThrowsOnInvalidClaudeSettings(): \Iterator {
    yield 'invalid JSON' => ['{invalid json', \JsonException::class, NULL];
    yield 'invalid structure' => ['{"foo": "bar"}', \RuntimeException::class, 'Invalid .claude/settings.json structure.'];
  }

  /**
   * A settings file of an earlier install allows each wrapper as a whole, and
   * the rule of a wrapper that is not selected goes the same way.
   */
  public function testProcessTrimsWholeWrapperClaudeRules(): void {
    File::dump(self::$sut . '/.claude/settings.json', '{"permissions": {"allow": ["Bash(ahoy:*)", "Bash(make:*)", "Bash(make build:*)", "Bash(git status)"], "deny": []}}');

    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], [], FALSE, FALSE);

    $decoded = json_decode(File::read(self::$sut . '/.claude/settings.json'), TRUE);
    $this->assertSame(['permissions' => ['allow' => ['Bash(ahoy:*)', 'Bash(git status)'], 'deny' => []]], $decoded);
  }

  public function testProcessSkipsWhenClaudeSettingsMissing(): void {
    File::remove(self::$sut . '/.claude/settings.json');

    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], [], FALSE, FALSE);

    $this->assertFileExists(self::$sut . '/my_extension.info.yml');
    $this->assertFileDoesNotExist(self::$sut . '/.claude/settings.json');
  }

  /**
   * @param array<string> $argv
   */
  #[DataProvider('dataProviderMainHelp')]
  public function testMainHelp(array $argv): void {
    $output = $this->capture(fn(): int => main($argv));

    $this->assertStringContainsString('Eddy - project installation.', $output);
    $this->assertStringContainsString('Usage:', $output);
    $this->assertStringContainsString('--help', $output);
    // The interactive flow must not run when help is requested.
    $this->assertFileExists(self::$sut . '/your_extension.info.yml');
    $this->assertFileDoesNotExist(self::$sut . '/my_extension.info.yml');
  }

  public static function dataProviderMainHelp(): \Iterator {
    yield 'help' => [['install.php', 'help']];
    yield 'long flag' => [['install.php', '--help']];
    yield 'short flag h' => [['install.php', '-h']];
    yield 'short flag question' => [['install.php', '-?']];
  }

  /**
   * Read the branch filter of a workflow trigger.
   *
   * @param string $file
   *   The workflow path.
   * @param string $trigger
   *   The trigger name, such as 'push'.
   *
   * @return mixed
   *   The 'branches' value, or NULL when the trigger has none.
   */
  protected static function triggerBranches(string $file, string $trigger): mixed {
    return self::workflowBranchFilters($file)[$trigger] ?? NULL;
  }

  /**
   * Read the branch filter of every trigger of a workflow.
   *
   * @param string $file
   *   The workflow path.
   *
   * @return array<mixed>
   *   The 'branches' value of each trigger, or NULL when the trigger has
   *   none, keyed by trigger name.
   */
  protected static function workflowBranchFilters(string $file): array {
    $workflow = Yaml::parse(File::read($file));
    $triggers = is_array($workflow) && is_array($workflow['on'] ?? NULL) ? $workflow['on'] : [];

    return array_map(static fn(mixed $filters): mixed => is_array($filters) ? $filters['branches'] ?? NULL : NULL, $triggers);
  }

  /**
   * Read the 'require-dev' package names of the SUT 'composer.dev.json'.
   *
   * @return array<int, string>
   *   The package names.
   */
  protected static function composerDevPackages(): array {
    $config = json_decode(File::read(self::$sut . '/composer.dev.json'), TRUE);
    $packages = is_array($config) ? $config['require-dev'] ?? NULL : NULL;
    self::assertIsArray($packages);

    return array_map(strval(...), array_keys($packages));
  }

  /**
   * Read the words of the SUT '.cspell-project-words.txt'.
   *
   * @return array<int, string>
   *   The words, in lower case.
   */
  protected static function cspellWords(): array {
    $words = array_filter(explode("\n", File::read(self::$sut . '/.cspell-project-words.txt')), static fn(string $word): bool => $word !== '');

    return array_values(array_map(strtolower(...), $words));
  }

  /**
   * Read the lines of the SUT 'install.php' that hold '#;'.
   *
   * @return array<int, string>
   *   The lines, in order.
   */
  protected static function installerMarkerLines(): array {
    $lines = explode("\n", File::read(self::$sut . '/install.php'));

    return array_values(preg_grep('/#;/', $lines) ?: []);
  }

  /**
   * Count the nodes that an XPath expression selects in an XML document.
   *
   * @param string $xml
   *   The XML document.
   * @param string $expression
   *   The expression.
   *
   * @return int
   *   The number of nodes.
   */
  protected static function countNodes(string $xml, string $expression): int {
    $document = new \DOMDocument();
    $document->loadXML($xml);
    $nodes = (new \DOMXPath($document))->query($expression);
    self::assertInstanceOf(\DOMNodeList::class, $nodes);

    return $nodes->length;
  }

}
