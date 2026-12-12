<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use function DrevOps\Eddy\Tooling\array_filter_empty;
use function DrevOps\Eddy\Tooling\cspell_config;
use function DrevOps\Eddy\Tooling\dev_manifest;
use function DrevOps\Eddy\Tooling\dev_removals;
use function DrevOps\Eddy\Tooling\project_tools;
use function DrevOps\Eddy\Tooling\render_package_json;
use function DrevOps\Eddy\Tooling\render_tool_config;
use function DrevOps\Eddy\Tooling\strip_marker_blocks;
use function DrevOps\Eddy\Tooling\tool_config_files;
use function DrevOps\Eddy\Tooling\tool_specs;
use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[CoversFunction('DrevOps\Eddy\Tooling\tool_specs')]
#[CoversFunction('DrevOps\Eddy\Tooling\project_tools')]
#[CoversFunction('DrevOps\Eddy\Tooling\dev_manifest')]
#[CoversFunction('DrevOps\Eddy\Tooling\dev_removals')]
#[CoversFunction('DrevOps\Eddy\Tooling\array_filter_empty')]
#[CoversFunction('DrevOps\Eddy\Tooling\tool_config_files')]
#[CoversFunction('DrevOps\Eddy\Tooling\render_tool_config')]
#[CoversFunction('DrevOps\Eddy\Tooling\render_package_json')]
#[CoversFunction('DrevOps\Eddy\Tooling\strip_marker_blocks')]
#[CoversFunction('DrevOps\Eddy\Tooling\cspell_config')]
#[RunTestsInSeparateProcesses]
#[Group('p0')]
final class HelpersToolsTest extends UnitTestCase {

  /**
   * A base manifest with the packages of 3 tools and 1 shared package.
   */
  protected const array BASE_MANIFEST = [
    'require-dev' => [
      'drush/drush' => '^13',
      'drupal/coder' => '^8',
      'dealerdirect/phpcodesniffer-composer-installer' => '^1',
      'mglaman/phpstan-drupal' => '^2',
      'phpstan/extension-installer' => '^1',
      'phpunit/phpunit' => '^11',
    ],
    'config' => [
      'allow-plugins' => [
        'dealerdirect/phpcodesniffer-composer-installer' => TRUE,
        'phpstan/extension-installer' => TRUE,
      ],
    ],
    'extra' => [
      'phpcodesniffer-search-depth' => 10,
      'drupal-scaffold' => ['file-mapping' => ['[web-root]/.eslintrc.json' => FALSE]],
    ],
  ];

  public function testToolSpecsCarryEveryField(): void {
    foreach (tool_specs() as $tool => $spec) {
      $this->assertSame(['token', 'packages', 'allow_plugins', 'extra', 'scaffold_mappings', 'config_files', 'build_packages', 'npm_packages', 'npm_scripts'], array_keys($spec), $tool);
      $this->assertStringStartsWith('DEV_', $spec['token'], $tool);
    }
  }

  #[DataProvider('dataProviderProjectTools')]
  public function testProjectTools(array $dev_manifest, ?array $expected): void {
    $this->assertSame($expected, project_tools($dev_manifest));
  }

  public static function dataProviderProjectTools(): \Iterator {
    yield 'no extra' => [[], NULL];
    yield 'no tools' => [['extra' => ['eddy' => ['drupal-version' => '11']]], NULL];
    yield 'empty list' => [['extra' => ['eddy' => ['tools' => []]]], []];
    yield 'listed tools' => [['extra' => ['eddy' => ['tools' => ['phpcs', 'phpunit']]]], ['phpcs', 'phpunit']];
    yield 'duplicate names' => [['extra' => ['eddy' => ['tools' => ['phpcs', 'phpunit', 'phpcs']]]], ['phpcs', 'phpunit']];
    yield 'tools the build ignores' => [['extra' => ['eddy' => ['tools' => ['renovate', 'audit']]]], ['renovate', 'audit']];
  }

