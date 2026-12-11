<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use function DrevOps\Eddy\Tooling\array_filter_empty;
use function DrevOps\Eddy\Tooling\dev_manifest;
use function DrevOps\Eddy\Tooling\dev_removals;
use function DrevOps\Eddy\Tooling\project_tools;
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
#[CoversFunction('DrevOps\Eddy\Tooling\strip_marker_blocks')]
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
      $this->assertSame(['token', 'packages', 'allow_plugins', 'extra', 'scaffold_mappings', 'config_files', 'build_packages'], array_keys($spec), $tool);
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
    yield 'unknown name' => [['phpcs', 'phpstna'], '"extra.eddy.tools" in composer.dev.json names unknown tools: phpstna. Known tools: phpcs, phpstan, rector, twigcs, sdc_devel, eslint, stylelint, cspell, jest, phpunit, functional_javascript, renovate, audit.'];
  }

  #[DataProvider('dataProviderDevManifest')]
  public function testDevManifest(array $dev_manifest, ?array $tools, array $expected): void {
    $base_file = self::$tmp . '/base.json';
    File::dump($base_file, (string) json_encode(self::BASE_MANIFEST, JSON_THROW_ON_ERROR));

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
      ['phpcs', 'phpstan', 'rector', 'twigcs', 'sdc_devel', 'eslint', 'stylelint', 'cspell', 'jest', 'phpunit', 'functional_javascript', 'renovate', 'audit'],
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

  #[DataProvider('dataProviderDevRemovals')]
  public function testDevRemovals(array $dev_manifest, ?array $tools, array $expected): void {
    $this->assertSame($expected, dev_removals($dev_manifest, $tools));
  }

  public static function dataProviderDevRemovals(): \Iterator {
    $all = ['phpcs', 'phpstan', 'rector', 'twigcs', 'sdc_devel', 'eslint', 'stylelint', 'cspell', 'jest', 'phpunit', 'functional_javascript', 'renovate', 'audit'];

    yield 'without tools nothing is removed' => [['require-dev' => ['drupal/coder' => '^8']], NULL, []];
    yield 'without tools a package set to false is removed' => [['require-dev' => ['phpunit/phpunit' => FALSE, 'drupal/coder' => '^8']], NULL, ['phpunit/phpunit']];
    yield 'without require-dev nothing is removed' => [['require-dev' => 'invalid'], NULL, []];
    yield 'every tool keeps every build package' => [[], $all, []];
    yield 'no tools removes every build package' => [[], [], ['phpstan/phpstan', 'rector/rector', 'phpunit/phpunit', 'symfony/phpunit-bridge']];
    yield 'rector keeps the PHPStan constraint' => [[], ['rector'], ['phpunit/phpunit', 'symfony/phpunit-bridge']];
    yield 'phpstan alone drops Rector' => [[], ['phpstan', 'phpunit'], ['rector/rector']];
    yield 'a package set to false is removed even for a selected tool' => [['require-dev' => ['phpunit/phpunit' => FALSE]], ['phpunit', 'phpstan', 'rector'], ['phpunit/phpunit']];
    yield 'a package is listed once' => [['require-dev' => ['rector/rector' => FALSE]], ['phpunit'], ['rector/rector', 'phpstan/phpstan']];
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

  #[DataProvider('dataProviderToolConfigFiles')]
  public function testToolConfigFiles(?array $tools, array $project_files, array $tooling_files, string $drupal_major, array $expected): void {
    $config_dir = self::$tmp . '/config';

    foreach ($tooling_files as $file) {
      File::dump($config_dir . '/' . $file, $file);
    }

    foreach ($project_files as $file) {
      File::dump(self::$sut . '/' . $file, $file);
    }

    chdir(self::$sut);

    $expected = array_map(static fn(array $entry): array => [
      'source' => str_replace('CONFIG_DIR', $config_dir, $entry[0]),
      'destination' => $entry[1],
      'render' => $entry[2],
    ], $expected);

    $this->assertSame($expected, tool_config_files($tools, $config_dir, $drupal_major));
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
        ['CONFIG_DIR/phpcs.xml', 'phpcs.xml', TRUE],
        ['CONFIG_DIR/phpstan.neon', 'phpstan.neon', TRUE],
        ['CONFIG_DIR/rector.php', 'rector.php', TRUE],
        ['CONFIG_DIR/.twig-cs-fixer.php', '.twig-cs-fixer.php', TRUE],
        ['CONFIG_DIR/phpunit.xml', 'phpunit.xml', TRUE],
      ],
    ];

    yield 'the versioned tooling copy serves its major' => [
      ['phpunit'],
      [],
      $shipped,
      '10',
      [['CONFIG_DIR/phpunit.d10.xml', 'phpunit.xml', TRUE]],
    ];

    yield 'a project file replaces the tooling copy' => [
      ['phpcs', 'phpstan'],
      ['phpstan.neon'],
      $shipped,
      '11',
      [['CONFIG_DIR/phpcs.xml', 'phpcs.xml', TRUE], ['phpstan.neon', 'phpstan.neon', FALSE]],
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
      [['CONFIG_DIR/phpcs.xml', 'phpcs.xml', TRUE]],
    ];

    yield 'files that the tooling does not ship come from the project' => [
      ['eslint', 'jest'],
      ['.eslintrc.json', 'jest.config.js', 'package-lock.json', 'package.json'],
      $shipped,
      '11',
      [['.eslintrc.json', '.eslintrc.json', FALSE], ['jest.config.js', 'jest.config.js', FALSE], ['package-lock.json', 'package-lock.json', FALSE], ['package.json', 'package.json', FALSE]],
    ];

    yield 'a missing tooling copy is still listed' => [
      ['phpcs'],
      [],
      [],
      '11',
      [['CONFIG_DIR/phpcs.xml', 'phpcs.xml', TRUE]],
    ];

    yield 'no tools copies nothing the tooling ships' => [[], ['phpcs.xml'], $shipped, '11', []];
  }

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

    $this->assertSame($expected, render_tool_config($content, $type, 'force_crystal', $tools));
  }

  public static function dataProviderRenderToolConfig(): \Iterator {
    yield 'module with the tool' => ['module', ['rector'], "<config>\n  <file>web/modules/custom</file>\n  <exclude>web/modules/custom/force_crystal/rector.php</exclude>\n</config>\n"];
    yield 'theme with the tool' => ['theme', ['rector'], "<config>\n  <file>web/themes/custom</file>\n  <exclude>web/modules/custom/force_crystal/rector.php</exclude>\n</config>\n"];
    yield 'module without the tool' => ['module', ['phpcs'], "<config>\n  <file>web/modules/custom</file>\n</config>\n"];
  }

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
