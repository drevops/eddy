<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use function DrevOps\Eddy\Tooling\asset_files;
use function DrevOps\Eddy\Tooling\assets_dir;
use function DrevOps\Eddy\Tooling\cspell_config;
use function DrevOps\Eddy\Tooling\dev_manifest;
use function DrevOps\Eddy\Tooling\dev_removals;
use function DrevOps\Eddy\Tooling\managed_files;
use function DrevOps\Eddy\Tooling\render_tool_config;
use function DrevOps\Eddy\Tooling\strip_marker_blocks;
use function DrevOps\Eddy\Tooling\tool_config_files;
use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[CoversFunction('DrevOps\Eddy\Tooling\assets_dir')]
#[CoversFunction('DrevOps\Eddy\Tooling\asset_files')]
#[CoversFunction('DrevOps\Eddy\Tooling\dev_manifest')]
#[CoversFunction('DrevOps\Eddy\Tooling\dev_removals')]
#[CoversFunction('DrevOps\Eddy\Tooling\managed_files')]
#[CoversFunction('DrevOps\Eddy\Tooling\tool_config_files')]
#[CoversFunction('DrevOps\Eddy\Tooling\render_tool_config')]
#[CoversFunction('DrevOps\Eddy\Tooling\strip_marker_blocks')]
#[CoversFunction('DrevOps\Eddy\Tooling\cspell_config')]
#[RunTestsInSeparateProcesses]
#[Group('p0')]
final class HelpersToolsTest extends UnitTestCase {

  /**
   * A base manifest with packages, plugins and settings of several tools.
   */
  protected const array BASE_MANIFEST = [
    'require-dev' => [
      'drush/drush' => '^13',
      'drupal/coder' => '^8',
      'phpunit/phpunit' => '^11',
    ],
    'config' => [
      'allow-plugins' => [
        'dealerdirect/phpcodesniffer-composer-installer' => TRUE,
      ],
    ],
    'extra' => [
      'phpcodesniffer-search-depth' => 10,
      'drupal-scaffold' => ['file-mapping' => ['[web-root]/.eslintrc.json' => FALSE]],
    ],
  ];

  public function testAssetsDir(): void {
    $this->assertSame(self::locationsRealpath(self::toolingDir() . '/assets'), self::locationsRealpath(assets_dir()));
  }

  public function testAssetFiles(): void {
    $dir = self::$tmp . '/assets';
    File::dump($dir . '/phpcs.xml', '');
    File::dump($dir . '/.npmrc', '');
    File::dump($dir . '/composer.dev.json', '');
    File::mkdir($dir . '/nested');

    $this->assertSame(['.npmrc', 'composer.dev.json', 'phpcs.xml'], asset_files($dir));
  }

  /**
   * @param array<int, string> $project_files
   * @param array{committed: list<string>, generated: list<string>} $expected
   */
  #[DataProvider('dataProviderManagedFiles')]
  public function testManagedFiles(array $project_files, array $expected): void {
    $dir = self::$tmp . '/assets';
    File::dump($dir . '/phpcs.xml', '');
    File::dump($dir . '/.npmrc', '');
    File::dump($dir . '/composer.dev.json', '');

    foreach ($project_files as $file) {
      File::dump(self::$sut . '/' . $file, '');
    }

    chdir(self::$sut);

    $this->assertSame($expected, managed_files($dir));
  }

  public static function dataProviderManagedFiles(): \Iterator {
    yield 'no project file' => [[], ['committed' => [], 'generated' => ['.npmrc', 'composer.dev.json', 'phpcs.xml']]];
    yield '1 project file' => [['phpcs.xml'], ['committed' => ['phpcs.xml'], 'generated' => ['.npmrc', 'composer.dev.json']]];
    yield 'every project file' => [['phpcs.xml', '.npmrc', 'composer.dev.json'], ['committed' => ['.npmrc', 'composer.dev.json', 'phpcs.xml'], 'generated' => []]];
    yield 'a project file the tooling does not ship' => [['phpcs.xml', 'phpcs.d11.xml', 'README.md'], ['committed' => ['phpcs.xml'], 'generated' => ['.npmrc', 'composer.dev.json']]];
    yield 'a directory named like a tooling file' => [['.npmrc/file'], ['committed' => [], 'generated' => ['.npmrc', 'composer.dev.json', 'phpcs.xml']]];
  }