  #[DataProvider('dataProviderProjectToolsFails')]
  public function testProjectToolsFails(mixed $tools, string $expected): void {
    $this->mockQuit(1);

    $output = $this->capture(fn(): ?array => project_tools(['extra' => ['eddy' => ['tools' => $tools]]]), 1);

    $this->assertStringContainsString($expected, $output);
  }

  public static function dataProviderProjectToolsFails(): \Iterator {
    $not_a_list = '"extra.eddy.tools" in composer.dev.json must be a list of tool names.';

    yield 'string' => ['phpcs', $not_a_list];
    yield 'object' => [['phpcs' => TRUE], $not_a_list];
    yield 'name that is not a string' => [['phpcs', 1], $not_a_list];
    yield 'unknown name' => [['phpcs', 'phpstna'], '"extra.eddy.tools" in composer.dev.json names unknown tools: phpstna. Known tools: phpcs, phpstan, rector, twigcs, sdc_devel, eslint, stylelint, cspell, jest, phpunit, functional_javascript, renovate, audit, release_drafter, assign_author, pr_template.'];
  }

  /**
   * @param list<string>|null $tools
   *   The selected tools.
   */
  #[DataProvider('dataProviderDevManifest')]
  public function testDevManifest(array $dev_manifest, ?array $tools, array $expected): void {
    $base_file = self::$tmp . '/base.json';
    File::dump($base_file, json_encode(self::BASE_MANIFEST, JSON_THROW_ON_ERROR));

    $this->assertSame($expected, dev_manifest($dev_manifest, $tools, $base_file));
  }

