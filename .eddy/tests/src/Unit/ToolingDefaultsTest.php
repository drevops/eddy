<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use function DrevOps\Eddy\Tooling\render_package_json;
use function DrevOps\Eddy\Tooling\render_tool_config;
use function DrevOps\Eddy\Tooling\tool_specs;
use function add_dependent_tools as install_add_dependent_tools;
use function install_steps;
use function npm_specs as install_npm_specs;
use function remove_cspell_eddy_paths as install_remove_cspell_eddy_paths;
use function remove_npm as install_remove_npm;
use function tool_options as install_tool_options;
use function tool_specs as install_tool_specs;
use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the defaults that the tooling ships against the template.
 *
 * The tooling's base manifest and configuration files are copies of the
 * template's, so a change to either side fails here until the other matches.
 */
#[CoversNothing]
#[Group('p0')]
final class ToolingDefaultsTest extends UnitTestCase {

  /**
   * The configuration files that the tooling ships.
   */
  protected const array CONFIG_FILES = [
    'phpcs.xml',
    'phpstan.neon',
    'rector.php',
    '.twig-cs-fixer.php',
    'phpunit.xml',
    'phpunit.d10.xml',
    '.eslintrc.json',
    '.eslintignore',
    '.prettierrc.json',
    '.prettierignore',
    '.stylelintrc.js',
    'jest.config.js',
    'package.json',
    'package-lock.json',
  ];

  public static function setUpBeforeClass(): void {
    self::envSet('SCRIPT_RUN_SKIP', '1');
    require_once self::rootDir() . '/install.php';
    parent::setUpBeforeClass();
  }

  public function testBaseManifestMatchesTemplate(): void {
    $template = json_decode(File::read(self::rootDir() . '/composer.dev.json'), TRUE);
    $base = json_decode(File::read(self::toolingDir() . '/assets/composer.dev.json'), TRUE);
    $this->assertIsArray($template);
    $this->assertIsArray($base);

    $require_dev = $template['require-dev'] ?? NULL;
    $extra = $template['extra'] ?? NULL;
    $this->assertIsArray($require_dev);
    $this->assertIsArray($extra);

    // The tooling package, its patches and the recorded answers belong to the
    // project.
    unset($require_dev['drevops/eddy-tooling'], $extra['eddy'], $extra['patches']);
    $template['require-dev'] = $require_dev;
    $template['extra'] = $extra;

    $this->assertSame($template, $base, 'The base manifest of the tooling differs from composer.dev.json without its project entries.');
  }

  public function testConfigFilesAreShipped(): void {
    // Every tool that runs on npm takes the npm manifest and its lock file, and
    // 'eddy-lint-spell' reads the CSpell configuration.
    $listed = [...array_merge(...array_column(tool_specs(), 'config_files')), 'package.json', 'package-lock.json', '.cspell.json'];
    $shipped = array_map(basename(...), glob(self::toolingDir() . '/assets/{,.}*', GLOB_BRACE) ?: []);
    $shipped = array_values(array_diff($shipped, ['.', '..', 'composer.dev.json']));

    // A versioned file serves its major in place of the listed one.
    $versioned = array_map(static fn(string $file): string => (string) preg_replace('/\.d\d+(\.[^.]+)$/', '$1', $file), $shipped);

    sort($listed);
    $unique = array_values(array_unique($versioned));
    sort($unique);
    $this->assertSame($listed, $unique);
  }

  #[DataProvider('dataProviderConfigFileMatchesTemplate')]
  public function testConfigFileMatchesTemplate(string $file): void {
    $template = File::read(self::rootDir() . '/' . $file);
    $without_meta = (string) preg_replace('/^[^\n]*#;< META[^\n]*\n.*?^[^\n]*#;> META[^\n]*\n/ms', '', $template);

    $this->assertSame($without_meta, File::read(self::toolingDir() . '/assets/' . $file), sprintf('The tooling copy of %s differs from the template copy without its META blocks.', $file));
  }

  public static function dataProviderConfigFileMatchesTemplate(): \Iterator {
    foreach (self::CONFIG_FILES as $file) {
      yield $file => [$file];
    }
  }