  public function testToolConfigFilesList(): void {
    $this->assertSame(self::toolConfigFiles(), constant('DrevOps\Eddy\Tooling\TOOL_CONFIG_FILES'));
  }

  public function testAssetFilesOfTheTooling(): void {
    $files = asset_files(assets_dir());

    $this->assertContains('composer.dev.json', $files);
    $this->assertContains('package-lock.json', $files);

    foreach (array_merge(self::toolConfigFiles(), ['package.json', 'package-lock.json', '.cspell.json']) as $file) {
      $this->assertContains($file, $files, sprintf('The tooling ships %s.', $file));
    }
  }

  #[DataProvider('dataProviderDevManifest')]
  public function testDevManifest(array $dev_manifest, array $expected): void {
    $base_file = self::$tmp . '/base.json';
    File::dump($base_file, json_encode(self::BASE_MANIFEST, JSON_THROW_ON_ERROR));

    $this->assertSame($expected, dev_manifest($dev_manifest, $base_file));
  }

  public static function dataProviderDevManifest(): \Iterator {
    yield 'no project manifest keeps the base' => [[], self::BASE_MANIFEST];

    yield 'the project constraint replaces the base one and its packages are added' => [
      ['require-dev' => ['drupal/coder' => '^9', 'drupal/token' => '^1']],
      [
        'require-dev' => [
          'drush/drush' => '^13',
          'drupal/coder' => '^9',
          'phpunit/phpunit' => '^11',
          'drupal/token' => '^1',
        ],
        'config' => self::BASE_MANIFEST['config'],
        'extra' => self::BASE_MANIFEST['extra'],
      ],
    ];

    yield 'a base package set to false is removed' => [
      ['require-dev' => ['drush/drush' => FALSE]],
      [
        'require-dev' => ['drupal/coder' => '^8', 'phpunit/phpunit' => '^11'],
        'config' => self::BASE_MANIFEST['config'],
        'extra' => self::BASE_MANIFEST['extra'],
      ],
    ];

    yield 'project settings are merged' => [
      ['config' => ['sort-packages' => TRUE]],
      [
        'require-dev' => self::BASE_MANIFEST['require-dev'],
        'config' => ['allow-plugins' => ['dealerdirect/phpcodesniffer-composer-installer' => TRUE], 'sort-packages' => TRUE],
        'extra' => self::BASE_MANIFEST['extra'],
      ],
    ];
  }

  #[DataProvider('dataProviderDevManifestFailsOnBase')]
  public function testDevManifestFailsOnBase(?string $content, string $expected): void {
    $base_file = self::$tmp . '/base.json';

    if ($content !== NULL) {
      File::dump($base_file, $content);
    }

    $this->mockQuit(1);

    $output = $this->capture(fn(): array => dev_manifest([], $base_file), 1);

    $this->assertStringContainsString(sprintf($expected, $base_file), $output);
  }

  public static function dataProviderDevManifestFailsOnBase(): \Iterator {
    yield 'missing' => [NULL, 'Unable to read %s.'];
    yield 'invalid JSON' => ['{', 'Unable to decode %s.'];
    yield 'not an object' => ['"text"', 'Unable to decode %s.'];
  }

  #[DataProvider('dataProviderDevRemovals')]
  public function testDevRemovals(array $dev_manifest, array $expected): void {
    $this->assertSame($expected, dev_removals($dev_manifest));
  }