  public static function dataProviderDevManifest(): \Iterator {
    $project = ['require-dev' => ['drevops/eddy-tooling' => '~1.4.0', 'drupal/coder' => '^9'], 'extra' => ['eddy' => ['tools' => ['phpcs']]]];

    yield 'without tools the project manifest stands alone' => [
      ['require-dev' => ['drupal/coder' => '^8']],
      NULL,
      ['require-dev' => ['drupal/coder' => '^8']],
    ];

    yield 'without tools a package set to false is removed' => [
      ['require-dev' => ['drupal/coder' => '^8', 'drush/drush' => FALSE]],
      NULL,
      ['require-dev' => ['drupal/coder' => '^8']],
    ];

    yield 'without tools a manifest without packages stays as it is' => [
      ['config' => ['sort-packages' => TRUE]],
      NULL,
      ['config' => ['sort-packages' => TRUE]],
    ];

    yield 'every tool keeps the whole base' => [
      [],
      ['phpcs', 'phpstan', 'rector', 'twigcs', 'sdc_devel', 'eslint', 'stylelint', 'cspell', 'jest', 'phpunit', 'functional_javascript', 'renovate', 'audit', 'release_drafter', 'assign_author', 'pr_template'],
      self::BASE_MANIFEST,
    ];

    yield 'the project constraint replaces the base one and its packages are added' => [
      $project,
      ['phpcs'],
      [
        'require-dev' => [
          'drush/drush' => '^13',
          'drupal/coder' => '^9',
          'dealerdirect/phpcodesniffer-composer-installer' => '^1',
          'drevops/eddy-tooling' => '~1.4.0',
        ],
        'config' => ['allow-plugins' => ['dealerdirect/phpcodesniffer-composer-installer' => TRUE]],
        'extra' => [
          'phpcodesniffer-search-depth' => 10,
          'eddy' => ['tools' => ['phpcs']],
        ],
      ],
    ];

    yield 'no tools keeps only the packages that no tool owns' => [
      [],
      [],
      ['require-dev' => ['drush/drush' => '^13']],
    ];

    yield 'a project package of a tool that is not selected stays' => [
      ['require-dev' => ['mglaman/phpstan-drupal' => '^2']],
      [],
      ['require-dev' => ['drush/drush' => '^13', 'mglaman/phpstan-drupal' => '^2']],
    ];

    yield 'a base package set to false is removed' => [
      ['require-dev' => ['drush/drush' => FALSE]],
      ['phpunit'],
      ['require-dev' => ['phpunit/phpunit' => '^11']],
    ];

    yield 'eslint keeps its scaffold mapping' => [
      [],
      ['eslint'],
      [
        'require-dev' => ['drush/drush' => '^13'],
        'extra' => ['drupal-scaffold' => ['file-mapping' => ['[web-root]/.eslintrc.json' => FALSE]]],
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

    $output = $this->capture(fn(): array => dev_manifest([], ['phpcs'], $base_file), 1);

    $this->assertStringContainsString(sprintf($expected, $base_file), $output);
  }

  public static function dataProviderDevManifestFailsOnBase(): \Iterator {
    yield 'missing' => [NULL, 'Unable to read %s.'];
    yield 'invalid JSON' => ['{', 'Unable to decode %s.'];
    yield 'not an object' => ['"text"', 'Unable to decode %s.'];
  }

  /**
   * @param list<string>|null $tools
   *   The selected tools.
   */
  #[DataProvider('dataProviderDevRemovals')]
  public function testDevRemovals(array $dev_manifest, ?array $tools, array $expected): void {
    $this->assertSame($expected, dev_removals($dev_manifest, $tools));
  }

  public static function dataProviderDevRemovals(): \Iterator {
    $all = ['phpcs', 'phpstan', 'rector', 'twigcs', 'sdc_devel', 'eslint', 'stylelint', 'cspell', 'jest', 'phpunit', 'functional_javascript', 'renovate', 'audit', 'release_drafter', 'assign_author', 'pr_template'];

    yield 'without tools nothing is removed' => [['require-dev' => ['drupal/coder' => '^8']], NULL, []];
    yield 'without tools a package set to false is removed' => [['require-dev' => ['phpunit/phpunit' => FALSE, 'drupal/coder' => '^8']], NULL, ['phpunit/phpunit']];
    yield 'without require-dev nothing is removed' => [['require-dev' => 'invalid'], NULL, []];
    yield 'every tool keeps every build package' => [[], $all, []];
    yield 'no tools removes every build package' => [[], [], ['phpstan/phpstan', 'rector/rector', 'phpunit/phpunit', 'symfony/phpunit-bridge']];
    yield 'rector keeps the PHPStan constraint' => [[], ['rector'], ['phpunit/phpunit', 'symfony/phpunit-bridge']];
    yield 'phpstan alone drops Rector' => [[], ['phpstan', 'phpunit'], ['rector/rector']];
    yield 'a package set to false is removed even for a selected tool' => [['require-dev' => ['phpunit/phpunit' => FALSE]], ['phpunit', 'phpstan', 'rector'], ['phpunit/phpunit']];
    yield 'a package is listed once' => [['require-dev' => ['rector/rector' => FALSE]], ['phpunit'], ['rector/rector', 'phpstan/phpstan']];
    yield 'a build package the project requires stays' => [['require-dev' => ['phpunit/phpunit' => '^11']], ['phpcs'], ['phpstan/phpstan', 'rector/rector', 'symfony/phpunit-bridge']];
    yield 'a build package the project sets to false goes' => [['require-dev' => ['phpstan/phpstan' => FALSE, 'phpunit/phpunit' => '^11']], ['rector'], ['phpstan/phpstan', 'symfony/phpunit-bridge']];
  }

  #[DataProvider('dataProviderArrayFilterEmpty')]
  public function testArrayFilterEmpty(array $data, array $expected): void {
    $this->assertSame($expected, array_filter_empty($data));
  }

  public static function dataProviderArrayFilterEmpty(): \Iterator {
    yield 'empty' => [[], []];
    yield 'scalars stay' => [['a' => 0, 'b' => '', 'c' => FALSE, 'd' => NULL], ['a' => 0, 'b' => '', 'c' => FALSE, 'd' => NULL]];
    yield 'empty array goes' => [['a' => [], 'b' => 1], ['b' => 1]];
    yield 'array of empty arrays goes' => [['a' => ['b' => ['c' => []]], 'd' => 1], ['d' => 1]];
    yield 'filled nested array stays' => [['a' => ['b' => [], 'c' => [1]]], ['a' => ['c' => [1]]]];
  }

  /**
   * @param list<string>|null $tools
   *   The selected tools.
   */
  #[DataProvider('dataProviderToolConfigFiles')]
  public function testToolConfigFiles(?array $tools, array $project_files, array $tooling_files, string $drupal_major, array $expected): void {
    $assets_dir = self::$tmp . '/assets';

    foreach ($tooling_files as $file) {
      File::dump($assets_dir . '/' . $file, $file);
    }

    foreach ($project_files as $file) {
      File::dump(self::$sut . '/' . $file, $file);
    }

    chdir(self::$sut);

    $expected = array_map(static fn(array $entry): array => [
      'source' => str_replace('ASSETS_DIR', $assets_dir, $entry[0]),
      'destination' => $entry[1],
      'render' => $entry[2],
    ], $expected);

    $this->assertSame($expected, tool_config_files($tools, $assets_dir, $drupal_major));
  }

  public static function dataProviderToolConfigFiles(): \Iterator {
    $shipped = ['phpcs.xml', 'phpstan.neon', 'rector.php', '.twig-cs-fixer.php', 'phpunit.xml', 'phpunit.d10.xml'];
    $all_php = ['phpcs', 'phpstan', 'rector', 'twigcs', 'phpunit'];

    yield 'without tools only the project files are copied' => [
      NULL,
      ['phpcs.xml', 'phpunit.xml', 'package.json'],
      $shipped,
      '11',
      [['package.json', 'package.json', FALSE], ['phpcs.xml', 'phpcs.xml', FALSE], ['phpunit.xml', 'phpunit.xml', FALSE]],
    ];

    yield 'without tools the versioned phpunit file replaces the generic one' => [
      NULL,
      ['phpunit.xml', 'phpunit.d10.xml'],
      $shipped,
      '10',
      [['phpunit.xml', 'phpunit.xml', FALSE], ['phpunit.d10.xml', 'phpunit.xml', FALSE]],
    ];

    yield 'without tools a versioned file of another major is ignored' => [
      NULL,
      ['phpunit.xml', 'phpunit.d10.xml'],
      $shipped,
      '11',
      [['phpunit.xml', 'phpunit.xml', FALSE]],
    ];

    yield 'without tools and without project files nothing is copied' => [NULL, [], $shipped, '11', []];

    yield 'selected tools without project files use the tooling copies' => [
      $all_php,
      [],
      $shipped,
      '11',
      [
        ['ASSETS_DIR/phpcs.xml', 'phpcs.xml', TRUE],
        ['ASSETS_DIR/phpstan.neon', 'phpstan.neon', TRUE],
        ['ASSETS_DIR/rector.php', 'rector.php', TRUE],
        ['ASSETS_DIR/.twig-cs-fixer.php', '.twig-cs-fixer.php', TRUE],
        ['ASSETS_DIR/phpunit.xml', 'phpunit.xml', TRUE],
      ],
    ];

    yield 'the versioned tooling copy serves its major' => [
      ['phpunit'],
      [],
      $shipped,
      '10',
      [['ASSETS_DIR/phpunit.d10.xml', 'phpunit.xml', TRUE]],
    ];

    yield 'a project file replaces the tooling copy' => [
      ['phpcs', 'phpstan'],
      ['phpstan.neon'],
      $shipped,
      '11',
      [['ASSETS_DIR/phpcs.xml', 'phpcs.xml', TRUE], ['phpstan.neon', 'phpstan.neon', FALSE]],
    ];

    yield 'a generic project file beats the versioned tooling copy' => [
      ['phpunit'],
      ['phpunit.xml'],
      $shipped,
      '10',
      [['phpunit.xml', 'phpunit.xml', FALSE]],
    ];

    yield 'a versioned project file beats the generic one' => [
      ['phpunit'],
      ['phpunit.xml', 'phpunit.d10.xml'],
      $shipped,
      '10',
      [['phpunit.d10.xml', 'phpunit.xml', FALSE]],
    ];

    yield 'the files of tools that are not selected are left out' => [
      ['phpcs'],
      ['phpstan.neon', 'rector.php'],
      $shipped,
      '11',
      [['ASSETS_DIR/phpcs.xml', 'phpcs.xml', TRUE]],
    ];

    yield 'a tool that runs on npm takes the npm manifest and its lock file' => [
      ['jest', 'phpcs'],
      [],
      [...$shipped, 'jest.config.js', 'package.json', 'package-lock.json'],
      '11',
      [
        ['ASSETS_DIR/phpcs.xml', 'phpcs.xml', TRUE],
        ['ASSETS_DIR/jest.config.js', 'jest.config.js', TRUE],
        ['ASSETS_DIR/package.json', 'package.json', TRUE],
        ['ASSETS_DIR/package-lock.json', 'package-lock.json', TRUE],
      ],
    ];

    yield 'a tool on npm without its own configuration file takes the npm files' => [
      ['cspell'],
      [],
      ['package.json', 'package-lock.json'],
      '11',
      [['ASSETS_DIR/package.json', 'package.json', TRUE], ['ASSETS_DIR/package-lock.json', 'package-lock.json', TRUE]],
    ];

    yield 'the npm files are listed once for several npm tools' => [
      ['eslint', 'stylelint'],
      ['package.json', 'package-lock.json', '.eslintrc.json'],
      ['.eslintignore', '.prettierrc.json', '.prettierignore', '.stylelintrc.js'],
      '11',
      [
        ['.eslintrc.json', '.eslintrc.json', FALSE],
        ['ASSETS_DIR/.eslintignore', '.eslintignore', TRUE],
        ['ASSETS_DIR/.prettierrc.json', '.prettierrc.json', TRUE],
        ['ASSETS_DIR/.prettierignore', '.prettierignore', TRUE],
        ['ASSETS_DIR/.stylelintrc.js', '.stylelintrc.js', TRUE],
        ['package.json', 'package.json', FALSE],
        ['package-lock.json', 'package-lock.json', FALSE],
      ],
    ];

    yield 'the npm files of a project without npm tools serve its own build' => [
      ['phpcs'],
      ['package.json', 'package-lock.json'],
      $shipped,
      '11',
      [['ASSETS_DIR/phpcs.xml', 'phpcs.xml', TRUE], ['package.json', 'package.json', FALSE], ['package-lock.json', 'package-lock.json', FALSE]],
    ];

    yield 'a project manifest without a lock file takes no tooling lock file' => [
      ['jest'],
      ['package.json'],
      [...$shipped, 'jest.config.js', 'package.json', 'package-lock.json'],
      '11',
      [['ASSETS_DIR/jest.config.js', 'jest.config.js', TRUE], ['package.json', 'package.json', FALSE]],
    ];

    yield 'a project lock file without a manifest leaves the tooling pair' => [
      ['cspell'],
      ['package-lock.json'],
      ['package.json', 'package-lock.json'],
      '11',
      [['ASSETS_DIR/package.json', 'package.json', TRUE], ['ASSETS_DIR/package-lock.json', 'package-lock.json', TRUE]],
    ];

    yield 'without npm tools the tooling npm files are left out' => [
      ['phpcs'],
      [],
      [...$shipped, 'package.json', 'package-lock.json'],
      '11',
      [['ASSETS_DIR/phpcs.xml', 'phpcs.xml', TRUE]],
    ];

    yield 'a missing tooling copy is still listed' => [
      ['phpcs'],
      [],
      [],
      '11',
      [['ASSETS_DIR/phpcs.xml', 'phpcs.xml', TRUE]],
    ];

    yield 'no tools copies nothing the tooling ships' => [[], ['phpcs.xml'], $shipped, '11', []];
  }

  /**
   * @param list<string> $tools
   *   The selected tools.
   */
  #[DataProvider('dataProviderRenderToolConfig')]
  public function testRenderToolConfig(string $type, array $tools, string $expected): void {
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

    $this->assertSame($expected, render_tool_config('phpcs.xml', $content, $type, 'force_crystal', $tools));
  }

  public static function dataProviderRenderToolConfig(): \Iterator {
    yield 'module with the tool' => ['module', ['rector'], "<config>\n  <file>web/modules/custom</file>\n  <exclude>web/modules/custom/force_crystal/rector.php</exclude>\n</config>\n"];
    yield 'theme with the tool' => ['theme', ['rector'], "<config>\n  <file>web/themes/custom</file>\n  <exclude>web/modules/custom/force_crystal/rector.php</exclude>\n</config>\n"];
    yield 'module without the tool' => ['module', ['phpcs'], "<config>\n  <file>web/modules/custom</file>\n</config>\n"];
  }

  #[DataProvider('dataProviderRenderToolConfigDirectories')]
  public function testRenderToolConfigDirectories(string $file, string $content, string $type, string $expected): void {
    $this->assertSame($expected, render_tool_config($file, $content, $type, 'force_crystal', ['jest', 'eslint', 'stylelint', 'cspell']));
  }

  public static function dataProviderRenderToolConfigDirectories(): \Iterator {
    yield 'jest directories of a module' => ['jest.config.js', "const dirs = ['web/modules/custom', 'web/themes/custom'];\n", 'module', "const dirs = ['web/modules/custom'];\n"];
    yield 'jest directories of a theme' => ['jest.config.js', "const dirs = ['web/modules/custom', 'web/themes/custom'];\n", 'theme', "const dirs = ['web/themes/custom'];\n"];
    yield 'eslint directories of a theme' => ['package.json', '{"scripts": {"lint-js": "eslint web/modules/custom web/themes/custom --ext .js"}}', 'theme', '{"scripts": {"lint-js": "eslint web/themes/custom --ext .js"}}'];
    yield 'stylelint directories of a module' => ['package.json', '{"scripts": {"lint-css": "stylelint \"web/modules/custom/**/*.css\" \"web/themes/custom/**/*.css\""}}', 'module', '{"scripts": {"lint-css": "stylelint \"web/modules/custom/**/*.css\""}}'];
    yield 'npm manifest name' => ['package.json', '{"name": "@drupal/your_extension"}', 'module', '{"name": "@drupal/force_crystal"}'];
  }

  #[DataProvider('dataProviderRenderPackageJson')]
  public function testRenderPackageJson(string $content, array $removed, string $expected): void {
    $this->assertSame($expected, render_package_json($content, array_intersect_key(tool_specs(), array_flip($removed))));
  }

  public static function dataProviderRenderPackageJson(): \Iterator {
    $package = '{"scripts": {"lint-js": "eslint", "lint-css": "stylelint", "lint": "npm run lint-js && npm run lint-css", "lint-fix-js": "eslint --fix", "lint-fix-css": "stylelint --fix", "lint-fix": "npm run lint-fix-js && npm run lint-fix-css", "test": "jest"}, "devDependencies": {"eslint": "^8", "stylelint": "^16", "jest": "^29"}}';

    yield 'no npm tool removed keeps the content' => [$package, ['phpcs'], $package];
    yield 'invalid JSON stays as it is' => ['{', ['eslint'], '{'];
    yield 'eslint removed' => [
      $package,
      ['eslint'],
      "{\n  \"scripts\": {\n    \"lint-css\": \"stylelint\",\n    \"lint\": \"npm run lint-css\",\n    \"lint-fix-css\": \"stylelint --fix\",\n    \"lint-fix\": \"npm run lint-fix-css\",\n    \"test\": \"jest\"\n  },\n  \"devDependencies\": {\n    \"stylelint\": \"^16\",\n    \"jest\": \"^29\"\n  }\n}\n",
    ];
    yield 'every linter removed drops the chains' => [
      $package,
      ['eslint', 'stylelint'],
      "{\n  \"scripts\": {\n    \"test\": \"jest\"\n  },\n  \"devDependencies\": {\n    \"jest\": \"^29\"\n  }\n}\n",
    ];
    yield 'every package removed drops devDependencies' => [
      '{"scripts": {"build": "echo"}, "devDependencies": {"jest": "^29"}}',
      ['jest'],
      "{\n  \"scripts\": {\n    \"build\": \"echo\"\n  }\n}\n",
    ];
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