  /**
   * The tooling renders its copies as the installer renders the template's.
   *
   * The installer runs every step but the one that leaves the files to the
   * tooling, so the template's files stay, rendered for the answers.
   *
   * @param array<string> $tools_remove
   *   The tools that the installer removes.
   */
  #[DataProvider('dataProviderToolingRendersAsInstaller')]
  public function testToolingRendersAsInstaller(string $type, array $tools_remove): void {
    self::locationsCopy(self::rootDir(), self::$sut, [], ['.idea', '.logs', '.phpunit.cache', '.artifacts', 'build', '.eddy']);
    chdir(self::$sut);

    $settings = [
      'name' => 'Force Crystal',
      'machine_name' => 'force_crystal',
      'type' => $type,
      'drupal_versions' => ['10', '11'],
      'command_wrapper' => ['ahoy'],
      'tools_remove' => $tools_remove,
      'renovate_automerge' => TRUE,
      'remove_examples' => TRUE,
      'remove_devcontainer' => TRUE,
      'remove_agents' => FALSE,
      'remove_self' => FALSE,
      'branches' => [],
      'version' => NULL,
      'repository' => 'drevops/force_crystal',
    ];

    foreach (install_steps() as $key => [, $action]) {
      if ($key !== 'install_tooling_defaults') {
        $action($settings);
      }
    }

    $tools = array_values(array_diff(array_keys(tool_specs()), install_add_dependent_tools($tools_remove)));
    // The installer names the selected Drupal majors in the opening comment of
    // 'phpunit.xml', and the tooling copy names every major that uses it.
    $majors = '/<!-- Drupal [\d a-z]+ PHPUnit configuration\. -->/';
    $compared = [];

    foreach (self::CONFIG_FILES as $file) {
      // The installer removes the files of the tools it removes.
      if (!File::exists(self::$sut . '/' . $file)) {
        continue;
      }

      $rendered = render_tool_config($file, File::read(self::toolingDir() . '/assets/' . $file), $type, 'force_crystal', $tools);
      $expected = File::read(self::$sut . '/' . $file);

      $this->assertSame((string) preg_replace($majors, '', $expected), (string) preg_replace($majors, '', $rendered), sprintf('The tooling renders %s differently from the installer.', $file));
      $compared[] = $file;
    }

    $this->assertNotEmpty($compared, 'The installer left no file to compare.');
  }

  public static function dataProviderToolingRendersAsInstaller(): \Iterator {
    yield 'module with every tool' => ['module', []];
    yield 'theme with every tool' => ['theme', []];
    yield 'module without FunctionalJavascript and Rector' => ['module', ['functional_javascript', 'rector']];
    yield 'theme without PHPUnit and ESLint' => ['theme', ['phpunit', 'eslint']];
  }

  public function testConfigFilesUseKnownTokens(): void {
    $tokens = array_merge(['EXTENSION_MODULE', 'EXTENSION_THEME'], array_column(tool_specs(), 'token'));

    foreach (self::CONFIG_FILES as $file) {
      preg_match_all('/#;[<>] ([A-Z0-9_]+)/', File::read(self::toolingDir() . '/assets/' . $file), $matches);

      foreach (array_unique($matches[1]) as $token) {
        $this->assertContains($token, $tokens, sprintf('%s holds a %s block, which render_tool_config() never strips.', $file, $token));
      }
    }
  }

  public function testToolsMatchInstaller(): void {
    $this->assertSame(array_keys(install_tool_options()), array_keys(tool_specs()), 'The tooling lists other tools than the installer.');

    foreach (install_tool_specs() as $tool => $install_spec) {
      $spec = tool_specs()[$tool];

      $this->assertSame($install_spec['token'], $spec['token'], $tool);
      $this->assertSame($install_spec['composer_dev'], $spec['packages'], $tool);
      $this->assertSame($install_spec['composer_allow_plugins'], $spec['allow_plugins'], $tool);
      $this->assertSame($install_spec['composer_extra'], $spec['extra'], $tool);
      $this->assertSame($install_spec['composer_scaffold_mappings'] ?? [], $spec['scaffold_mappings'], $tool);

      $this->assertSame(install_npm_specs()[$tool]['dev'] ?? [], $spec['npm_packages'], $tool);
      $this->assertSame(install_npm_specs()[$tool]['scripts'] ?? [], $spec['npm_scripts'], $tool);

      foreach ($spec['config_files'] as $file) {
        $this->assertContains($file, $install_spec['files'], sprintf('The tooling ships %s for %s, which the installer does not remove with the tool.', $file, $tool));
      }
    }
  }

  public function testCspellConfigMatchesInstaller(): void {
    File::copy(self::rootDir() . '/.cspell.json', self::$sut . '/.cspell.json');
    chdir(self::$sut);

    install_remove_cspell_eddy_paths();

    $this->assertSame(File::read(self::$sut . '/.cspell.json'), File::read(self::toolingDir() . '/assets/.cspell.json'), 'The tooling copy of .cspell.json differs from the one that the installer writes to a project.');
  }

  #[DataProvider('dataProviderPackageJsonRendersAsInstaller')]
  public function testPackageJsonRendersAsInstaller(array $removed): void {
    $template = File::read(self::rootDir() . '/package.json');
    File::dump(self::$sut . '/package.json', $template);
    chdir(self::$sut);

    install_remove_npm($removed);

    $specs = array_intersect_key(tool_specs(), array_flip($removed));
    $this->assertSame(File::read(self::$sut . '/package.json'), render_package_json($template, $specs));
  }

  public static function dataProviderPackageJsonRendersAsInstaller(): \Iterator {
    // Without every npm tool, the installer deletes 'package.json', and the
    // tooling places none.
    yield 'eslint' => [['eslint']];
    yield 'stylelint' => [['stylelint']];
    yield 'cspell' => [['cspell']];
    yield 'jest' => [['jest']];
    yield 'eslint and stylelint' => [['eslint', 'stylelint']];
    yield 'cspell and jest' => [['cspell', 'jest']];
    yield 'all but cspell' => [['eslint', 'stylelint', 'jest']];
    yield 'all but jest' => [['eslint', 'stylelint', 'cspell']];
  }

}