  public static function dataProviderDevRemovals(): \Iterator {
    yield 'no project manifest removes nothing' => [[], []];
    yield 'constraints remove nothing' => [['require-dev' => ['drupal/coder' => '^8']], []];
    yield 'a package set to false is removed' => [['require-dev' => ['phpunit/phpunit' => FALSE, 'drupal/coder' => '^8']], ['phpunit/phpunit']];
    yield 'require-dev that is not a map removes nothing' => [['require-dev' => 'invalid'], []];
  }

  /**
   * @param array<int, string> $project_files
   *   The files the project has.
   * @param array<int, string> $tooling_files
   *   The files the tooling ships.
   * @param array<string, array{0: string|null, 1: bool}> $overrides
   *   The expected source and render flag of each file that doesn't come from
   *   the tooling's generic copy, keyed by destination. A NULL source leaves
   *   the file out.
   */
  #[DataProvider('dataProviderToolConfigFiles')]
  public function testToolConfigFiles(array $project_files, array $tooling_files, string $drupal_major, array $overrides): void {
    $assets_dir = self::$tmp . '/assets';

    foreach ($tooling_files as $file) {
      File::dump($assets_dir . '/' . $file, $file);
    }

    foreach ($project_files as $file) {
      File::dump(self::$sut . '/' . $file, $file);
    }

    chdir(self::$sut);

    $expected = [];

    foreach ([...self::toolConfigFiles(), 'package.json', 'package-lock.json'] as $destination) {
      [$source, $render] = $overrides[$destination] ?? ['ASSETS_DIR/' . $destination, TRUE];

      if ($source !== NULL) {
        $expected[] = ['source' => str_replace('ASSETS_DIR', $assets_dir, $source), 'destination' => $destination, 'render' => $render];
      }
    }

    $this->assertSame($expected, tool_config_files($assets_dir, $drupal_major));
  }

  public static function dataProviderToolConfigFiles(): \Iterator {
    $shipped = [...self::toolConfigFiles(), 'phpunit.d12.xml', 'package.json', 'package-lock.json'];

    yield 'without project files the tooling copies serve' => [[], $shipped, '11', []];

    yield 'a missing tooling copy is still listed' => [[], [], '11', []];

    yield 'the versioned tooling copy serves its major' => [[], $shipped, '12', ['phpunit.xml' => ['ASSETS_DIR/phpunit.d12.xml', TRUE]]];

    yield 'a project file replaces the tooling copy' => [['phpstan.neon', '.npmrc'], $shipped, '11', ['phpstan.neon' => ['phpstan.neon', FALSE], '.npmrc' => ['.npmrc', FALSE]]];

    yield 'a generic project file beats the versioned tooling copy' => [['phpunit.xml'], $shipped, '12', ['phpunit.xml' => ['phpunit.xml', FALSE]]];

    yield 'a versioned project file beats the generic one' => [['phpunit.xml', 'phpunit.d12.xml'], $shipped, '12', ['phpunit.xml' => ['phpunit.d12.xml', FALSE]]];

    yield 'a versioned project file of another major is ignored' => [['phpunit.d12.xml'], $shipped, '11', []];

    yield 'the project npm pair replaces the tooling pair' => [
      ['package.json', 'package-lock.json'],
      $shipped,
      '11',
      ['package.json' => ['package.json', FALSE], 'package-lock.json' => ['package-lock.json', FALSE]],
    ];

    yield 'a project manifest without a lock file takes no tooling lock file' => [
      ['package.json'],
      $shipped,
      '11',
      ['package.json' => ['package.json', FALSE], 'package-lock.json' => [NULL, FALSE]],
    ];

    yield 'a project lock file without a manifest leaves the tooling pair' => [['package-lock.json'], $shipped, '11', []];
  }

  #[DataProvider('dataProviderRenderToolConfig')]
  public function testRenderToolConfig(string $type, string $expected): void {
    $content = implode("\n", [
      '<config>',
      '  <!-- #;< EXTENSION_MODULE -->',
      '  <file>web/modules/custom</file>',
      '  <!-- #;> EXTENSION_MODULE -->',
      '  <!-- #;< EXTENSION_THEME -->',
      '  <file>web/themes/custom</file>',
      '  <!-- #;> EXTENSION_THEME -->',
      '  <!-- #;< DEV_RECTOR -->',
      '  <exclude>web/modules/custom/your_extension/rector.php</exclude>',
      '  <!-- #;> DEV_RECTOR -->',
      '</config>',
      '',
    ]);

    $this->assertSame($expected, render_tool_config('phpcs.xml', $content, $type, 'force_crystal'));
  }

  public static function dataProviderRenderToolConfig(): \Iterator {
    yield 'module' => ['module', "<config>\n  <file>web/modules/custom</file>\n  <exclude>web/modules/custom/force_crystal/rector.php</exclude>\n</config>\n"];
    yield 'theme' => ['theme', "<config>\n  <file>web/themes/custom</file>\n  <exclude>web/modules/custom/force_crystal/rector.php</exclude>\n</config>\n"];
  }

  /**
   * @param list<string> $items
   */
  #[DataProvider('dataProviderRenderToolConfigDirectories')]
  public function testRenderToolConfigDirectories(string $file, string $content, string $type, string $expected, array $items = [], string $name = 'force_crystal'): void {
    $this->assertSame($expected, render_tool_config($file, $content, $type, $name, $items));
  }

  public static function dataProviderRenderToolConfigDirectories(): \Iterator {
    yield 'jest directories of a module' => ['jest.config.js', "const dirs = ['web/modules/custom', 'web/themes/custom'];\n", 'module', "const dirs = ['web/modules/custom'];\n"];
    yield 'jest directories of a theme' => ['jest.config.js', "const dirs = ['web/modules/custom', 'web/themes/custom'];\n", 'theme', "const dirs = ['web/themes/custom'];\n"];
    yield 'eslint items of a module' => ['package.json', '{"scripts": {"lint-js": "eslint web/modules/custom/*/* web/themes/custom/*/*"}}', 'module', '{"scripts": {"lint-js": "eslint web/modules/custom/force_crystal/js web/modules/custom/force_crystal/force_crystal.info.yml"}}', ['js', 'force_crystal.info.yml']];
    yield 'eslint glob for an item with a shell character' => ['package.json', '{"scripts": {"lint-js": "eslint web/modules/custom/*/* web/themes/custom/*/*"}}', 'theme', '{"scripts": {"lint-js": "eslint web/themes/custom/*/*"}}', ['$(id)', 'css', 'my file.txt']];
    yield 'eslint glob for a machine name with a shell character' => ['package.json', '{"scripts": {"lint-js": "eslint web/modules/custom/*/* web/themes/custom/*/*"}}', 'module', '{"scripts": {"lint-js": "eslint web/modules/custom/*/*"}}', ['js'], 'x$(id)'];
    yield 'eslint glob for a single unsafe item' => ['package.json', '{"scripts": {"lint-js": "eslint web/modules/custom/*/* web/themes/custom/*/*"}}', 'module', '{"scripts": {"lint-js": "eslint web/modules/custom/*/*"}}', ['`id`']];
    yield 'eslint directories of a theme' => ['package.json', '{"scripts": {"lint-js": "eslint web/modules/custom/*/* web/themes/custom/*/*"}}', 'theme', '{"scripts": {"lint-js": "eslint web/themes/custom/*/*"}}'];
    yield 'stylelint directories of a module' => ['package.json', '{"scripts": {"lint-css": "stylelint \"web/modules/custom/**/*.css\" \"web/themes/custom/**/*.css\""}}', 'module', '{"scripts": {"lint-css": "stylelint \"web/modules/custom/**/*.css\""}}'];
    yield 'npm manifest name' => ['package.json', '{"name": "@drupal/your_extension"}', 'module', '{"name": "@drupal/force_crystal"}'];
    yield 'npm manifest description' => ['package.json', '{"description": "Drupal module scaffold FE example used for template testing."}', 'module', '{"description": "Provides force_crystal functionality."}'];
    yield 'description in another file stays' => ['jest.config.js', "// Drupal module scaffold FE example used for template testing.\n", 'module', "// Drupal module scaffold FE example used for template testing.\n"];
  }

  #[DataProvider('dataProviderRenderToolConfigPhpVersion')]
  public function testRenderToolConfigPhpVersion(string $file, string $content, ?string $php_version, string $expected): void {
    $actual = $php_version === NULL ? render_tool_config($file, $content, 'module', 'force_crystal') : render_tool_config($file, $content, 'module', 'force_crystal', php_version: $php_version);

    $this->assertSame($expected, $actual);
  }

  public static function dataProviderRenderToolConfigPhpVersion(): \Iterator {
    $phpcs = "<ruleset>\n  <config name=\"testVersion\" value=\"8.3\"/>\n</ruleset>\n";
    $rector = "return RectorConfig::configure()\n  ->withPhpSets(php83: TRUE)\n  ->withPreparedSets(deadCode: TRUE);\n";

    yield 'phpcs.xml at the floor by default' => ['phpcs.xml', $phpcs, NULL, $phpcs];
    yield 'phpcs.xml for PHP 8.4' => ['phpcs.xml', $phpcs, '8.4', "<ruleset>\n  <config name=\"testVersion\" value=\"8.4\"/>\n</ruleset>\n"];
    yield 'phpcs.xml for PHP 8.5' => ['phpcs.xml', $phpcs, '8.5', "<ruleset>\n  <config name=\"testVersion\" value=\"8.5\"/>\n</ruleset>\n"];
    yield 'phpcs.xml with another testVersion' => ['phpcs.xml', "<config name=\"testVersion\" value=\"7.4-\"/>\n", '8.4', "<config name=\"testVersion\" value=\"8.4\"/>\n"];
    yield 'rector.php at the floor by default' => ['rector.php', $rector, NULL, $rector];
    yield 'rector.php for PHP 8.4' => ['rector.php', $rector, '8.4', "return RectorConfig::configure()\n  ->withPhpSets(php84: TRUE)\n  ->withPreparedSets(deadCode: TRUE);\n"];
    yield 'rector.php for PHP 8.5' => ['rector.php', $rector, '8.5', "return RectorConfig::configure()\n  ->withPhpSets(php85: TRUE)\n  ->withPreparedSets(deadCode: TRUE);\n"];
    yield 'testVersion in another file stays' => ['phpunit.xml', $phpcs, '8.4', $phpcs];
    yield 'PHP set in another file stays' => ['.twig-cs-fixer.php', $rector, '8.4', $rector];
  }

  public function testToolingAssetsDefaultToPhpFloor(): void {
    $floor = constant('DrevOps\Eddy\Tooling\PHP_FLOOR');
    $this->assertIsString($floor);

    $this->assertStringContainsString('<config name="testVersion" value="' . $floor . '"/>', File::read(self::toolingDir() . '/assets/phpcs.xml'));
    $this->assertStringContainsString('->withPhpSets(php' . str_replace('.', '', $floor) . ': TRUE)', File::read(self::toolingDir() . '/assets/rector.php'));
  }

  /**
   * The configuration files that the build reads, in copy order.
   *
   * A data provider runs before the helpers load, so the list is written out.
   *
   * @return list<string>
   *   The file names.
   */
  protected static function toolConfigFiles(): array {
    return ['.npmrc', '.prettierignore', '.prettierrc.json', '.stylelintrc.js', '.twig-cs-fixer.php', 'eslint.config.mjs', 'jest.config.js', 'phpcs.xml', 'phpstan.neon', 'phpunit.xml', 'rector.php'];
  }

  #[DataProvider('dataProviderCspellConfig')]
  public function testCspellConfig(array $config, ?string $words, array $expected): void {
    $config_file = self::$tmp . '/cspell.json';
    $words_file = self::$tmp . '/.cspell-project-words.txt';
    File::dump($config_file, json_encode($config, JSON_THROW_ON_ERROR));

    if ($words !== NULL) {
      File::dump($words_file, $words);
    }

    $this->assertSame($expected, cspell_config($config_file, $words_file));
  }

  public static function dataProviderCspellConfig(): \Iterator {
    $definition = ['name' => 'project-words', 'path' => './.cspell-project-words.txt', 'addWords' => TRUE];
    $other = ['name' => 'other', 'path' => './other.txt'];

    yield 'words replace the dictionary' => [
      ['dictionaryDefinitions' => [$definition], 'dictionaries' => ['php', 'project-words']],
      "forcecrystal\nkyber\n",
      ['dictionaries' => ['php'], 'words' => ['forcecrystal', 'kyber']],
    ];

    yield 'comments and empty lines are skipped' => [
      ['dictionaryDefinitions' => [$definition], 'dictionaries' => ['project-words']],
      "# Words.\n\n  forcecrystal  \n",
      ['dictionaries' => [], 'words' => ['forcecrystal']],
    ];

    yield 'a missing words file adds no words' => [
      ['dictionaryDefinitions' => [$definition], 'dictionaries' => ['project-words']],
      NULL,
      ['dictionaries' => []],
    ];

    yield 'other dictionaries stay' => [
      ['dictionaryDefinitions' => [$definition, $other], 'dictionaries' => ['other', 'project-words']],
      "kyber\n",
      ['dictionaryDefinitions' => [$other], 'dictionaries' => ['other'], 'words' => ['kyber']],
    ];

    yield 'configured words come first without duplicates' => [
      ['words' => ['kyber', 'drupal']],
      "forcecrystal\nkyber\n",
      ['words' => ['kyber', 'drupal', 'forcecrystal']],
    ];
  }

  public function testCspellConfigFailsOnInvalidConfig(): void {
    $config_file = self::$tmp . '/cspell.json';
    File::dump($config_file, '{');
    $this->mockQuit(1);

    $output = $this->capture(fn(): array => cspell_config($config_file, self::$tmp . '/words.txt'), 1);

    $this->assertStringContainsString(sprintf('Unable to decode %s.', $config_file), $output);
  }

  /**
   * @param list<string> $tokens
   *   The tokens to strip.
   */
  #[DataProvider('dataProviderStripMarkerBlocks')]
  public function testStripMarkerBlocks(array $lines, array $tokens, array $expected): void {
    $this->assertSame(implode("\n", $expected), strip_marker_blocks(implode("\n", $lines), $tokens));
  }

  public static function dataProviderStripMarkerBlocks(): \Iterator {
    yield 'no markers' => [['a', 'b'], ['DEV_A'], ['a', 'b']];
    yield 'stripped block' => [['a', '#;< DEV_A', 'b', '#;> DEV_A', 'c'], ['DEV_A'], ['a', 'c']];
    yield 'kept block loses its markers' => [['a', '#;< DEV_A', 'b', '#;> DEV_A', 'c'], ['DEV_B'], ['a', 'b', 'c']];
    yield 'nested block in a stripped one' => [['#;< DEV_A', 'a', '#;< DEV_B', 'b', '#;> DEV_B', 'c', '#;> DEV_A', 'd'], ['DEV_A'], ['d']];
    yield 'stripped block in a kept one' => [['#;< DEV_A', 'a', '#;< DEV_B', 'b', '#;> DEV_B', 'c', '#;> DEV_A', 'd'], ['DEV_B'], ['a', 'c', 'd']];
    yield 'token is a whole word' => [['#;< DEV_A_B', 'a', '#;> DEV_A_B', 'b'], ['DEV_A'], ['a', 'b']];
    yield 'comment syntax around markers' => [['// #;< DEV_A', 'a', '// #;> DEV_A', '<!-- #;< DEV_B -->', 'b', '<!-- #;> DEV_B -->'], ['DEV_A'], ['b']];
    yield 'stray marker line' => [['a', 'x #; y', 'b'], [], ['a', 'b']];
  }

}
