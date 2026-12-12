<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Tests\Traits\CiJobsTrait;
use DrevOps\Eddy\Tests\Traits\GitTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;

use function add_dependent_tools;
use function command_wrapper_text;
use function committed_workflow_branches;
use function convert_string;
use function core_version_requirement;
use function cspell_text_words;
use function directory_entries;
use function download_template;
use function drupal_version_build_default;
use function drupal_version_default;
use function drupal_version_options;
use function drupal_version_php_versions;
use function drupal_version_specs;
use function extension_type_cspell_words;
use function extension_type_specs;
use function get_files;
use function get_marker_files;
use function github_repository_from_url;
use function gitignore_rules;
use function handle_error;
use function inline_json_lists;
use function install_drupal_versions;
use function install_from_archive;
use function is_binary_file;
use function is_gitignored;
use function is_template_path;
use function join_list;
use function machine_name_error;
use function main;
use function move_entries;
use function next_steps;
use function normalize_cspell_words;
use function origin_github_repository;
use function parse_branch_list;
use function parse_github_repository;
use function php_badges;
use function phpunit_config_comment;
use function print_help;
use function process;
use function process_command_wrapper_text;
use function process_drupal_version_text;
use function process_extension_type_text;
use function quality_tools_note;
use function read_composer_dev_json;
use function read_json_file;
use function remove_composer_dev_dependencies;
use function remove_composer_scaffold_mapping;
use function remove_cspell_eddy_paths;
use function remove_dir;
use function remove_drupal_versions;
use function remove_extension_types;
use function remove_file;
use function remove_lines;
use function remove_npm;
use function remove_renovate_eddy_managers;
use function remove_renovate_manager;
use function remove_special_comments;
use function remove_string_content;
use function remove_tokens_with_content;
use function remove_tools;
use function remove_unused_cspell_words;
use function replace_string_content;
use function restore_directory;
use function run_installer;
use function scaffold_paths;
use function set_composer_dev_eddy_value;
use function set_renovate_automerge;
use function set_workflow_branches;
use function sort_drupal_majors;
use function sort_php_versions;
use function template_archive;
use function template_archive_sha256;
use function template_archive_url;
use function template_version;
use function tool_cspell_words;
use function tool_default;
use function tool_options;
use function tool_specs;
use function uncomment_line;
use function workflow_push_branches;
use function write_json_file;

#[Group('p0')]
final class InstallHelpersTest extends UnitTestCase {

  use CiJobsTrait;
  use GitTrait;

  public static function setUpBeforeClass(): void {
    self::envSet('SCRIPT_RUN_SKIP', '1');
    require_once self::rootDir() . '/install.php';
    parent::setUpBeforeClass();
  }

  #[DataProvider('dataProviderConvertString')]
  public function testConvertString(string $input, string $type, string $expected): void {
    $this->assertSame($expected, convert_string($input, $type));
  }

  public static function dataProviderConvertString(): \Iterator {
    $input = 'I am a_string-With spaces 13';

    yield 'file_name' => [$input, 'file_name', 'i_am_a_string-with_spaces_13'];
    yield 'route_path' => [$input, 'route_path', 'i_am_a_string-with_spaces_13'];
    yield 'deployment_id' => [$input, 'deployment_id', 'i_am_a_string-with_spaces_13'];
    yield 'function_name' => [$input, 'function_name', 'i_am_a_string-with_spaces_13'];
    yield 'ui_id' => [$input, 'ui_id', 'i_am_a_string-with_spaces_13'];
    yield 'cli_command' => [$input, 'cli_command', 'i_am_a_string-with_spaces_13'];
    yield 'domain_name' => [$input, 'domain_name', 'i_am_a_stringwith_spaces_13'];
    yield 'package_namespace' => [$input, 'package_namespace', 'i_am_a_stringwith_spaces_13'];
    yield 'namespace' => [$input, 'namespace', 'IAmAStringWithSpaces13'];
    yield 'class_name' => [$input, 'class_name', 'IAmAStringWithSpaces13'];
    yield 'package_name' => [$input, 'package_name', 'i-am-a_string-with-spaces-13'];
    yield 'log_entry' => [$input, 'log_entry', $input];
    yield 'code_comment_title' => [$input, 'code_comment_title', $input];
  }

  public function testConvertStringInvalidType(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Invalid conversion type: dummy_type');
    convert_string('test', 'dummy_type');
  }

  #[DataProvider('dataProviderIsBinaryFile')]
  public function testIsBinaryFile(string $content, bool $expected): void {
    $file = self::$sut . '/test_file';
    File::dump($file, $content);
    $this->assertSame($expected, is_binary_file($file));
  }

  public static function dataProviderIsBinaryFile(): \Iterator {
    yield 'text content' => ['Hello World', FALSE];
    yield 'empty file' => ['', FALSE];
    yield 'binary with null byte' => ["Hello\0World", TRUE];
    yield 'only null bytes' => ["\0\0\0", TRUE];
    yield 'multiline text' => ["line1\nline2\nline3", FALSE];
    yield 'binary at start' => ["\0text after null", TRUE];
    yield 'php content' => ['<?php echo "hello"; ?>', FALSE];
  }

  public function testIsBinaryFileMissing(): void {
    // The only caller, 'get_files()', passes files it has just found, so the
    // defensive 'fopen() === FALSE' branch is unreachable from production
    // code. 'fopen()' is allowed to warn, so the handler discards 'E_WARNING'
    // to keep PHPUnit's 'failOnWarning' from aborting the test.
    set_error_handler(static fn(): bool => TRUE, E_WARNING);
    try {
      $this->assertTrue(is_binary_file(self::$sut . '/nonexistent_file'));
    }
    finally {
      restore_error_handler();
    }
  }

  #[DataProvider('dataProviderPrintHelp')]
  public function testPrintHelp(string $needle): void {
    $output = $this->capture(fn() => print_help());

    $this->assertStringContainsString($needle, $output);
  }

  public static function dataProviderPrintHelp(): \Iterator {
    yield 'Eddy - project installation.' => ['Eddy - project installation.'];
    yield 'Usage:' => ['Usage:'];
    yield 'install.php' => ['install.php'];
    yield '--help' => ['--help'];
    yield '--version' => ['--version'];
    yield 'empty directory' => ['In an empty directory, it downloads its own'];
    yield 'defaults without a terminal' => ['Without a terminal, such as in CI, each prompt without its variable takes'];
    yield 'INSTALL_NAME' => ['INSTALL_NAME'];
    yield 'INSTALL_MACHINE_NAME' => ['INSTALL_MACHINE_NAME'];
    yield 'INSTALL_TYPE' => ['INSTALL_TYPE'];
    yield 'INSTALL_DRUPAL_VERSION' => ['INSTALL_DRUPAL_VERSION'];
    yield 'INSTALL_COMMAND_WRAPPER' => ['INSTALL_COMMAND_WRAPPER'];
    yield 'INSTALL_TOOLS' => ['INSTALL_TOOLS'];
    yield 'INSTALL_RENOVATE_AUTOMERGE' => ['INSTALL_RENOVATE_AUTOMERGE'];
    yield 'INSTALL_EXAMPLES' => ['INSTALL_EXAMPLES'];
    yield 'INSTALL_DEVCONTAINER' => ['INSTALL_DEVCONTAINER'];
    yield 'INSTALL_AGENTS' => ['INSTALL_AGENTS'];
    yield 'INSTALL_REMOVE_SELF' => ['INSTALL_REMOVE_SELF'];
    yield 'INSTALL_PROCEED' => ['INSTALL_PROCEED'];
    yield 'INSTALL_BRANCHES' => ['INSTALL_BRANCHES'];
    yield 'INSTALL_GITHUB_REPOSITORY' => ['INSTALL_GITHUB_REPOSITORY'];
    yield 'INSTALL_TEMPLATE_ARCHIVE' => ['INSTALL_TEMPLATE_ARCHIVE'];
    yield 'INSTALL_TEMPLATE_ARCHIVE_SHA256' => ['INSTALL_TEMPLATE_ARCHIVE_SHA256'];
  }

  public function testMainVersion(): void {
    $output = $this->capture(fn(): int => main(['install.php', '--version']));

    // The checkout's copy has no version until an archive expands it.
    $this->assertSame('development' . "\n", $output);
  }

  public function testMainDownloadsIntoEmptyDirectory(): void {
    self::envSet('INSTALL_TEMPLATE_ARCHIVE', self::templateArchive(['install.php' => self::stubInstaller()]));
    File::mkdir(self::$sut . '/.git');
    chdir(self::$sut);

    $output = $this->capture(fn() => $this->assertSame(0, main(['install.php', '--first'])));

    self::assertDownloadOutput($output, TRUE);
    $this->assertSame(['--first'], self::stubInstallerRun(self::$sut)['args']);
  }

  /**
   * @param array<int, string> $entries
   */
  #[DataProvider('dataProviderMainWithoutTemplate')]
  public function testMainWithoutTemplate(array $entries, string $expected): void {
    foreach ($entries as $entry) {
      File::dump(self::$sut . '/' . $entry, '');
    }

    chdir(self::$sut);

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage(sprintf('The current directory holds no copy of the template and is not empty: %s. Run the installer in a copy of the template, or in an empty directory to download the template there.', $expected));

    main(['install.php']);
  }

  public static function dataProviderMainWithoutTemplate(): \Iterator {
    yield '1 entry' => [['README.md'], 'README.md'];
    yield '1 entry beside the checksum files' => [['README.md', 'SHA256SUMS', 'SHA256SUMS.asc', '.git/HEAD'], 'README.md'];
    yield '2 entries' => [['README.md', 'src/Example.php'], 'README.md and src'];
    yield '5 entries' => [['a', 'b', 'c', 'd', 'e'], 'a, b, c, d and e'];
    yield '6 entries' => [['a', 'b', 'c', 'd', 'e', 'f'], 'a, b, c, d, e and 1 more'];
    yield '8 entries' => [['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'], 'a, b, c, d, e and 3 more'];
  }

  /**
   * The Drupal version prompt starts with the newest stable major checked.
   *
   * The loop mirrors how the multiselect decides which options render checked.
   * Each option key is compared strictly against the default list, both
   * normalised to strings, so the assertion holds without driving the widget.
   */
  public function testDrupalVersionDefault(): void {
    $default = drupal_version_default();

    $checked = [];
    foreach (array_keys(drupal_version_options()) as $key) {
      $checked[(string) $key] = in_array((string) $key, $default, TRUE);
    }

    $this->assertSame(['10' => FALSE, '11' => FALSE, '12' => TRUE], $checked);
  }

  /**
   * @param array<int, string> $expected_unchecked
   *   The tools that start unchecked.
   */
  #[DataProvider('dataProviderToolDefault')]
  public function testToolDefault(string $type, array $expected_unchecked): void {
    $expected = array_values(array_diff(array_keys(tool_options()), $expected_unchecked));

    $this->assertSame($expected, tool_default($type));
  }

  public static function dataProviderToolDefault(): \Iterator {
    yield 'theme checks every tool' => ['theme', []];
    yield 'module leaves SDC Devel unchecked' => ['module', ['sdc_devel']];
  }

  /**
   * The shipped build default is the highest pre-selected major.
   *
   * The scaffold then builds what a project installed with the default
   * selection builds.
   */
  public function testDrupalVersionShippedBuildDefault(): void {
    $shipped_default = (string) max(array_map(intval(...), drupal_version_default()));

    $config = json_decode(File::read(self::rootDir() . '/composer.dev.json'), TRUE);
    $this->assertIsArray($config);
    /** @var array{extra?: array{eddy?: array{'drupal-version'?: string}}} $config */

    $this->assertSame($shipped_default, $config['extra']['eddy']['drupal-version'] ?? NULL);
  }

  /**
   * @param non-empty-array<int|string> $majors
   */
  #[DataProvider('dataProviderDrupalVersionBuildDefault')]
  public function testDrupalVersionBuildDefault(array $majors, string $expected): void {
    $this->assertSame($expected, drupal_version_build_default($majors));
  }

  public static function dataProviderDrupalVersionBuildDefault(): \Iterator {
    yield 'newest stable major' => [['12'], '12'];
    yield 'older major' => [['10'], '10'];
    yield 'highest stable major' => [['10', '11'], '11'];
    yield 'every major' => [['10', '11', '12'], '12'];
    yield 'pre-release major next to a stable one' => [['12', '13'], '12'];
    yield 'pre-release major next to an older one' => [['11', '13'], '11'];
    yield 'pre-release major alone' => [['13'], '13'];
    yield 'lowest of the pre-release majors' => [['14', '13'], '13'];
    yield 'unordered selection' => [['12', '10', '11'], '12'];
    yield 'integers' => [[13, 12], '12'];
  }

  /**
   * @param array<int|string> $majors
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderSortDrupalMajors')]
  public function testSortDrupalMajors(array $majors, array $expected): void {
    $this->assertSame($expected, sort_drupal_majors($majors));
  }

  public static function dataProviderSortDrupalMajors(): \Iterator {
    yield 'none' => [[], []];
    yield 'sorted' => [['10', '11'], ['10', '11']];
    yield 'numeric order' => [['12', '9', '10'], ['9', '10', '12']];
    yield 'duplicates' => [['11', '10', '11'], ['10', '11']];
    yield 'integers' => [[11, 10], ['10', '11']];
  }

  /**
   * @param array<string> $versions
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderSortPhpVersions')]
  public function testSortPhpVersions(array $versions, array $expected): void {
    $this->assertSame($expected, sort_php_versions($versions));
  }

  public static function dataProviderSortPhpVersions(): \Iterator {
    yield 'none' => [[], []];
    yield 'sorted' => [['8.3', '8.4'], ['8.3', '8.4']];
    yield 'version order' => [['8.10', '9.0', '8.9'], ['8.9', '8.10', '9.0']];
    yield 'duplicates' => [['8.5', '8.3', '8.5'], ['8.3', '8.5']];
    yield 'keyed versions' => [[3 => '8.4', 7 => '8.3'], ['8.3', '8.4']];
  }

  /**
   * @param array<int|string> $majors
   */
  #[DataProvider('dataProviderCoreVersionRequirement')]
  public function testCoreVersionRequirement(array $majors, string $expected): void {
    $this->assertSame($expected, core_version_requirement($majors));
  }

  public static function dataProviderCoreVersionRequirement(): \Iterator {
    yield '1 major' => [['11'], 'core_version_requirement: ^11'];
    yield '2 majors' => [['10', '11'], 'core_version_requirement: ^10 || ^11'];
    yield '3 majors' => [['10', '11', '12'], 'core_version_requirement: ^10 || ^11 || ^12'];
    yield 'unordered' => [['12', '10'], 'core_version_requirement: ^10 || ^12'];
  }

  /**
   * @param array<int|string> $majors
   */
  #[DataProvider('dataProviderPhpunitConfigComment')]
  public function testPhpunitConfigComment(array $majors, string $expected): void {
    $this->assertSame($expected, phpunit_config_comment($majors));
  }

  public static function dataProviderPhpunitConfigComment(): \Iterator {
    yield 'no major' => [[], '<!-- PHPUnit configuration. -->'];
    yield '1 major' => [['11'], '<!-- Drupal 11 PHPUnit configuration. -->'];
    yield '2 majors' => [['11', '12'], '<!-- Drupal 11 and 12 PHPUnit configuration. -->'];
    yield '3 majors' => [['10', '11', '12'], '<!-- Drupal 10, 11 and 12 PHPUnit configuration. -->'];
    yield 'unordered' => [['12', '11'], '<!-- Drupal 11 and 12 PHPUnit configuration. -->'];
  }

  /**
   * @param array<int|string> $majors
   */
  #[DataProvider('dataProviderPhpBadges')]
  public function testPhpBadges(array $majors, string $expected): void {
    $this->assertSame($expected, php_badges($majors));
  }

  public static function dataProviderPhpBadges(): \Iterator {
    $php83 = '![PHP 8.3](https://img.shields.io/badge/PHP-8.3-777BB4.svg)';
    $php84 = '![PHP 8.4](https://img.shields.io/badge/PHP-8.4-777BB4.svg)';
    $php85 = '![PHP 8.5](https://img.shields.io/badge/PHP-8.5-777BB4.svg)';

    yield 'no major' => [[], ''];
    yield 'Drupal 10' => [['10'], implode("\n", [$php83, $php84])];
    yield 'Drupal 11' => [['11'], implode("\n", [$php83, $php84, $php85])];
    yield 'Drupal 12' => [['12'], $php85];
    yield 'majors sharing versions' => [['10', '11'], implode("\n", [$php83, $php84, $php85])];
    yield 'majors sharing no version' => [['10', '12'], implode("\n", [$php83, $php84, $php85])];
    yield 'every major' => [['10', '11', '12'], implode("\n", [$php83, $php84, $php85])];
    yield 'unordered' => [['12', '10'], implode("\n", [$php83, $php84, $php85])];
    yield 'integers' => [[12, 11], implode("\n", [$php83, $php84, $php85])];
    yield 'unknown major' => [['9', '12'], $php85];
  }

  /**
   * The template README holds the PHP badges of every supported major, so the
   * installer finds them to render for the selected majors.
   */
  public function testPhpBadgesTemplate(): void {
    $readme = File::read(self::rootDir() . '/README.dist.md');
    $badges = php_badges(array_keys(drupal_version_options()));

    preg_match_all('/^!\[PHP .*$/m', $readme, $matches);

    $this->assertSame($badges, implode("\n", $matches[0]), 'README.dist.md does not hold the PHP badges of every supported major.');
    $this->assertStringContainsString("\n" . $badges . "\n", $readme, 'The PHP badges in README.dist.md are not on consecutive lines.');
  }

  /**
   * @param array<string> $majors
   * @param array<string, string> $files
   * @param array<string, string> $expected
   */
  #[DataProvider('dataProviderProcessDrupalVersionText')]
  public function testProcessDrupalVersionText(array $majors, array $files, array $expected): void {
    chdir(self::$sut);

    foreach ($files as $name => $content) {
      File::dump(self::$sut . '/' . $name, $content);
    }

    process_drupal_version_text($majors);

    foreach ($expected as $name => $content) {
      $this->assertSame($content, File::read(self::$sut . '/' . $name), $name . ' content mismatch.');
    }
  }

  public static function dataProviderProcessDrupalVersionText(): \Iterator {
    $info = static fn(string $constraint): string => "name: Test\ncore_version_requirement: " . $constraint . "\n";
    $phpunit = static fn(string $comment): string => "<?xml version=\"1.0\"?>\n" . $comment . "\n<phpunit/>\n";
    $readme = static fn(string ...$versions): string => "<div>\n" . implode('', array_map(static fn(string $version): string => '![PHP ' . $version . '](https://img.shields.io/badge/PHP-' . $version . "-777BB4.svg)\n", $versions)) . "</div>\n";
    $template = [
      'test.info.yml' => $info('^10 || ^11 || ^12'),
      'phpunit.xml' => $phpunit('<!-- Drupal 11 and 12 PHPUnit configuration. -->'),
      'phpunit.d10.xml' => $phpunit('<!-- Drupal 10 PHPUnit configuration. -->'),
      'README.md' => $readme('8.3', '8.4', '8.5'),
    ];

    yield 'every major' => [['10', '11', '12'], $template, $template];

    yield 'a major with a configuration of its own' => [
      ['10', '11'],
      $template,
      [
        'test.info.yml' => $info('^10 || ^11'),
        'phpunit.xml' => $phpunit('<!-- Drupal 11 PHPUnit configuration. -->'),
        'phpunit.d10.xml' => $phpunit('<!-- Drupal 10 PHPUnit configuration. -->'),
        'README.md' => $readme('8.3', '8.4', '8.5'),
      ],
    ];

    yield 'only a major with a configuration of its own' => [
      ['10'],
      $template,
      [
        'test.info.yml' => $info('^10'),
        'phpunit.xml' => $phpunit('<!-- PHPUnit configuration. -->'),
        'README.md' => $readme('8.3', '8.4'),
      ],
    ];

    yield 'only a major without the older PHP versions' => [
      ['12'],
      $template,
      [
        'test.info.yml' => $info('^12'),
        'phpunit.xml' => $phpunit('<!-- Drupal 12 PHPUnit configuration. -->'),
        'README.md' => $readme('8.5'),
      ],
    ];

    yield 'no configuration of their own' => [
      ['10', '12'],
      [
        'test.info.yml' => $info('^10 || ^11 || ^12'),
        'phpunit.xml' => $phpunit('<!-- Drupal 10, 11 and 12 PHPUnit configuration. -->'),
        'README.md' => $readme('8.3', '8.4', '8.5'),
      ],
      [
        'test.info.yml' => $info('^10 || ^12'),
        'phpunit.xml' => $phpunit('<!-- Drupal 10 and 12 PHPUnit configuration. -->'),
        'README.md' => $readme('8.3', '8.4', '8.5'),
      ],
    ];

    yield 'unordered selection' => [
      ['12', '11'],
      $template,
      [
        'test.info.yml' => $info('^11 || ^12'),
        'phpunit.xml' => $phpunit('<!-- Drupal 11 and 12 PHPUnit configuration. -->'),
        'README.md' => $readme('8.3', '8.4', '8.5'),
      ],
    ];

    yield 'text for other majors stays' => [
      ['11'],
      ['test.info.yml' => $info('^10 || ^11'), 'phpunit.xml' => $phpunit('<!-- Drupal 11 PHPUnit configuration. -->'), 'README.md' => $readme('8.3', '8.4')],
      ['test.info.yml' => $info('^10 || ^11'), 'phpunit.xml' => $phpunit('<!-- Drupal 11 PHPUnit configuration. -->'), 'README.md' => $readme('8.3', '8.4')],
    ];
  }

  /**
   * @param array<string> $majors
   * @param array<string, string> $files
   * @param array<string, string|null> $expected
   */
  #[DataProvider('dataProviderRemoveDrupalVersions')]
  public function testRemoveDrupalVersions(array $majors, array $files, array $expected): void {
    chdir(self::$sut);

    foreach ($files as $name => $content) {
      File::dump(self::$sut . '/' . $name, $content);
    }

    remove_drupal_versions($majors);

    foreach ($expected as $name => $content) {
      $path = self::$sut . '/' . $name;

      if ($content === NULL) {
        $this->assertFileDoesNotExist($path);

        continue;
      }

      $this->assertSame($content, File::read($path), $name . ' content mismatch.');
    }
  }

  public static function dataProviderRemoveDrupalVersions(): \Iterator {
    $workflow = static fn(string ...$majors): string => "jobs:\n" . implode('', array_map(static fn(string $major): string => '#;< DRUPAL_' . $major . "\n  d" . $major . ": {}\n#;> DRUPAL_" . $major . "\n", $majors));
    $contributing = static fn(string $sentence): string => 'The `phpunit.xml` file configures PHPUnit to run the tests' . $sentence . " Drupal core's bootstrap file.\n";
    $template = [
      'test.yml' => $workflow('10', '11'),
      '.gitattributes' => "# phpunit.d10.xml    export-ignore\n# phpunit.xml        export-ignore\n",
      'CONTRIBUTING.md' => $contributing(', and `phpunit.d10.xml` replaces it in a Drupal 10 build. Both use'),
      'phpunit.d10.xml' => "<phpunit/>\n",
    ];
    $without_d10 = [
      '.gitattributes' => "# phpunit.xml        export-ignore\n",
      'CONTRIBUTING.md' => $contributing('. It uses'),
      'phpunit.d10.xml' => NULL,
    ];

    yield 'no major' => [[], $template, $template];
    yield 'a major with a specification' => [['10'], $template, ['test.yml' => $workflow('11')] + $without_d10];
    yield 'a major without a specification' => [['11'], $template, ['test.yml' => $workflow('10')] + $template];
    yield 'every major' => [['10', '11'], $template, ['test.yml' => $workflow()] + $without_d10];
  }

  /**
   * @param array<string> $types
   * @param array<string, string> $files
   * @param array<string, string|null> $expected
   * @param array<string, bool> $expected_dirs
   */
  #[DataProvider('dataProviderRemoveExtensionTypes')]
  public function testRemoveExtensionTypes(array $types, array $files, array $expected, array $expected_dirs): void {
    chdir(self::$sut);

    foreach ($files as $name => $content) {
      File::dump(self::$sut . '/' . $name, $content);
    }

    remove_extension_types($types);

    foreach ($expected as $name => $content) {
      $path = self::$sut . '/' . $name;

      if ($content === NULL) {
        $this->assertFileDoesNotExist($path);

        continue;
      }

      $this->assertSame($content, File::read($path), $name . ' content mismatch.');
    }

    foreach ($expected_dirs as $dir => $exists) {
      $this->assertSame($exists, File::exists(self::$sut . '/' . $dir), $dir . ' presence mismatch.');
    }
  }

  public static function dataProviderRemoveExtensionTypes(): \Iterator {
    $theme_block = "#;< EXTENSION_THEME\nbase theme: false\n#;> EXTENSION_THEME\n";
    $module_block = "#;< EXTENSION_MODULE\ndependencies: {}\n#;> EXTENSION_MODULE\n";
    $template = [
      'your_extension.info.yml' => "type: module\n" . $theme_block . $module_block,
      'your_extension.module' => "<?php\n",
      'your_extension.theme' => "<?php\n",
      'src/Form/YourExtensionForm.php' => "<?php\n",
      'src/YourExtensionService.php' => "<?php\n",
      'tests/src/Unit/YourExtensionServiceUnitTest.php' => "<?php\n",
      'tests/src/FunctionalJavascript/YourExtensionSmokeFunctionalJavascriptTest.php' => "<?php\n",
    ];
    $without_module = [
      'your_extension.info.yml' => "type: module\n" . $theme_block,
      'your_extension.module' => NULL,
      'src/Form/YourExtensionForm.php' => NULL,
      'src/YourExtensionService.php' => NULL,
      'tests/src/Unit/YourExtensionServiceUnitTest.php' => NULL,
    ] + $template;
    $without_theme = [
      'your_extension.info.yml' => "type: module\n" . $module_block,
      'your_extension.theme' => NULL,
    ] + $template;

    yield 'no type' => [[], $template, $template, ['src/Form' => TRUE, 'tests/src/Unit' => TRUE]];
    yield 'theme' => [['theme'], $template, $without_theme, ['src/Form' => TRUE, 'tests/src/Unit' => TRUE]];
    yield 'module' => [['module'], $template, $without_module, ['src' => FALSE, 'tests/src/Unit' => FALSE, 'tests/src' => TRUE]];
    yield 'module, with a project file beside its files' => [
      ['module'],
      $template + ['src/ProjectHelper.php' => "<?php\n"],
      $without_module + ['src/ProjectHelper.php' => "<?php\n"],
      ['src/Form' => FALSE, 'src' => TRUE],
    ];
    yield 'unknown type' => [['profile'], $template, $template, ['src/Form' => TRUE, 'tests/src/Unit' => TRUE]];
  }

  /**
   * Every major in 'drupal_version_specs()' is supported, and every file it
   * lists is in the template.
   */
  public function testDrupalVersionSpecsNameTemplateFiles(): void {
    $supported = array_keys(drupal_version_options());

    foreach (drupal_version_specs() as $major => $spec) {
      $this->assertContains($major, $supported, sprintf('Drupal %s has a specification but is not a supported major.', $major));

      foreach ($spec['files'] as $file) {
        $this->assertFileExists(self::rootDir() . '/' . $file, sprintf('Drupal %s lists "%s", which the template does not have.', $major, $file));
      }
    }
  }

  /**
   * The PHP versions of every supported major span the PHP versions of its CI
   * test jobs, and 'AGENTS.md' states the same range.
   */
  public function testDrupalVersionPhpVersions(): void {
    $php_versions = drupal_version_php_versions();

    $this->assertSame(array_keys(drupal_version_options()), array_keys($php_versions), 'The PHP versions do not list every supported major.');

    $tested = [];

    foreach (self::ciJobs(['test']) as $job) {
      $tested[(int) $job['drupal']][] = $job['php'];
    }

    $agents = File::read(self::rootDir() . '/AGENTS.md');

    foreach ($php_versions as $major => $versions) {
      $tested_versions = sort_php_versions($tested[$major] ?? []);

      $this->assertSame(sort_php_versions($versions), $versions, sprintf('The PHP versions of Drupal %s are not unique and in ascending order.', $major));
      $this->assertSame([], array_diff($tested_versions, $versions), sprintf('test.yml tests Drupal %s on a PHP version it does not list.', $major));
      $this->assertSame(self::phpVersionRange($tested_versions), self::phpVersionRange($versions), sprintf('The PHP versions of Drupal %s do not span the PHP versions of its test jobs.', $major));
      $this->assertStringContainsString("\n  - Drupal " . $major . ' on PHP ' . self::phpVersionRange($versions) . "\n", $agents, sprintf('AGENTS.md does not state the PHP range of Drupal %s.', $major));
    }
  }

  public function testExtensionTypeSpecsNameTemplateFiles(): void {
    $this->assertSame(['module', 'theme'], array_keys(extension_type_specs()));

    foreach (extension_type_specs() as $type => $spec) {
      foreach ($spec['files'] as $file) {
        $this->assertFileExists(self::rootDir() . '/' . $file, sprintf('The %s type lists "%s", which the template does not have.', $type, $file));
      }
    }
  }

  /**
   * @param array<string> $command_wrapper
   */
  #[DataProvider('dataProviderCommandWrapperText')]
  public function testCommandWrapperText(array $command_wrapper, string $command, string $expected): void {
    $this->assertSame($expected, command_wrapper_text($command_wrapper, $command));
  }

  public static function dataProviderCommandWrapperText(): \Iterator {
    yield 'both wrappers' => [['ahoy', 'makefile'], 'build', '`make build` or `ahoy build`'];
    yield 'both wrappers, selected in the other order' => [['makefile', 'ahoy'], 'build', '`make build` or `ahoy build`'];
    yield 'ahoy' => [['ahoy'], 'lint', '`ahoy lint`'];
    yield 'makefile' => [['makefile'], 'test', '`make test`'];
    yield 'binaries' => [['ahoy', 'makefile'], '', '`make` or `ahoy`'];
    yield 'no wrapper' => [[], 'build', ''];
    yield 'unknown wrapper' => [['unknown'], 'build', ''];
  }

  /**
   * @param array<string> $command_wrapper
   */
  #[DataProvider('dataProviderProcessCommandWrapperText')]
  public function testProcessCommandWrapperText(array $command_wrapper, string $expected): void {
    chdir(self::$sut);
    File::dump(self::$sut . '/AGENTS.md', self::wrapperText('`make` or `ahoy`', '`make build` or `ahoy build`', '`make lint` or `ahoy lint`', '`make test` or `ahoy test`', 'The command wrappers and CI run it'));

    process_command_wrapper_text($command_wrapper);

    $this->assertSame($expected, File::read(self::$sut . '/AGENTS.md'));
  }

  public static function dataProviderProcessCommandWrapperText(): \Iterator {
    $template = self::wrapperText('`make` or `ahoy`', '`make build` or `ahoy build`', '`make lint` or `ahoy lint`', '`make test` or `ahoy test`', 'The command wrappers and CI run it');

    yield 'both wrappers' => [['ahoy', 'makefile'], $template];
    yield 'ahoy' => [['ahoy'], self::wrapperText('`ahoy`', '`ahoy build`', '`ahoy lint`', '`ahoy test`', 'The command wrappers and CI run it')];
    yield 'makefile' => [['makefile'], self::wrapperText('`make`', '`make build`', '`make lint`', '`make test`', 'The command wrappers and CI run it')];
    yield 'no wrapper' => [[], self::wrapperText('`make` or `ahoy`', '`make build` or `ahoy build`', '`make lint` or `ahoy lint`', '`make test` or `ahoy test`', 'CI runs it')];
  }

  /**
   * @param array<string> $items
   */
  #[DataProvider('dataProviderJoinList')]
  public function testJoinList(array $items, string $conjunction, string $expected): void {
    $this->assertSame($expected, join_list($items, $conjunction));
  }

  public static function dataProviderJoinList(): \Iterator {
    yield 'no items' => [[], 'and', ''];
    yield '1 item' => [['A'], 'and', 'A'];
    yield '2 items' => [['A', 'B'], 'and', 'A and B'];
    yield '3 items' => [['A', 'B', 'C'], 'and', 'A, B and C'];
    yield 'keyed items' => [[3 => 'A', 7 => 'B'], 'and', 'A and B'];
    yield 'other conjunction' => [['A', 'B', 'C'], 'or', 'A, B or C'];
  }

  /**
   * @param array<string> $command_wrapper
   * @param array<string> $expected
   */
  #[DataProvider('dataProviderNextSteps')]
  public function testNextSteps(array $command_wrapper, array $expected): void {
    $this->assertSame(implode("\n", $expected), next_steps($command_wrapper));
  }

  public static function dataProviderNextSteps(): \Iterator {
    $commit = '  1. Commit: git init && git add -A && git commit -m "Initial commit."';

    yield 'ahoy' => [['ahoy'], ['Next steps:', $commit, '  2. Build: ahoy build', '  3. Check: ahoy lint && ahoy test', '  4. Docs: https://eddy.drevops.com']];
    yield 'makefile' => [['makefile'], ['Next steps:', $commit, '  2. Build: make build', '  3. Check: make lint && make test', '  4. Docs: https://eddy.drevops.com']];
    yield 'both wrappers' => [['ahoy', 'makefile'], ['Next steps:', $commit, '  2. Build: make build', '  3. Check: make lint && make test', '  4. Docs: https://eddy.drevops.com']];
    yield 'no wrapper' => [[], ['Next steps:', $commit, '  2. Build and check: follow the commands in CONTRIBUTING.md', '  3. Docs: https://eddy.drevops.com']];
  }

  public function testInstallDrupalVersionsWithoutMajor(): void {
    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('At least one Drupal version is required.');

    install_drupal_versions(['drupal_versions' => [], 'version' => NULL]);
  }

  #[DataProvider('dataProviderMachineNameError')]
  public function testMachineNameError(string $machine_name, ?string $expected): void {
    $this->assertSame($expected, machine_name_error($machine_name));
  }

  public static function dataProviderMachineNameError(): \Iterator {
    yield 'valid' => ['force_crystal', NULL];
    yield 'digits after the first letter' => ['crystal2', NULL];
    yield 'empty' => ['', 'Machine name is required.'];
    yield 'uppercase' => ['Force_Crystal', 'Machine name must start with a lowercase letter and contain only lowercase letters, digits, and underscores.'];
    yield 'leading digit' => ['2crystal', 'Machine name must start with a lowercase letter and contain only lowercase letters, digits, and underscores.'];
  }

  #[DataProvider('dataProviderReadComposerDevJson')]
  public function testReadComposerDevJson(?string $content, ?array $expected): void {
    chdir(self::$sut);

    if ($content !== NULL) {
      File::dump('composer.dev.json', $content);
    }

    $this->assertSame($expected, read_composer_dev_json());
  }

  public static function dataProviderReadComposerDevJson(): \Iterator {
    yield 'missing file' => [NULL, NULL];
    yield 'not an object' => ['"text"', NULL];
    yield 'empty object' => ['{}', []];
    yield 'object' => ['{"require-dev": {"drupal/coder": "^8"}}', ['require-dev' => ['drupal/coder' => '^8']]];
  }

  #[DataProvider('dataProviderSetComposerDevEddyValue')]
  public function testSetComposerDevEddyValue(?string $content, string $key, string $value, ?string $expected): void {
    chdir(self::$sut);

    if ($content !== NULL) {
      File::dump('composer.dev.json', $content);
    }

    set_composer_dev_eddy_value($key, $value);

    if ($expected === NULL) {
      $this->assertFileDoesNotExist('composer.dev.json');

      return;
    }

    $this->assertSame($expected, File::read('composer.dev.json'));
  }

  public static function dataProviderSetComposerDevEddyValue(): \Iterator {
    yield 'missing file' => [NULL, 'drupal-version', '12', NULL];

    yield 'no extra' => [
      '{"require-dev": {"drupal/coder": "^8"}}',
      'drupal-version',
      '12',
      "{\n    \"require-dev\": {\n        \"drupal/coder\": \"^8\"\n    },\n    \"extra\": {\n        \"eddy\": {\n            \"drupal-version\": \"12\"\n        }\n    }\n}\n",
    ];

    yield 'extra is not a map' => [
      '{"extra": "none"}',
      'drupal-version',
      '12',
      "{\n    \"extra\": {\n        \"eddy\": {\n            \"drupal-version\": \"12\"\n        }\n    }\n}\n",
    ];

    yield 'existing value and an empty patches map' => [
      '{"extra": {"eddy": {"drupal-version": "11"}, "patches": {}}}',
      'drupal-version',
      '12',
      "{\n    \"extra\": {\n        \"eddy\": {\n            \"drupal-version\": \"12\"\n        },\n        \"patches\": {}\n    }\n}\n",
    ];

    yield 'new key after an existing one' => [
      '{"extra": {"eddy": {"drupal-version": "11"}}}',
      'version',
      '5.0.0',
      "{\n    \"extra\": {\n        \"eddy\": {\n            \"drupal-version\": \"11\",\n            \"version\": \"5.0.0\"\n        }\n    }\n}\n",
    ];
  }

  /**
   * @param array<string> $packages
   * @param array<string> $allow_plugins
   * @param array<string> $extra_keys
   */
  #[DataProvider('dataProviderRemoveComposerDevDependencies')]
  public function testRemoveComposerDevDependencies(?string $content, array $packages, array $allow_plugins, array $extra_keys, ?string $expected): void {
    chdir(self::$sut);

    if ($content !== NULL) {
      File::dump('composer.dev.json', $content);
    }

    remove_composer_dev_dependencies($packages, $allow_plugins, $extra_keys);

    if ($expected === NULL) {
      $this->assertFileDoesNotExist('composer.dev.json');

      return;
    }

    $this->assertSame($expected, File::read('composer.dev.json'));
  }

  public static function dataProviderRemoveComposerDevDependencies(): \Iterator {
    $config = '{"require-dev": {"drupal/coder": "^8", "phpstan/phpstan": "^2"}, "config": {"allow-plugins": {"phpstan/extension-installer": true, "tbachert/spi": true}, "sort-packages": true}, "extra": {"phpstan": {}, "patches": {}}}';

    yield 'missing file' => [NULL, ['drupal/coder'], [], [], NULL];
    yield 'nothing to remove' => [$config, [], [], [], $config];
    yield 'package, plugin and extra key' => [
      $config,
      ['phpstan/phpstan'],
      ['phpstan/extension-installer'],
      ['phpstan'],
      "{\n    \"require-dev\": {\n        \"drupal/coder\": \"^8\"\n    },\n    \"config\": {\n        \"allow-plugins\": {\n            \"tbachert/spi\": true\n        },\n        \"sort-packages\": true\n    },\n    \"extra\": {\n        \"patches\": {}\n    }\n}\n",
    ];
    yield 'last allowed plugin' => [
      '{"config": {"allow-plugins": {"phpstan/extension-installer": true}, "sort-packages": true}}',
      [],
      ['phpstan/extension-installer'],
      [],
      "{\n    \"config\": {\n        \"sort-packages\": true\n    }\n}\n",
    ];
    yield 'last config key' => [
      '{"require-dev": {"drupal/coder": "^8"}, "config": {"allow-plugins": {"phpstan/extension-installer": true}}}',
      [],
      ['phpstan/extension-installer'],
      [],
      "{\n    \"require-dev\": {\n        \"drupal/coder\": \"^8\"\n    }\n}\n",
    ];
  }

  #[DataProvider('dataProviderRemoveComposerScaffoldMapping')]
  public function testRemoveComposerScaffoldMapping(?string $content, ?string $expected): void {
    chdir(self::$sut);

    if ($content !== NULL) {
      File::dump('composer.dev.json', $content);
    }

    remove_composer_scaffold_mapping('[web-root]/.eslintrc.json');

    if ($expected === NULL) {
      $this->assertFileDoesNotExist('composer.dev.json');

      return;
    }

    $this->assertSame($expected, File::read('composer.dev.json'));
  }

  public static function dataProviderRemoveComposerScaffoldMapping(): \Iterator {
    $no_extra = '{"require-dev": {"drupal/coder": "^8"}}';
    $no_scaffold = '{"extra": {"patches": {}}}';
    $no_mappings = '{"extra": {"drupal-scaffold": {"locations": {"web-root": "web/"}}}}';

    yield 'missing file' => [NULL, NULL];
    yield 'no extra' => [$no_extra, $no_extra];
    yield 'no scaffold settings' => [$no_scaffold, $no_scaffold];
    yield 'no file mappings' => [$no_mappings, $no_mappings];
    yield 'other mappings stay' => [
      '{"extra": {"drupal-scaffold": {"file-mapping": {"[web-root]/.eslintrc.json": false, "[web-root]/.editorconfig": false}}}}',
      "{\n    \"extra\": {\n        \"drupal-scaffold\": {\n            \"file-mapping\": {\n                \"[web-root]/.editorconfig\": false\n            }\n        }\n    }\n}\n",
    ];
    yield 'last mapping prunes its parents' => [
      '{"extra": {"drupal-scaffold": {"file-mapping": {"[web-root]/.eslintrc.json": false}}, "patches": {}}}',
      "{\n    \"extra\": {\n        \"patches\": {}\n    }\n}\n",
    ];
  }

  #[DataProvider('dataProviderTemplateVersion')]
  public function testTemplateVersion(string $describe, ?string $expected): void {
    $this->assertSame($expected, template_version($describe));
  }

  public static function dataProviderTemplateVersion(): \Iterator {
    yield 'release tag' => ['5.0.0', '5.0.0'];
    yield 'pre-release tag' => ['5.0.0-alpha1', '5.0.0-alpha1'];
    yield 'commit after a tag' => ['5.0.0-3-g1a2b3c4', '5.0.0-3-g1a2b3c4'];
    yield 'build metadata' => ['5.0.0+build.1', '5.0.0+build.1'];
    yield 'unexpanded placeholder' => ['$Format:%(describe:tags=true)$', NULL];
    yield 'no tag to describe' => ['', NULL];
    yield 'whitespace' => ['5.0.0 ', NULL];
    yield 'slash' => ['release/5.0.0', NULL];
  }

  /**
   * 'git archive' expands the version placeholder and nothing else.
   */
  #[DataProvider('dataProviderTemplateVersionArchive')]
  public function testTemplateVersionArchive(?string $tag, int $commits_after_tag, string $expected_pattern): void {
    $root = self::rootDir();
    File::copy($root . '/install.php', self::$sut . '/install.php');
    File::copy($root . '/.gitattributes', self::$sut . '/.gitattributes');

    self::gitInit(self::$sut);
    self::gitRun(self::$sut, ['add', '--all']);
    self::gitRun(self::$sut, ['commit', '--message', 'Release']);

    if ($tag !== NULL) {
      self::gitRun(self::$sut, ['tag', $tag]);
    }

    for ($i = 0; $i < $commits_after_tag; $i++) {
      self::gitRun(self::$sut, ['commit', '--allow-empty', '--message', 'Change']);
    }

    self::gitRun(self::$sut, ['archive', '--output=archive.tar', 'HEAD', 'install.php']);
    $process = new Process(['tar', '-xOf', 'archive.tar', 'install.php'], self::$sut);
    $process->mustRun();
    $archived = $process->getOutput();

    $source = File::read($root . '/install.php');
    $pattern = "/^const TEMPLATE_VERSION = '(.*)';$/m";

    if (preg_match($pattern, $source, $source_match) !== 1) {
      $this->fail('The source holds no version constant.');
    }

    if (preg_match($pattern, $archived, $archived_match) !== 1) {
      $this->fail('The archive holds no version constant.');
    }

    $this->assertMatchesRegularExpression($expected_pattern, $archived_match[1]);
    $this->assertSame(str_replace($source_match[0], $archived_match[0], $source), $archived, 'The archive changes only the version constant.');
    $this->assertSame($archived_match[1] === '' ? NULL : $archived_match[1], template_version($archived_match[1]));

    File::dump(self::$sut . '/archived/install.php', $archived);
    $version = new Process([PHP_BINARY, 'install.php', '--version'], self::$sut . '/archived', ['SCRIPT_RUN_SKIP' => FALSE]);
    $version->mustRun();
    $this->assertSame(($archived_match[1] === '' ? 'development' : $archived_match[1]) . "\n", $version->getOutput());
  }

  public static function dataProviderTemplateVersionArchive(): \Iterator {
    yield 'tagged commit' => ['1.2.3', 0, '/^1\.2\.3$/'];
    yield 'commit after a tag' => ['1.2.3', 2, '/^1\.2\.3-2-g[0-9a-f]+$/'];
    yield 'untagged commit' => [NULL, 0, '/^$/'];
  }

  #[DataProvider('dataProviderTemplateArchiveUrl')]
  public function testTemplateArchiveUrl(?string $version, string $expected): void {
    $this->assertSame($expected, template_archive_url($version));
  }

  public static function dataProviderTemplateArchiveUrl(): \Iterator {
    yield 'release tag' => ['5.0.0', 'https://github.com/drevops/eddy/archive/5.0.0.tar.gz'];
    yield 'pre-release tag' => ['5.0.0-alpha4', 'https://github.com/drevops/eddy/archive/5.0.0-alpha4.tar.gz'];
    yield 'commit after a tag' => ['5.0.0-3-g1a2b3c4', 'https://github.com/drevops/eddy/archive/1a2b3c4.tar.gz'];
    yield 'commit after a pre-release tag' => ['5.0.0-alpha4-12-g1a2b3c4d', 'https://github.com/drevops/eddy/archive/1a2b3c4d.tar.gz'];
    yield 'commit' => ['1a2b3c4', 'https://github.com/drevops/eddy/archive/1a2b3c4.tar.gz'];
    yield 'no version' => [NULL, 'https://github.com/drevops/eddy/archive/main.tar.gz'];
  }

  /**
   * @param array<string, string> $env
   * @param array{string, string|null}|null $expected
   */
  #[DataProvider('dataProviderTemplateArchive')]
  public function testTemplateArchive(array $env, ?string $version, string $url, string $sha256, ?array $expected, ?string $expected_exception = NULL): void {
    foreach ($env as $name => $value) {
      self::envSet($name, $value);
    }

    if ($expected_exception !== NULL) {
      $this->expectException(\Exception::class);
      $this->expectExceptionMessage($expected_exception);
    }

    $this->assertSame($expected, template_archive($version, $url, $sha256));
  }

  public static function dataProviderTemplateArchive(): \Iterator {
    $url = 'https://github.com/drevops/eddy/releases/download/5.0.0/eddy-5.0.0.tar.gz';
    $sha256 = str_repeat('a', 64);
    $no_url = '__EDDY_TEMPLATE_ARCHIVE_URL__';
    $no_sha256 = '__EDDY_TEMPLATE_ARCHIVE_SHA256__';

    yield 'stamped archive' => [[], '5.0.0', $url, $sha256, [$url, $sha256]];
    yield 'stamped archive with an uppercase checksum' => [[], '5.0.0', $url, strtoupper($sha256), [$url, $sha256]];
    yield 'stamped archive with a malformed checksum' => [[], '5.0.0', $url, 'abc', NULL, 'The checksum of ' . $url . ' is not a SHA-256 checksum: "abc".'];
    yield 'stamped archive without a checksum' => [[], '5.0.0', $url, $no_sha256, NULL, 'The checksum of ' . $url . ' is not a SHA-256 checksum: "__EDDY_TEMPLATE_ARCHIVE_SHA256__".'];
    yield 'release version without a stamped archive' => [[], '5.0.0', $no_url, $no_sha256, ['https://github.com/drevops/eddy/archive/5.0.0.tar.gz', NULL]];
    yield 'development version' => [[], NULL, $no_url, $no_sha256, ['https://github.com/drevops/eddy/archive/main.tar.gz', NULL]];
    yield 'override' => [['INSTALL_TEMPLATE_ARCHIVE' => '/archive.tar.gz'], '5.0.0', $url, $sha256, ['/archive.tar.gz', NULL]];
    yield 'override with a checksum' => [['INSTALL_TEMPLATE_ARCHIVE' => '/archive.tar.gz', 'INSTALL_TEMPLATE_ARCHIVE_SHA256' => strtoupper($sha256)], NULL, $no_url, $no_sha256, ['/archive.tar.gz', $sha256]];
    yield 'override with a malformed checksum' => [['INSTALL_TEMPLATE_ARCHIVE' => '/archive.tar.gz', 'INSTALL_TEMPLATE_ARCHIVE_SHA256' => 'abc'], NULL, $no_url, $no_sha256, NULL, 'INSTALL_TEMPLATE_ARCHIVE_SHA256 is not a SHA-256 checksum: "abc".'];
    yield 'checksum without an override' => [['INSTALL_TEMPLATE_ARCHIVE_SHA256' => $sha256], NULL, $no_url, $no_sha256, ['https://github.com/drevops/eddy/archive/main.tar.gz', NULL]];
  }

  #[DataProvider('dataProviderTemplateArchiveSha256')]
  public function testTemplateArchiveSha256(string $sha256, ?string $expected): void {
    if ($expected === NULL) {
      $this->expectException(\Exception::class);
      $this->expectExceptionMessage(sprintf('The value is not a SHA-256 checksum: "%s".', $sha256));
    }

    $this->assertSame($expected, template_archive_sha256($sha256, 'The value'));
  }

  public static function dataProviderTemplateArchiveSha256(): \Iterator {
    yield 'lowercase' => [str_repeat('0f', 32), str_repeat('0f', 32)];
    yield 'uppercase' => [str_repeat('0F', 32), str_repeat('0f', 32)];
    yield '63 digits' => [str_repeat('a', 63), NULL];
    yield '65 digits' => [str_repeat('a', 65), NULL];
    yield 'non-hexadecimal digit' => [str_repeat('a', 63) . 'g', NULL];
    yield 'trailing newline' => [str_repeat('a', 64) . "\n", NULL];
    yield 'empty' => ['', NULL];
  }

  /**
   * @param array<int, string> $entries
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderDirectoryEntries')]
  public function testDirectoryEntries(array $entries, string $installer, array $expected): void {
    foreach ($entries as $entry) {
      str_ends_with($entry, '/') ? File::mkdir(self::$sut . '/' . $entry) : File::dump(self::$sut . '/' . $entry, '');
    }

    $this->assertSame($expected, directory_entries(self::$sut, self::$sut . '/' . $installer));
  }

  public static function dataProviderDirectoryEntries(): \Iterator {
    yield 'empty' => [[], 'install.php', []];
    yield 'installer' => [['install.php'], 'install.php', []];
    yield 'installer under another name' => [['installer.php'], 'installer.php', []];
    yield 'hidden entries' => [['install.php', '.git/', '.DS_Store', '.idea/'], 'install.php', []];
    yield 'checksum files' => [['install.php', 'SHA256SUMS', 'SHA256SUMS.asc'], 'install.php', []];
    yield 'checksum files without the installer' => [['SHA256SUMS', 'SHA256SUMS.asc'], 'install.php', []];
    yield 'checksum directory' => [['install.php', 'SHA256SUMS/'], 'install.php', ['SHA256SUMS']];
    yield 'checksum file under another name' => [['install.php', 'SHA256SUMS.txt'], 'install.php', ['SHA256SUMS.txt']];
    yield 'file' => [['install.php', 'README.md'], 'install.php', ['README.md']];
    yield 'directory' => [['install.php', 'src/'], 'install.php', ['src']];
    yield 'entries in order' => [['install.php', 'src/', 'README.md', 'SHA256SUMS', 'composer.json'], 'install.php', ['README.md', 'composer.json', 'src']];
    yield 'installer elsewhere' => [['install.php'], 'elsewhere/install.php', ['install.php']];
  }

  public function testDownloadTemplate(): void {
    $archive = self::templateArchive([
      'install.php' => '<?php // Template installer.',
      '.gitignore' => '/build',
      '.claude/settings.json' => '{}',
      'src/Example.php' => '<?php // Example.',
    ]);
    File::dump(self::$sut . '/install.php', '<?php // Downloaded installer.');
    File::dump(self::$sut . '/.claude/settings.local.json', '{"local": true}');

    download_template($archive, self::$sut);

    $this->assertSame('<?php // Template installer.', File::read(self::$sut . '/install.php'));
    $this->assertSame('/build', File::read(self::$sut . '/.gitignore'));
    $this->assertSame('{}', File::read(self::$sut . '/.claude/settings.json'));
    $this->assertSame('{"local": true}', File::read(self::$sut . '/.claude/settings.local.json'));
    $this->assertSame('<?php // Example.', File::read(self::$sut . '/src/Example.php'));
    $this->assertDirectoryDoesNotExist(self::$sut . '/eddy-1.2.3');
    $this->assertDirectoryDoesNotExist(self::$sut . '/.eddy-template');
    $this->assertFileDoesNotExist(self::$sut . '/.eddy-template.tar.gz');
  }

  public function testDownloadTemplateChecksum(): void {
    $archive = self::templateArchive(['install.php' => '<?php // Template installer.']);

    download_template($archive, self::$sut, hash_file('sha256', $archive) ?: '');

    $this->assertSame('<?php // Template installer.', File::read(self::$sut . '/install.php'));
  }

  public function testDownloadTemplateChecksumMismatch(): void {
    $archive = self::templateArchive(['install.php' => '<?php // Template installer.']);
    $sha256 = str_repeat('a', 64);
    File::dump(self::$sut . '/install.php', '<?php // Downloaded installer.');

    try {
      download_template($archive, self::$sut, $sha256);
      $this->fail('An archive that does not match its checksum was extracted.');
    }
    catch (\Exception $exception) {
      $this->assertSame(sprintf('The template from %s does not match its SHA-256 checksum: expected %s, got %s.', $archive, $sha256, hash_file('sha256', $archive)), $exception->getMessage());
    }

    $this->assertSame(['.', '..', 'install.php'], scandir(self::$sut));
    $this->assertSame('<?php // Downloaded installer.', File::read(self::$sut . '/install.php'));
  }

  public function testDownloadTemplateMissing(): void {
    $archive = self::$tmp . '/missing.tar.gz';

    $this->expectException(\Exception::class);
    $this->expectExceptionMessageMatches('/^Unable to download the template from ' . preg_quote($archive, '/') . '\.( Failed to open stream: No such file or directory)?$/');

    download_template($archive, self::$sut);
  }

  public function testDownloadTemplateInvalid(): void {
    $archive = self::$tmp . '/broken.tar.gz';
    File::dump($archive, 'Not an archive.');

    try {
      download_template($archive, self::$sut);
      $this->fail('A file that is not an archive was extracted.');
    }
    catch (\Exception $exception) {
      $this->assertStringStartsWith('Unable to extract the template from ' . $archive . ': ', $exception->getMessage());
    }

    $this->assertDirectoryDoesNotExist(self::$sut . '/.eddy-template');
    $this->assertFileDoesNotExist(self::$sut . '/.eddy-template.tar.gz');
  }

  public function testDownloadTemplateTruncated(): void {
    // Random content doesn't compress, so the cut falls inside the data of the
    // archive and 'tar' writes a file before it fails.
    $archive = self::templateArchive([
      'first.txt' => random_bytes(65536),
      'second.txt' => random_bytes(65536),
    ]);
    File::dump($archive, substr(File::read($archive), 0, 100000));

    try {
      download_template($archive, self::$sut);
      $this->fail('A truncated archive was extracted.');
    }
    catch (\Exception $exception) {
      $this->assertStringStartsWith('Unable to extract the template from ' . $archive . ': ', $exception->getMessage());
    }

    $this->assertSame(['.', '..'], scandir(self::$sut));
  }

  /**
   * @param array<string, string> $src
   * @param array<string, string> $dst
   * @param array<string, string> $expected
   */
  #[DataProvider('dataProviderMoveEntries')]
  public function testMoveEntries(array $src, array $dst, array $expected): void {
    foreach ($src as $path => $content) {
      File::dump(self::$tmp . '/src/' . $path, $content);
    }

    foreach ($dst as $path => $content) {
      File::dump(self::$sut . '/' . $path, $content);
    }

    File::mkdir(self::$tmp . '/src');
    move_entries(self::$tmp . '/src', self::$sut);

    foreach ($expected as $path => $content) {
      $this->assertSame($content, File::read(self::$sut . '/' . $path));
    }

    $this->assertSame(['.', '..'], scandir(self::$tmp . '/src'));
  }

  public static function dataProviderMoveEntries(): \Iterator {
    yield 'nothing to move' => [[], ['a.txt' => 'a'], ['a.txt' => 'a']];
    yield 'new file' => [['a.txt' => 'a'], [], ['a.txt' => 'a']];
    yield 'file replaces a file' => [['a.txt' => 'new'], ['a.txt' => 'old'], ['a.txt' => 'new']];
    yield 'new directory' => [['a/b/c.txt' => 'c'], [], ['a/b/c.txt' => 'c']];
    yield 'directory merges into a directory' => [
      ['a/b.txt' => 'b', 'a/c/d.txt' => 'd'],
      ['a/e.txt' => 'e', 'a/c/f.txt' => 'f', 'a/b.txt' => 'old'],
      ['a/b.txt' => 'b', 'a/c/d.txt' => 'd', 'a/e.txt' => 'e', 'a/c/f.txt' => 'f'],
    ];
    yield 'hidden entries' => [['.claude/settings.json' => '{}'], ['.claude/settings.local.json' => '{"local": true}'], ['.claude/settings.json' => '{}', '.claude/settings.local.json' => '{"local": true}']];
  }

  #[DataProvider('dataProviderRunInstaller')]
  public function testRunInstaller(int $exit_code): void {
    File::dump(self::$sut . '/install.php', self::stubInstaller($exit_code));
    self::envSet('INSTALL_NAME', 'Force Crystal');

    $this->assertSame($exit_code, run_installer(self::$sut, ['--first', 'second']));
    $this->assertSame(['args' => ['--first', 'second'], 'cwd' => self::locationsRealpath(self::$sut), 'name' => 'Force Crystal', 'downloaded' => '1'], self::stubInstallerRun(self::$sut));
    $this->assertFalse(getenv('INSTALL_DOWNLOADED'), 'The variable for the installer of the template is left set.');
  }

  public static function dataProviderRunInstaller(): \Iterator {
    yield 'success' => [0];
    yield 'failure' => [3];
  }

  public function testRunInstallerMissing(): void {
    $this->expectException(\Exception::class);
    $this->expectExceptionMessage(sprintf('The template in %s holds no install.php.', self::$sut));

    run_installer(self::$sut, []);
  }

  #[DataProvider('dataProviderInstallFromArchive')]
  public function testInstallFromArchive(string $installer, bool $expected_removed): void {
    $archive = self::templateArchive(['install.php' => self::stubInstaller()]);
    self::envSet('INSTALL_TEMPLATE_ARCHIVE', $archive);
    $installer_path = self::$sut . '/' . $installer;
    File::dump($installer_path, '<?php // Downloaded installer.');

    $output = $this->capture(fn() => $this->assertSame(0, install_from_archive(self::$sut, $installer_path, ['--first'])));

    self::assertDownloadOutput($output, TRUE);
    $this->assertSame(['--first'], self::stubInstallerRun(self::$sut)['args']);
    $this->assertSame(self::stubInstaller(), File::read(self::$sut . '/install.php'));
    $this->assertSame(!$expected_removed, File::exists($installer_path));
  }

  public static function dataProviderInstallFromArchive(): \Iterator {
    yield 'saved as install.php' => ['install.php', FALSE];
    yield 'saved under another name' => ['installer.php', TRUE];
    yield 'outside the directory' => ['../elsewhere/install.php', FALSE];
  }

  public function testInstallFromArchiveChecksum(): void {
    $archive = self::templateArchive(['install.php' => self::stubInstaller()]);
    self::envSet('INSTALL_TEMPLATE_ARCHIVE', $archive);
    self::envSet('INSTALL_TEMPLATE_ARCHIVE_SHA256', hash_file('sha256', $archive) ?: '');
    File::dump(self::$sut . '/installer.php', '<?php // Downloaded installer.');

    $output = $this->capture(fn() => $this->assertSame(0, install_from_archive(self::$sut, self::$sut . '/installer.php', ['--first'])));

    self::assertDownloadOutput($output, FALSE);
    $this->assertSame(['--first'], self::stubInstallerRun(self::$sut)['args']);
  }

  public function testInstallFromArchiveChecksumMismatch(): void {
    $archive = self::templateArchive(['install.php' => self::stubInstaller()]);
    self::envSet('INSTALL_TEMPLATE_ARCHIVE', $archive);
    self::envSet('INSTALL_TEMPLATE_ARCHIVE_SHA256', str_repeat('a', 64));
    File::dump(self::$sut . '/installer.php', '<?php // Downloaded installer.');

    $output = $this->capture(fn() => $this->assertSame(1, install_from_archive(self::$sut, self::$sut . '/installer.php', [])));

    $message = sprintf('The template from %s does not match its SHA-256 checksum: expected %s, got %s.', $archive, str_repeat('a', 64), hash_file('sha256', $archive));
    $this->assertStringContainsString(self::withoutLayout($message), self::withoutLayout($output));
    $this->assertStringContainsString('Failed.', $output);
    $this->assertSame(['.', '..', 'installer.php'], scandir(self::$sut));
  }

  /**
   * @param array<int, string> $expected_entries
   */
  #[DataProvider('dataProviderInstallFromArchiveFailure')]
  public function testInstallFromArchiveFailure(string $installer, array $expected_entries): void {
    self::envSet('INSTALL_TEMPLATE_ARCHIVE', self::templateArchive([
      'install.php' => self::stubInstaller(3),
      'your_extension.info.yml' => 'name: Your Extension',
      'src/Example.php' => '<?php',
      '.github/workflows/test.yml' => 'name: Test',
      '.claude/settings.json' => '{}',
    ]));
    $installer_path = self::$sut . '/' . $installer;
    File::dump($installer_path, '<?php // Downloaded installer.');
    File::dump(self::$sut . '/SHA256SUMS', 'Checksums.');
    File::dump(self::$sut . '/SHA256SUMS.asc', 'Signature.');
    File::dump(self::$sut . '/.git/HEAD', 'ref: refs/heads/main');
    File::dump(self::$sut . '/.claude/settings.local.json', '{}');

    $this->capture(fn() => $this->assertSame(3, install_from_archive(self::$sut, $installer_path, [])));

    $this->assertSame($expected_entries, array_values(array_diff(scandir(self::$sut) ?: [], ['.', '..'])), 'A failed installation removes the entries the download added.');
    $this->assertSame('<?php // Downloaded installer.', File::read($installer_path), 'A failed installation writes the installer back.');
    $this->assertSame('ref: refs/heads/main', File::read(self::$sut . '/.git/HEAD'));
    $this->assertSame('{}', File::read(self::$sut . '/.claude/settings.local.json'));
  }

  public static function dataProviderInstallFromArchiveFailure(): \Iterator {
    yield 'saved as install.php' => ['install.php', ['.claude', '.git', 'SHA256SUMS', 'SHA256SUMS.asc', 'install.php']];
    yield 'saved under another name' => ['installer.php', ['.claude', '.git', 'SHA256SUMS', 'SHA256SUMS.asc', 'installer.php']];
  }

  public function testInstallFromArchiveFailureOutsideDirectory(): void {
    self::envSet('INSTALL_TEMPLATE_ARCHIVE', self::templateArchive(['install.php' => self::stubInstaller(3), 'your_extension.info.yml' => 'name: Your Extension']));
    $installer_path = self::$tmp . '/elsewhere/install.php';
    File::dump($installer_path, '<?php // Downloaded installer.');

    $this->capture(fn() => $this->assertSame(3, install_from_archive(self::$sut, $installer_path, [])));

    $this->assertSame(['.', '..'], scandir(self::$sut), 'A failed installation leaves the directory empty.');
    $this->assertSame('<?php // Downloaded installer.', File::read($installer_path));
  }

  public function testInstallFromArchiveWithoutInstaller(): void {
    self::envSet('INSTALL_TEMPLATE_ARCHIVE', self::templateArchive(['your_extension.info.yml' => 'name: Your Extension', 'src/Example.php' => '<?php']));
    File::dump(self::$sut . '/installer.php', '<?php // Downloaded installer.');

    try {
      $this->capture(fn(): int => install_from_archive(self::$sut, self::$sut . '/installer.php', []));
      $this->fail('No exception was thrown.');
    }
    catch (\Exception $exception) {
      $this->assertSame(sprintf('The template in %s holds no install.php.', self::$sut), $exception->getMessage());
    }

    $this->assertSame(['.', '..', 'installer.php'], scandir(self::$sut), 'A template without an installer is removed.');
    $this->assertSame('<?php // Downloaded installer.', File::read(self::$sut . '/installer.php'));
  }

  public function testInstallFromArchiveMoveFailure(): void {
    // 'm.txt' is a directory here, so the file of the same name from the
    // template fails to move after 'a.txt' has moved.
    self::envSet('INSTALL_TEMPLATE_ARCHIVE', self::templateArchive(['install.php' => self::stubInstaller(), 'a.txt' => 'a', 'm.txt' => 'm', 'z.txt' => 'z']));
    File::dump(self::$sut . '/installer.php', '<?php // Downloaded installer.');
    File::dump(self::$sut . '/m.txt/kept.txt', 'kept');

    // The entrypoint of 'install.php' turns warnings into exceptions.
    set_error_handler(handle_error(...));

    try {
      $output = $this->capture(fn() => $this->assertSame(1, install_from_archive(self::$sut, self::$sut . '/installer.php', [])));
    }
    finally {
      restore_error_handler();
    }

    $this->assertStringContainsString('Failed.', $output);
    $this->assertSame(['.', '..', 'installer.php', 'm.txt'], scandir(self::$sut), 'A download that fails while moving the template leaves nothing of it.');
    $this->assertSame('kept', File::read(self::$sut . '/m.txt/kept.txt'));
  }

  /**
   * @param array<string, string> $before
   * @param array<string, string> $after
   * @param array<string, string> $expected
   */
  #[DataProvider('dataProviderRestoreDirectory')]
  public function testRestoreDirectory(array $before, array $after, ?string $installer_content, array $expected): void {
    foreach ($before as $path => $content) {
      File::dump(self::$sut . '/' . $path, $content);
    }

    $entries = array_values(array_diff(scandir(self::$sut) ?: [], ['.', '..']));

    foreach ($after as $path => $content) {
      $content === '' ? File::remove(self::$sut . '/' . $path) : File::dump(self::$sut . '/' . $path, $content);
    }

    restore_directory(self::$sut, $entries, self::$sut . '/install.php', $installer_content);

    $actual = [];

    foreach (File::scandir(self::$sut) as $file) {
      $actual[str_replace(DIRECTORY_SEPARATOR, '/', substr($file, strlen(self::$sut) + 1))] = File::read($file);
    }

    ksort($actual);
    ksort($expected);
    $this->assertSame($expected, $actual);
  }

  public static function dataProviderRestoreDirectory(): \Iterator {
    yield 'nothing added' => [['install.php' => 'installer'], [], 'installer', ['install.php' => 'installer']];
    yield 'files and directories added' => [
      ['install.php' => 'installer'],
      ['README.md' => 'readme', 'src/a/b.php' => 'b', '.github/test.yml' => 'test'],
      'installer',
      ['install.php' => 'installer'],
    ];
    yield 'hidden entries kept' => [
      ['install.php' => 'installer', '.git/HEAD' => 'head', '.claude/settings.local.json' => 'local'],
      ['.claude/settings.json' => 'shared', 'README.md' => 'readme'],
      'installer',
      ['install.php' => 'installer', '.git/HEAD' => 'head', '.claude/settings.local.json' => 'local', '.claude/settings.json' => 'shared'],
    ];
    yield 'installer replaced' => [['install.php' => 'installer'], ['install.php' => 'template'], 'installer', ['install.php' => 'installer']];
    yield 'installer removed' => [['install.php' => 'installer'], ['install.php' => ''], 'installer', ['install.php' => 'installer']];
    yield 'installer left as it is' => [['install.php' => 'installer'], ['install.php' => 'template', 'README.md' => 'readme'], NULL, ['install.php' => 'template']];
  }

  #[Group('posix')]
  public function testRestoreDirectorySymlink(): void {
    File::dump(self::$tmp . '/target/a.txt', 'a');
    symlink(self::$tmp . '/target', self::$sut . '/directory_link');
    symlink(self::$tmp . '/target/a.txt', self::$sut . '/file_link');
    symlink(self::$tmp . '/missing', self::$sut . '/dangling_link');

    restore_directory(self::$sut, [], self::$sut . '/install.php', NULL);

    $this->assertSame(['.', '..'], scandir(self::$sut));
    $this->assertSame('a', File::read(self::$tmp . '/target/a.txt'), 'A link is removed without what it points to.');
  }

  /**
   * @param array<int, string> $checksum_files
   */
  #[DataProvider('dataProviderInstallFromArchiveRemovesChecksumFiles')]
  public function testInstallFromArchiveRemovesChecksumFiles(array $checksum_files): void {
    self::envSet('INSTALL_TEMPLATE_ARCHIVE', self::templateArchive(['install.php' => self::stubInstaller()]));
    File::dump(self::$sut . '/install.php', '<?php // Downloaded installer.');

    foreach ($checksum_files as $file) {
      File::dump(self::$sut . '/' . $file, 'Checksums.');
    }

    $this->capture(fn() => $this->assertSame(0, install_from_archive(self::$sut, self::$sut . '/install.php', [])));

    $this->assertFileDoesNotExist(self::$sut . '/SHA256SUMS');
    $this->assertFileDoesNotExist(self::$sut . '/SHA256SUMS.asc');
    $this->assertFileExists(self::$sut . '/install.php');
  }

  public static function dataProviderInstallFromArchiveRemovesChecksumFiles(): \Iterator {
    yield 'both' => [['SHA256SUMS', 'SHA256SUMS.asc']];
    yield 'checksums only' => [['SHA256SUMS']];
    yield 'signature only' => [['SHA256SUMS.asc']];
    yield 'none' => [[]];
  }

  /**
   * Assert the output of an installer that downloaded the template.
   *
   * @param string $output
   *   The output.
   * @param bool $is_unverified
   *   Whether the archive has no known checksum.
   */
  protected static function assertDownloadOutput(string $output, bool $is_unverified): void {
    self::assertSame(1, substr_count($output, 'Eddy - Drupal extension scaffold'));
    self::assertStringContainsString('Downloading Eddy development', $output);
    self::assertStringContainsString('Downloaded from', $output);

    if ($is_unverified) {
      self::assertStringContainsString('No SHA-256 checksum is known for', $output);

      return;
    }

    self::assertStringNotContainsString('No SHA-256 checksum is known for', $output);
  }

  /**
   * Remove the layout from text that the installer output may wrap.
   *
   * The output wraps at the terminal width and breaks a path without spaces
   * anywhere, so the wrap points move with the length of the temp directory.
   *
   * @param string $text
   *   The text.
   *
   * @return string
   *   The text without colors, whitespace and the '|' or '│' gutter.
   */
  protected static function withoutLayout(string $text): string {
    $plain = (string) preg_replace('/\e\[[0-9;]*m/', '', $text);

    return (string) preg_replace('/[\s|│]+/u', '', $plain);
  }

  /**
   * Build a template archive the way GitHub does, in 1 top-level directory.
   *
   * @param array<string, string> $files
   *   The content of each file, keyed by its path in the template.
   *
   * @return string
   *   The path of the archive.
   */
  protected static function templateArchive(array $files): string {
    foreach ($files as $path => $content) {
      File::dump(self::$tmp . '/eddy-1.2.3/' . $path, $content);
    }

    $archive = self::$tmp . '/eddy-1.2.3.tar.gz';
    // GNU tar reads a drive letter in the archive path as a remote host, so
    // the archive is named relative to the directory it is written to.
    (new Process(['tar', '-czf', basename($archive), 'eddy-1.2.3'], self::$tmp))->mustRun();

    return $archive;
  }

  /**
   * Build an installer that records how it ran into 'run.json'.
   *
   * @param int $exit_code
   *   The exit code of the installer.
   *
   * @return string
   *   The PHP code of the installer.
   */
  protected static function stubInstaller(int $exit_code = 0): string {
    return sprintf('<?php file_put_contents("run.json", json_encode(["args" => array_slice($argv, 1), "cwd" => getcwd(), "name" => getenv("INSTALL_NAME"), "downloaded" => getenv("INSTALL_DOWNLOADED")])); exit(%d);', $exit_code);
  }

  /**
   * Read how the installer from 'stubInstaller()' ran.
   *
   * @param string $dir
   *   The directory the installer ran in.
   *
   * @return array<mixed>
   *   The arguments, the working directory and the 'INSTALL_NAME' and
   *   'INSTALL_DOWNLOADED' values, keyed 'args', 'cwd', 'name' and
   *   'downloaded'.
   */
  protected static function stubInstallerRun(string $dir): array {
    $run = json_decode(File::read($dir . '/run.json'), TRUE);
    self::assertIsArray($run);

    return $run;
  }

  /**
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderWorkflowPushBranches')]
  public function testWorkflowPushBranches(string $content, array $expected): void {
    $this->assertSame($expected, workflow_push_branches($content));
  }

  public static function dataProviderWorkflowPushBranches(): \Iterator {
    yield 'block sequence' => ["on:\n  push:\n    branches:\n      - 1.x\n      - '2.x'\n", ['1.x', "'2.x'"]];
    yield 'block sequence at the indentation of its key' => ["on:\n  push:\n    branches:\n    - 1.x\n    tags:\n    - '*'\n", ['1.x']];
    yield 'flow sequence' => ["on:\n  push:\n    branches: [1.x, \"2.x\"]\n", ['1.x', '"2.x"']];
    yield 'empty flow sequence' => ["on:\n  push:\n    branches: []\n", []];
    yield 'tags and paths around the branches' => ["on:\n  push:\n    tags:\n      - '**'\n    branches:\n      - 1.x\n    paths:\n      - src/**\n", ['1.x']];
    yield 'comments' => ["# Build.\non: # Triggers.\n  push:\n    branches:\n      # The release branch.\n      - 1.x # Current.\n", ['1.x']];
    yield 'quoted on key' => ["\"on\":\n  push:\n    branches:\n      - 1.x\n", ['1.x']];
    yield 'windows line endings' => ["on:\r\n  push:\r\n    branches:\r\n      - 1.x\r\n", ['1.x']];
    yield 'pull request branches only' => ["on:\n  pull_request:\n    branches:\n      - 1.x\n", []];
    yield 'push after pull request' => ["on:\n  pull_request:\n    branches:\n      - 2.x\n  push:\n    branches:\n      - 1.x\n", ['1.x']];
    yield 'push without branches' => ["on:\n  push:\n    tags:\n      - '*'\n", []];
    yield 'branches-ignore' => ["on:\n  push:\n    branches-ignore:\n      - 1.x\n", []];
    yield 'push as a list item' => ["on: [push, pull_request]\n", []];
    yield 'branches outside the triggers' => ["on:\n  workflow_dispatch:\njobs:\n  push:\n    branches:\n      - 1.x\n", []];
    yield 'empty' => ['', []];
  }

  /**
   * @param non-empty-array<int, string> $branches
   */
  #[DataProvider('dataProviderSetWorkflowBranches')]
  public function testSetWorkflowBranches(?string $content, array $branches, ?string $expected): void {
    chdir(self::$sut);

    if ($content !== NULL) {
      File::dump('workflow.yml', $content);
    }

    set_workflow_branches('workflow.yml', $branches);

    if ($expected === NULL) {
      $this->assertFileDoesNotExist('workflow.yml');

      return;
    }

    $this->assertSame($expected, File::read('workflow.yml'));
  }

  public static function dataProviderSetWorkflowBranches(): \Iterator {
    yield 'missing file' => [NULL, ['1.x'], NULL];

    yield 'every trigger' => [
      "on:\n  push:\n    branches:\n      - main\n  pull_request:\n    branches:\n      - main\n",
      ['1.x'],
      "on:\n  push:\n    branches:\n      - 1.x\n  pull_request:\n    branches:\n      - 1.x\n",
    ];

    yield 'several branches' => [
      "on:\n  push:\n    branches:\n      - main\n",
      ['1.x', "'2.x'"],
      "on:\n  push:\n    branches:\n      - 1.x\n      - '2.x'\n",
    ];

    yield 'other items' => [
      "on:\n  push:\n    branches:\n      - main\n      - mainline\n    tags:\n      - main-*\n",
      ['1.x'],
      "on:\n  push:\n    branches:\n      - 1.x\n      - mainline\n    tags:\n      - main-*\n",
    ];

    yield 'windows line endings' => [
      "on:\r\n  push:\r\n    branches:\r\n      - main\r\n",
      ['1.x', '2.x'],
      "on:\r\n  push:\r\n    branches:\r\n      - 1.x\r\n      - 2.x\r\n",
    ];
  }

  /**
   * @param array<string, string>|null $committed
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderCommittedWorkflowBranches')]
  public function testCommittedWorkflowBranches(?array $committed, string $directory, array $expected): void {
    if ($committed !== NULL) {
      self::gitInit(self::$sut);
      File::dump(self::$sut . '/README.md', 'Project');

      foreach ($committed as $path => $content) {
        File::dump(self::$sut . '/' . $path, $content);
      }

      self::gitRun(self::$sut, ['add', '--all']);
      self::gitRun(self::$sut, ['commit', '--message', 'Initial commit']);
    }

    // The working tree holds the template's copy, which the function ignores.
    File::dump(self::$sut . '/' . $directory . '/.github/workflows/test.yml', "on:\n  push:\n    branches:\n      - main\n");
    chdir(self::$sut . '/' . $directory);

    $this->assertSame($expected, committed_workflow_branches('.github/workflows/test.yml'));
  }

  public static function dataProviderCommittedWorkflowBranches(): \Iterator {
    $project = "on:\n  push:\n    branches:\n      - 2.x\n";
    $template = "on:\n  push:\n    branches:\n      - main\njobs:\n  test:\n    #;< DRUPAL_11\n    name: test\n    #;> DRUPAL_11\n";

    yield 'no repository' => [NULL, '', []];
    yield 'no committed workflow' => [[], '', []];
    yield 'committed template copy' => [['.github/workflows/test.yml' => $template], '', []];
    yield 'committed project copy' => [['.github/workflows/test.yml' => $project], '', ['2.x']];

    yield 'project in a subdirectory of the repository' => [
      ['.github/workflows/test.yml' => "on:\n  push:\n    branches:\n      - 3.x\n", 'extension/.github/workflows/test.yml' => $project],
      'extension',
      ['2.x'],
    ];
  }

  /**
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderParseBranchList')]
  public function testParseBranchList(string $list, array $expected): void {
    $this->assertSame($expected, parse_branch_list($list));
  }

  public static function dataProviderParseBranchList(): \Iterator {
    yield 'empty' => ['', []];
    yield 'single branch' => ['1.x', ['1.x']];
    yield 'several branches' => ['1.x,2.x', ['1.x', '2.x']];
    yield 'spaces around branches' => [' 1.x , 2.x ', ['1.x', '2.x']];
    yield 'empty items' => [',1.x,,2.x,', ['1.x', '2.x']];
    yield 'only separators' => [' , ', []];
    yield 'quotes kept' => ["'2.x',\"3.x\"", ["'2.x'", '"3.x"']];
    yield 'pattern' => ['releases/**', ['releases/**']];
  }

  #[DataProvider('dataProviderParseBranchListInvalid')]
  public function testParseBranchListInvalid(string $list, string $expected_message): void {
    $this->expectException(\Exception::class);
    $this->expectExceptionMessage($expected_message);
    parse_branch_list($list);
  }

  public static function dataProviderParseBranchListInvalid(): \Iterator {
    yield 'space inside a branch' => ['1.x 2.x', 'Invalid branch: "1.x 2.x". Separate branches with commas.'];
    yield 'tab inside a branch' => ["1.x,2.x\t3.x", "Invalid branch: \"2.x\t3.x\"."];
    yield 'new line inside a branch' => ["1.x\n- 2.x", "Invalid branch: \"1.x\n- 2.x\"."];
    yield 'control character' => ["1.x\x1b", "Invalid branch: \"1.x\x1b\"."];
  }

  /**
   * @param array<string, mixed> $package
   * @param array<string> $tools_remove
   * @param array<string, mixed> $expected
   */
  #[DataProvider('dataProviderRemoveNpm')]
  public function testRemoveNpm(array $package, array $tools_remove, array $expected): void {
    chdir(self::$sut);
    File::dump(self::$sut . '/package.json', json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

    remove_npm($tools_remove);

    $this->assertSame($expected, json_decode(File::read(self::$sut . '/package.json'), TRUE));
  }

  public static function dataProviderRemoveNpm(): \Iterator {
    $package = ['name' => 'test', 'scripts' => ['lint-js' => 'eslint .', 'lint' => 'npm run lint-js', 'test' => 'jest'], 'devDependencies' => ['eslint' => '^8', 'jest' => '^29']];

    yield 'no npm tool' => [$package, ['phpcs'], $package];
    yield 'dependencies left' => [$package, ['eslint'], ['name' => 'test', 'scripts' => ['test' => 'jest'], 'devDependencies' => ['jest' => '^29']]];
    yield 'no dependencies left' => [['name' => 'test', 'scripts' => ['test' => 'jest'], 'devDependencies' => ['eslint' => '^8']], ['eslint'], ['name' => 'test', 'scripts' => ['test' => 'jest']]];
  }

  #[DataProvider('dataProviderRemoveRenovateManager')]
  public function testRemoveRenovateManager(string $manager, ?string $content, ?string $expected): void {
    chdir(self::$sut);

    if ($content !== NULL) {
      File::dump('renovate.json', $content);
    }

    remove_renovate_manager($manager);

    if ($expected === NULL) {
      $this->assertFileDoesNotExist('renovate.json');

      return;
    }

    $this->assertSame($expected, File::read('renovate.json'));
  }

  public static function dataProviderRemoveRenovateManager(): \Iterator {
    $no_npm = '{"extends": ["config:recommended"], "enabledManagers": ["github-actions"], "packageRules": [{"matchManagers": ["github-actions"], "enabled": false}]}';

    yield 'missing file' => ['npm', NULL, NULL];
    yield 'no npm configuration' => ['npm', $no_npm, $no_npm];

    yield 'npm manager, rules and lock file maintenance' => [
      'npm',
      '{"extends": ["config:recommended"], "lockFileMaintenance": {"enabled": true}, "enabledManagers": ["github-actions", "npm"], "packageRules": [{"matchDepNames": ["node", "yarn"], "matchManagers": ["npm"], "enabled": false}, {"matchPackageNames": ["*"], "groupSlug": "all"}]}',
      "{\n    \"extends\": [\"config:recommended\"],\n    \"enabledManagers\": [\"github-actions\"],\n    \"packageRules\": [\n        {\n            \"matchPackageNames\": [\"*\"],\n            \"groupSlug\": \"all\"\n        }\n    ]\n}\n",
    ];

    yield 'rule for npm and another manager' => [
      'npm',
      '{"enabledManagers": ["github-actions", "npm"], "packageRules": [{"matchManagers": ["npm", "github-actions"], "matchUpdateTypes": ["major"], "enabled": false}]}',
      "{\n    \"enabledManagers\": [\"github-actions\"],\n    \"packageRules\": [\n        {\n            \"matchManagers\": [\"github-actions\"],\n            \"matchUpdateTypes\": [\"major\"],\n            \"enabled\": false\n        }\n    ]\n}\n",
    ];

    yield 'rules that name no npm' => [
      'npm',
      '{"enabledManagers": ["npm", "github-actions"], "packageRules": [{"matchManagers": [], "enabled": false}, {"matchDepNames": ["node"], "enabled": false}]}',
      "{\n    \"enabledManagers\": [\"github-actions\"],\n    \"packageRules\": [\n        {\n            \"matchManagers\": [],\n            \"enabled\": false\n        },\n        {\n            \"matchDepNames\": [\"node\"],\n            \"enabled\": false\n        }\n    ]\n}\n",
    ];

    yield 'manager with a lock file left' => [
      'npm',
      '{"lockFileMaintenance": {"enabled": true}, "enabledManagers": ["composer", "npm", "github-actions"]}',
      "{\n    \"lockFileMaintenance\": {\n        \"enabled\": true\n    },\n    \"enabledManagers\": [\"composer\", \"github-actions\"]\n}\n",
    ];

    yield 'every manager enabled' => [
      'npm',
      '{"lockFileMaintenance": {"enabled": true}, "packageRules": [{"matchManagers": ["npm"], "enabled": false}]}',
      "{\n    \"lockFileMaintenance\": {\n        \"enabled\": true\n    },\n    \"packageRules\": []\n}\n",
    ];

    yield 'managers without a lock file left' => [
      'npm',
      '{"lockFileMaintenance": {"enabled": true}, "enabledManagers": ["github-actions", "npm", "devcontainer", "dockerfile", "custom.regex"]}',
      "{\n    \"enabledManagers\": [\"github-actions\", \"devcontainer\", \"dockerfile\", \"custom.regex\"]\n}\n",
    ];

    yield 'custom manager and its entries' => [
      'custom.regex',
      '{"enabledManagers": ["npm", "custom.regex"], "packageRules": [{"matchManagers": ["custom.regex"], "enabled": false}], "customManagers": [{"customType": "regex", "matchStrings": ["x"]}]}',
      "{\n    \"enabledManagers\": [\"npm\"],\n    \"packageRules\": []\n}\n",
    ];

    yield 'custom manager of another type' => [
      'custom.regex',
      '{"enabledManagers": ["custom.regex", "custom.jsonata"], "customManagers": [{"customType": "regex", "matchStrings": ["x"]}, {"customType": "jsonata", "fileFormat": "json"}]}',
      "{\n    \"enabledManagers\": [\"custom.jsonata\"],\n    \"customManagers\": [\n        {\n            \"customType\": \"jsonata\",\n            \"fileFormat\": \"json\"\n        }\n    ]\n}\n",
    ];
  }

  /**
   * A generated project keeps no manager for the template's own image.
   */
  public function testRemoveRenovateEddyManagers(): void {
    chdir(self::$sut);
    File::copy(self::rootDir() . '/renovate.json', self::$sut . '/renovate.json');

    remove_renovate_eddy_managers();

    $config = read_json_file('renovate.json');
    $this->assertIsArray($config);
    $this->assertSame(['github-actions', 'npm', 'devcontainer'], $config['enabledManagers'] ?? NULL);
    $this->assertArrayNotHasKey('customManagers', $config);
    $this->assertArrayHasKey('lockFileMaintenance', $config, 'npm keeps its lock file maintenance.');

    foreach ((array) ($config['packageRules'] ?? []) as $rule) {
      $this->assertIsArray($rule);
      $this->assertNotContains('dockerfile', (array) ($rule['matchManagers'] ?? []), 'A package rule still names a manager of the template image.');
      $this->assertNotContains('custom.regex', (array) ($rule['matchManagers'] ?? []), 'A package rule still names a manager of the template image.');
    }
  }

  /**
   * The template's 'renovate.json' survives a read and an inline-list write.
   *
   * 'remove_renovate_manager()' writes the file this way, so any other layout
   * of the template would reformat the whole file in a project without npm.
   */
  public function testRenovateJsonKeepsLayout(): void {
    $template = self::rootDir() . '/renovate.json';
    $config = read_json_file($template);
    $this->assertIsArray($config);

    write_json_file(self::$sut . '/renovate.json', $config, inline_lists: TRUE);

    $this->assertSame(File::read($template), File::read(self::$sut . '/renovate.json'), 'renovate.json must keep each list of scalars on 1 line and lay out everything else as JSON_PRETTY_PRINT does, so a project without npm gets only the npm lines removed.');
  }

  #[DataProvider('dataProviderSetRenovateAutomerge')]
  public function testSetRenovateAutomerge(bool $automerge, ?string $content, ?string $expected): void {
    chdir(self::$sut);

    if ($content !== NULL) {
      File::dump('renovate.json', $content);
    }

    set_renovate_automerge($automerge);

    if ($expected === NULL) {
      $this->assertFileDoesNotExist('renovate.json');

      return;
    }

    $this->assertSame($expected, File::read('renovate.json'));
  }

  public static function dataProviderSetRenovateAutomerge(): \Iterator {
    // An unchanged value leaves the file as it is, layout included.
    $on = '{"automerge": true, "enabledManagers": ["npm"]}';

    yield 'missing file' => [FALSE, NULL, NULL];
    yield 'on, unchanged' => [TRUE, $on, $on];
    yield 'turned off' => [FALSE, $on, "{\n    \"automerge\": false,\n    \"enabledManagers\": [\"npm\"]\n}\n"];
    yield 'turned on' => [TRUE, '{"automerge": false}', "{\n    \"automerge\": true\n}\n"];
    yield 'added when missing' => [FALSE, '{"enabledManagers": ["npm"]}', "{\n    \"enabledManagers\": [\"npm\"],\n    \"automerge\": false\n}\n"];
  }

  /**
   * Turning automerge off changes only the 'automerge' line of the template.
   */
  public function testSetRenovateAutomergeKeepsTemplateLayout(): void {
    chdir(self::$sut);
    $template = File::read(self::rootDir() . '/renovate.json');
    File::dump('renovate.json', $template);

    set_renovate_automerge(FALSE);

    $this->assertSame(str_replace("\n    \"automerge\": true,\n", "\n    \"automerge\": false,\n", $template), File::read('renovate.json'));
    $this->assertNotSame($template, File::read('renovate.json'), 'The template turns automerge on at the top level.');
  }

  /**
   * @param array<int|string, mixed> $content
   */
  #[DataProvider('dataProviderInlineJsonLists')]
  public function testInlineJsonLists(array $content, string $expected): void {
    $this->assertSame($expected, inline_json_lists((string) json_encode($content, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)));
  }

  public static function dataProviderInlineJsonLists(): \Iterator {
    yield 'list of strings' => [['a' => ['x', 'y']], "{\n    \"a\": [\"x\", \"y\"]\n}"];
    yield 'list of other scalars' => [['a' => [1, -2.5, 1.0e25, TRUE, FALSE, NULL]], "{\n    \"a\": [1, -2.5, 1.0e+25, true, false, null]\n}"];
    yield 'strings with quotes, commas and brackets' => [['a' => ['say "hi"', 'x, y', '[z]', 'back\\slash']], "{\n    \"a\": [\"say \\\"hi\\\"\", \"x, y\", \"[z]\", \"back\\\\slash\"]\n}"];
    yield 'string with a new line' => [['a' => ["x\ny"]], "{\n    \"a\": [\"x\\ny\"]\n}"];
    yield 'empty list' => [['a' => []], "{\n    \"a\": []\n}"];
    yield 'list of objects' => [['a' => [['b' => 1]]], "{\n    \"a\": [\n        {\n            \"b\": 1\n        }\n    ]\n}"];
    yield 'list of scalars and objects' => [['a' => [1, ['b' => 2]]], "{\n    \"a\": [\n        1,\n        {\n            \"b\": 2\n        }\n    ]\n}"];
    yield 'list of lists' => [['a' => [[1, 2], [3]]], "{\n    \"a\": [\n        [1, 2],\n        [3]\n    ]\n}"];
    yield 'lists in objects' => [['a' => ['x'], 'b' => ['c' => ['y', 'z']]], "{\n    \"a\": [\"x\"],\n    \"b\": {\n        \"c\": [\"y\", \"z\"]\n    }\n}"];
    yield 'top-level list' => [['x', 'y'], '["x", "y"]'];
  }

  #[DataProvider('dataProviderParseGithubRepository')]
  public function testParseGithubRepository(string $value, ?string $expected): void {
    $this->assertSame($expected, parse_github_repository($value));
  }

  public static function dataProviderParseGithubRepository(): \Iterator {
    yield 'empty' => ['', NULL];
    yield 'only spaces' => ['  ', NULL];
    yield 'repository' => ['drevops/eddy', 'drevops/eddy'];
    yield 'spaces around the repository' => [' drevops/eddy ', 'drevops/eddy'];
    yield 'mixed case' => ['AlexSkrypnyk/drupal_helpers', 'AlexSkrypnyk/drupal_helpers'];
    yield 'hyphen in the owner' => ['drevops-org/eddy', 'drevops-org/eddy'];
    yield 'dots and hyphens in the name' => ['drevops/eddy.tooling-mirror', 'drevops/eddy.tooling-mirror'];
  }

  #[DataProvider('dataProviderParseGithubRepositoryInvalid')]
  public function testParseGithubRepositoryInvalid(string $value): void {
    $this->expectException(\Exception::class);
    $this->expectExceptionMessage(sprintf('Invalid GitHub repository: "%s". Use the owner/name form, such as drevops/eddy.', trim($value)));
    parse_github_repository($value);
  }

  public static function dataProviderParseGithubRepositoryInvalid(): \Iterator {
    yield 'owner only' => ['drevops'];
    yield 'URL' => ['https://github.com/drevops/eddy'];
    yield 'too many parts' => ['drevops/eddy/main'];
    yield 'owner starting with a hyphen' => ['-drevops/eddy'];
    yield 'space inside' => ['drevops/my eddy'];
    yield 'dot as the name' => ['drevops/.'];
    yield 'double dot as the name' => ['drevops/..'];
    yield 'no owner' => ['/eddy'];
  }

  #[DataProvider('dataProviderGithubRepositoryFromUrl')]
  public function testGithubRepositoryFromUrl(string $url, ?string $expected): void {
    $this->assertSame($expected, github_repository_from_url($url));
  }

  public static function dataProviderGithubRepositoryFromUrl(): \Iterator {
    yield 'SSH' => ['git@github.com:drevops/eddy.git', 'drevops/eddy'];
    yield 'SSH without .git' => ['git@github.com:drevops/eddy', 'drevops/eddy'];
    yield 'SSH URL' => ['ssh://git@github.com/drevops/eddy.git', 'drevops/eddy'];
    yield 'HTTPS' => ['https://github.com/drevops/eddy.git', 'drevops/eddy'];
    yield 'HTTPS without .git' => ['https://github.com/drevops/eddy', 'drevops/eddy'];
    yield 'HTTPS with a trailing slash' => ['https://github.com/drevops/eddy/', 'drevops/eddy'];
    yield 'HTTPS with credentials' => ['https://user:token@github.com/drevops/eddy.git', 'drevops/eddy'];
    yield 'git protocol' => ['git://github.com/drevops/eddy.git', 'drevops/eddy'];
    yield 'mixed case' => ['git@github.com:AlexSkrypnyk/drupal_helpers.git', 'AlexSkrypnyk/drupal_helpers'];
    yield 'surrounding whitespace' => [" git@github.com:drevops/eddy.git\n", 'drevops/eddy'];
    yield 'Drupal.org' => ['git@git.drupal.org:project/eddy.git', NULL];
    yield 'GitLab' => ['https://gitlab.com/drevops/eddy.git', NULL];
    yield 'host that ends with github.com' => ['https://notgithub.com/drevops/eddy.git', NULL];
    yield 'host that starts with github.com' => ['https://github.com.example.com/drevops/eddy.git', NULL];
    yield 'owner only' => ['https://github.com/drevops', NULL];
    yield 'path below the repository' => ['https://github.com/drevops/eddy/tree/main', NULL];
    yield 'empty' => ['', NULL];
  }

  /**
   * @param array<int, array<int, string>> $commands
   */
  #[DataProvider('dataProviderOriginGithubRepository')]
  public function testOriginGithubRepository(array $commands, string $directory, ?string $expected): void {
    foreach ($commands as $command) {
      self::gitRun(self::$sut, $command);
    }

    File::mkdir(self::$sut . '/' . $directory, 0755);
    chdir(self::$sut . '/' . $directory);

    $this->assertSame($expected, origin_github_repository());
  }

  public static function dataProviderOriginGithubRepository(): \Iterator {
    $init = ['init'];
    $origin = static fn(string $url): array => ['remote', 'add', 'origin', $url];

    yield 'no repository' => [[], '', NULL];
    yield 'no origin' => [[$init], '', NULL];
    yield 'GitHub origin' => [[$init, $origin('git@github.com:drevops/eddy.git')], '', 'drevops/eddy'];
    yield 'origin elsewhere' => [[$init, $origin('git@git.drupal.org:project/eddy.git')], '', NULL];
    yield 'other remote only' => [[$init, ['remote', 'add', 'upstream', 'git@github.com:drevops/eddy.git']], '', NULL];
    yield 'directory inside the repository' => [[$init, $origin('git@github.com:drevops/eddy.git')], 'extension', NULL];
  }

  /**
   * @param array<string, string> $files
   * @param array<string, string> $expected
   */
  #[DataProvider('dataProviderProcessExtensionTypeText')]
  public function testProcessExtensionTypeText(string $type, array $files, array $expected): void {
    chdir(self::$sut);

    foreach ($files as $name => $content) {
      File::dump(self::$sut . '/' . $name, $content);
    }

    process_extension_type_text($type);

    foreach ($expected as $name => $content) {
      $this->assertSame($content, File::read(self::$sut . '/' . $name), $name . ' content mismatch.');
    }
  }

  public static function dataProviderProcessExtensionTypeText(): \Iterator {
    $contributing = static fn(string $note, string $dir): string => "a test path starts at the extension's symlink in the assembled site" . $note . ":\n\nmake test-unit web/" . $dir . "/custom/your_extension/tests/src/Unit/MyUnitTest.php\n";
    $agents = static fn(string $dirs): string => '- Extension files are symlinked from root into ' . $dirs . "\n";
    $config = "<file>web/modules/custom/your_extension/rector.php</file>\n<file>web/themes/custom/your_extension/rector.php</file>\n";
    $test_base = static fn(string $setup): string => "abstract class TestBase extends WebDriverTestBase {\n\n  /**\n   * {@inheritdoc}\n   */\n" . $setup . "\n  /**\n   * {@inheritdoc}\n   */\n  protected function setUp(): void {\n  }\n\n}\n";
    $module_setup = "  protected \$defaultTheme = 'stark';\n\n  /**\n   * {@inheritdoc}\n   */\n  protected static \$modules = ['your_extension'];\n";
    $package = static fn(string $js, string $css): string => sprintf("\"lint-js\": \"eslint %s --ext .js\",\n\"lint-css\": \"stylelint --allow-empty-input %s\"\n", $js, $css);
    $jest = static fn(string $dirs): string => sprintf("const dirs = [%s];\n", $dirs);
    $template = [
      'CONTRIBUTING.md' => $contributing(' (`web/themes/custom/` for a theme)', 'modules'),
      'AGENTS.md' => $agents('`build/web/modules/custom/` (module) or `build/web/themes/custom/` (theme)'),
      'phpunit.xml' => $config,
      'TestBase.php' => $test_base($module_setup),
      'package.json' => $package('web/modules/custom web/themes/custom', '\"web/modules/custom/**/*.css\" \"web/themes/custom/**/*.css\"'),
      'jest.config.js' => $jest("'web/modules/custom', 'web/themes/custom'"),
    ];

    yield 'module' => [
      'module',
      $template,
      [
        'CONTRIBUTING.md' => $contributing('', 'modules'),
        'AGENTS.md' => $agents('`build/web/modules/custom/`'),
        'phpunit.xml' => $config,
        'TestBase.php' => $test_base($module_setup),
        'package.json' => $package('web/modules/custom', '\"web/modules/custom/**/*.css\"'),
        'jest.config.js' => $jest("'web/modules/custom'"),
      ],
    ];

    yield 'theme' => [
      'theme',
      $template,
      [
        'CONTRIBUTING.md' => $contributing('', 'themes'),
        'AGENTS.md' => $agents('`build/web/themes/custom/`'),
        'phpunit.xml' => $config,
        'TestBase.php' => $test_base("  protected \$defaultTheme = 'your_extension';\n"),
        'package.json' => $package('web/themes/custom', '\"web/themes/custom/**/*.css\"'),
        'jest.config.js' => $jest("'web/themes/custom'"),
      ],
    ];
  }

  #[DataProvider('dataProviderRemoveDir')]
  public function testRemoveDir(callable $setup, string $dir_name): void {
    $dir = self::$sut . '/' . $dir_name;
    $setup($dir);
    $this->assertDirectoryExists($dir);
    remove_dir($dir);
    $this->assertDirectoryDoesNotExist($dir);
  }

  public static function dataProviderRemoveDir(): \Iterator {
    yield 'empty directory' => [
      function (string $dir): void {
        File::mkdir($dir, 0755);
      },
      'empty_dir',
    ];

    yield 'directory with files' => [
      function (string $dir): void {
        File::dump($dir . '/file1.txt', 'content1');
        File::dump($dir . '/file2.txt', 'content2');
      },
      'dir_with_files',
    ];

    yield 'nested directories' => [
      function (string $dir): void {
        File::dump($dir . '/file.txt', 'content');
        File::dump($dir . '/sub1/file.txt', 'content');
        File::dump($dir . '/sub1/sub2/file.txt', 'content');
      },
      'nested_dir',
    ];
  }

  public function testRemoveDirMissing(): void {
    remove_dir(self::$sut . '/nonexistent');
    $this->addToAssertionCount(1);
  }

  #[Group('posix')]
  public function testRemoveDirLinks(): void {
    File::dump(self::$tmp . '/target/a.txt', 'a');
    File::dump(self::$sut . '/dir/sub/b.txt', 'b');
    symlink(self::$tmp . '/target', self::$sut . '/dir/directory_link');
    symlink(self::$tmp . '/target', self::$sut . '/dir/sub/nested_directory_link');
    symlink(self::$tmp . '/target/a.txt', self::$sut . '/dir/file_link');
    symlink(self::$tmp . '/missing', self::$sut . '/dir/dangling_link');
    symlink(self::$tmp . '/target', self::$sut . '/link');

    remove_dir(self::$sut . '/dir');
    remove_dir(self::$sut . '/link');

    $this->assertSame(['.', '..'], scandir(self::$sut));
    $this->assertSame('a', File::read(self::$tmp . '/target/a.txt'), 'A link is removed without what it points to.');
  }

  /**
   * @param array<string, string> $files
   * @param array<string> $expected_absent
   * @param array<string> $expected_present
   */
  #[DataProvider('dataProviderRemoveFile')]
  public function testRemoveFile(array $files, string $file, array $expected_absent, array $expected_present): void {
    chdir(self::$sut);

    foreach ($files as $name => $content) {
      File::dump(self::$sut . '/' . $name, $content);
    }

    remove_file($file);

    foreach ($expected_absent as $path) {
      $this->assertFileDoesNotExist(self::$sut . '/' . $path);
    }

    foreach ($expected_present as $path) {
      $this->assertFileExists(self::$sut . '/' . $path);
    }
  }

  public static function dataProviderRemoveFile(): \Iterator {
    yield 'file in the root' => [['a.txt' => 'a', 'b.txt' => 'b'], 'a.txt', ['a.txt'], ['b.txt']];
    yield 'empty parents' => [['a/b/c.txt' => 'c', 'd.txt' => 'd'], 'a/b/c.txt', ['a/b/c.txt', 'a/b', 'a'], ['d.txt']];
    yield 'parent with a file' => [['a/b/c.txt' => 'c', 'a/d.txt' => 'd'], 'a/b/c.txt', ['a/b/c.txt', 'a/b'], ['a/d.txt']];
    yield 'parent with a directory' => [['a/b/c.txt' => 'c', 'a/e/f.txt' => 'f'], 'a/b/c.txt', ['a/b/c.txt', 'a/b'], ['a/e/f.txt']];
    yield 'sibling in the directory' => [['a/b/c.txt' => 'c', 'a/b/g.txt' => 'g'], 'a/b/c.txt', ['a/b/c.txt'], ['a/b/g.txt']];
    yield 'missing file' => [['a/d.txt' => 'd'], 'a/b/c.txt', ['a/b'], ['a/d.txt']];
  }

  #[DataProvider('dataProviderHandleError')]
  public function testHandleError(int $error_reporting, int $severity, bool $expected_exception): void {
    $previous = error_reporting($error_reporting);

    try {
      if ($expected_exception) {
        try {
          handle_error($severity, 'The message.', '/path/to/file.php', 12);
          $this->fail('No exception was thrown.');
        }
        catch (\ErrorException $exception) {
          $this->assertSame('The message.', $exception->getMessage());
          $this->assertSame($severity, $exception->getSeverity());
          $this->assertSame('/path/to/file.php', $exception->getFile());
          $this->assertSame(12, $exception->getLine());
        }

        return;
      }

      $this->assertFalse(handle_error($severity, 'The message.', '/path/to/file.php', 12));
    }
    finally {
      error_reporting($previous);
    }
  }

  public static function dataProviderHandleError(): \Iterator {
    yield 'deprecation' => [E_ALL, E_DEPRECATED, FALSE];
    yield 'user deprecation' => [E_ALL, E_USER_DEPRECATED, FALSE];
    yield 'excluded from error reporting' => [E_ALL & ~E_WARNING, E_WARNING, FALSE];
    yield 'warning' => [E_ALL, E_WARNING, TRUE];
    yield 'notice' => [E_ALL, E_NOTICE, TRUE];
    yield 'user warning' => [E_ALL, E_USER_WARNING, TRUE];
    yield 'user notice' => [E_ALL, E_USER_NOTICE, TRUE];
    yield 'recoverable error' => [E_ALL, E_RECOVERABLE_ERROR, TRUE];
  }

  #[DataProvider('dataProviderGetFiles')]
  public function testGetFiles(callable $setup, array $expected_present, array $expected_absent = []): void {
    chdir(self::$sut);
    $setup(self::$sut);
    $files = get_files();
    $basenames = array_map(static fn(string $file): string => str_replace(self::$sut . '/', '', $file), $files);

    foreach ($expected_present as $expected_filename) {
      $this->assertContains($expected_filename, $basenames, 'Expected file not found: ' . $expected_filename);
    }
    foreach ($expected_absent as $not_expected_filename) {
      $this->assertNotContains($not_expected_filename, $basenames, 'Unexpected file found: ' . $not_expected_filename);
    }
  }

  public static function dataProviderGetFiles(): \Iterator {
    yield 'text files included' => [
      function (string $dir): void {
        File::dump($dir . '/file1.txt', 'hello');
        File::dump($dir . '/file2.php', '<?php echo 1;');
      },
      ['file1.txt', 'file2.php'],
    ];

    yield 'binary files excluded' => [
      function (string $dir): void {
        File::dump($dir . '/text.txt', 'hello');
        File::dump($dir . '/binary.bin', "hello\0world");
      },
      ['text.txt'],
      ['binary.bin'],
    ];

    yield 'excluded directories' => [
      function (string $dir): void {
        File::dump($dir . '/root.txt', 'root');
        File::dump($dir . '/.git/config', 'git config');
        File::dump($dir . '/vendor/autoload.php', 'vendor');
        File::dump($dir . '/node_modules/pkg.js', 'pkg');
        File::dump($dir . '/.idea/workspace.xml', 'idea');
        File::dump($dir . '/.chromedriver/chromedriver.log', 'log');
      },
      ['root.txt'],
      ['.git/config', 'vendor/autoload.php', 'node_modules/pkg.js', '.idea/workspace.xml', '.chromedriver/chromedriver.log'],
    ];

    yield 'nested text files included' => [
      function (string $dir): void {
        File::dump($dir . '/src/file.php', 'php');
        File::dump($dir . '/src/Sub/deep.php', 'deep');
      },
      ['src/file.php', 'src/Sub/deep.php'],
    ];

    yield 'eddy directory excluded at the root only' => [
      function (string $dir): void {
        File::dump($dir . '/.eddy/CLAUDE.md', 'maintenance');
        File::dump($dir . '/docs/.eddy/notes.md', 'notes');
      },
      ['docs/.eddy/notes.md'],
      ['.eddy/CLAUDE.md'],
    ];

    yield 'nested excluded directories' => [
      function (string $dir): void {
        File::dump($dir . '/tools/vendor/autoload.php', 'vendor');
        File::dump($dir . '/tools/node_modules/pkg.js', 'pkg');
        File::dump($dir . '/tools/run.php', 'run');
      },
      ['tools/run.php'],
      ['tools/vendor/autoload.php', 'tools/node_modules/pkg.js'],
    ];

    yield 'git-ignored paths excluded' => [
      function (string $dir): void {
        File::dump($dir . '/.gitignore', "/build\n/.env\n*.log\n");
        File::dump($dir . '/build/web/core/modules/system/system.info.yml', 'type: module');
        File::dump($dir . '/.env', 'WEBSERVER_PORT=8000');
        File::dump($dir . '/src/debug.log', 'log');
        File::dump($dir . '/src/file.php', 'php');
      },
      ['.gitignore', 'src/file.php'],
      ['build/web/core/modules/system/system.info.yml', '.env', 'src/debug.log'],
    ];

    yield 'git-ignored paths re-included' => [
      function (string $dir): void {
        File::dump($dir . '/.gitignore', "/logs/*\n!/logs/keep.txt\n/build\n!/build/keep.txt\n");
        File::dump($dir . '/logs/keep.txt', 'keep');
        File::dump($dir . '/logs/drop.txt', 'drop');
        File::dump($dir . '/build/keep.txt', 'keep');
      },
      ['logs/keep.txt'],
      ['logs/drop.txt', 'build/keep.txt'],
    ];

    yield 'claude directory holds only its settings' => [
      function (string $dir): void {
        File::dump($dir . '/.claude/settings.json', '{}');
        File::dump($dir . '/.claude/settings.local.json', '{}');
        File::dump($dir . '/.claude/skills/project-skill/SKILL.md', 'skill');
      },
      ['.claude/settings.json'],
      ['.claude/settings.local.json', '.claude/skills/project-skill/SKILL.md'],
    ];
  }

  /**
   * @param array<string> $files
   * @param array<string> $expected
   */
  #[DataProvider('dataProviderGetMarkerFiles')]
  public function testGetMarkerFiles(array $files, array $expected): void {
    chdir(self::$sut);

    foreach ($files as $file) {
      File::dump(self::$sut . '/' . $file, 'content');
    }

    $actual = array_map(static fn(string $file): string => str_replace(self::$sut . '/', '', $file), get_marker_files());
    sort($actual);

    $this->assertSame($expected, $actual);
  }

  public static function dataProviderGetMarkerFiles(): \Iterator {
    yield 'template files' => [['file.txt', 'src/file.php'], ['file.txt', 'src/file.php']];
    yield 'installer' => [['file.txt', 'install.php'], ['file.txt']];
    yield 'installer below the root' => [['install.php', 'src/install.php'], ['src/install.php']];
  }

  #[DataProvider('dataProviderIsTemplatePath')]
  public function testIsTemplatePath(string $path, bool $is_dir, bool $expected): void {
    $rules = gitignore_rules("/build\n/.env\n");

    $this->assertSame($expected, is_template_path($path, $is_dir, $rules));
  }

  public static function dataProviderIsTemplatePath(): \Iterator {
    yield 'file' => ['src/Service.php', FALSE, TRUE];
    yield 'directory' => ['src', TRUE, TRUE];
    yield 'git directory' => ['.git', TRUE, FALSE];
    yield 'idea directory' => ['.idea', TRUE, FALSE];
    yield 'vendor directory' => ['vendor', TRUE, FALSE];
    yield 'nested vendor directory' => ['.eddy/tests/vendor', TRUE, FALSE];
    yield 'node_modules directory' => ['node_modules', TRUE, FALSE];
    yield 'chromedriver directory' => ['.chromedriver', TRUE, FALSE];
    yield 'eddy directory' => ['.eddy', TRUE, FALSE];
    yield 'eddy directory below the root' => ['docs/.eddy', TRUE, TRUE];
    yield 'file named like the eddy directory' => ['.eddy', FALSE, FALSE];
    yield 'scaffold file' => ['MIGRATION.md', FALSE, FALSE];
    yield 'scaffold file below the root' => ['docs/MIGRATION.md', FALSE, TRUE];
    yield 'scaffold workflow' => ['.github/workflows/eddy-test.yml', FALSE, FALSE];
    yield 'shipped workflow' => ['.github/workflows/test.yml', FALSE, TRUE];
    yield 'file named like an excluded directory' => ['docs/vendor', FALSE, TRUE];
    yield 'claude directory' => ['.claude', TRUE, TRUE];
    yield 'claude settings' => ['.claude/settings.json', FALSE, TRUE];
    yield 'claude local settings' => ['.claude/settings.local.json', FALSE, FALSE];
    yield 'claude skills' => ['.claude/skills', TRUE, FALSE];
    yield 'claude directory below the root' => ['docs/.claude/notes.md', FALSE, TRUE];
    yield 'git-ignored directory' => ['build', TRUE, FALSE];
    yield 'git-ignored file' => ['.env', FALSE, FALSE];
    yield 'name that is git-ignored only at the root' => ['docs/build', TRUE, TRUE];
  }

  public function testScaffoldPathsAreExportIgnored(): void {
    $ignored = [];

    foreach (explode("\n", File::read(self::rootDir() . '/.gitattributes')) as $line) {
      // A pattern without a leading '/' also matches nested paths of the same
      // name, which 'scaffold_paths()' leaves in the template.
      if (preg_match('#^/(\S+)\s+export-ignore$#', $line, $matches) === 1) {
        $ignored[] = $matches[1];
      }
    }

    $expected = scaffold_paths();
    sort($expected);
    sort($ignored);

    $this->assertSame($expected, $ignored, 'The root .gitattributes marks every template-only path export-ignore, anchored at the root, and nothing else, so a release archive holds only what a project keeps.');
  }

  #[DataProvider('dataProviderIsGitignored')]
  public function testIsGitignored(string $gitignore, string $path, bool $is_dir, bool $expected): void {
    $this->assertSame($expected, is_gitignored($path, $is_dir, gitignore_rules($gitignore)));
  }

  public static function dataProviderIsGitignored(): \Iterator {
    yield 'no rules' => ['', 'build', TRUE, FALSE];
    yield 'anchored name' => ['/build', 'build', TRUE, TRUE];
    yield 'anchored name below the root' => ['/build', 'web/build', TRUE, FALSE];
    yield 'name at the root' => ['vendor', 'vendor', TRUE, TRUE];
    yield 'name at any depth' => ['vendor', 'a/b/vendor', TRUE, TRUE];
    yield 'name matches a file' => ['.env', 'a/.env', FALSE, TRUE];
    yield 'directory pattern matches a directory' => ['logs/', 'logs', TRUE, TRUE];
    yield 'directory pattern skips a file' => ['logs/', 'logs', FALSE, FALSE];
    yield 'directory pattern at any depth' => ['logs/', 'a/logs', TRUE, TRUE];
    yield 'slash inside the pattern anchors it' => ['docs/build', 'docs/build', TRUE, TRUE];
    yield 'anchored path below the root' => ['docs/build', 'x/docs/build', TRUE, FALSE];
    yield 'contents of a matched directory are not matched' => ['/build', 'build/file.txt', FALSE, FALSE];
    yield 'wildcard' => ['*.log', 'a/debug.log', FALSE, TRUE];
    yield 'wildcard stays in its segment' => ['/a/*.log', 'a/b/c.log', FALSE, FALSE];
    yield 'wildcard matches a leading dot' => ['*.json', '.eslintrc.json', FALSE, TRUE];
    yield 'question mark' => ['file?.txt', 'file1.txt', FALSE, TRUE];
    yield 'question mark stays in its segment' => ['/a?b', 'a/b', FALSE, FALSE];
    yield 'escaped wildcard' => ['\*.txt', '*.txt', FALSE, TRUE];
    yield 'escaped wildcard is not a wildcard' => ['\*.txt', 'a.txt', FALSE, FALSE];
    yield 'dot is literal' => ['a.txt', 'abtxt', FALSE, FALSE];
    yield 'regular expression characters are literal' => ['a+b(c)|$.txt', 'a+b(c)|$.txt', FALSE, TRUE];
    yield 'hash inside the pattern is literal' => ['a#b', 'a#b', FALSE, TRUE];
    yield 'character class' => ['file[0-9].txt', 'file5.txt', FALSE, TRUE];
    yield 'character class without a match' => ['file[0-9].txt', 'filex.txt', FALSE, FALSE];
    yield 'negated character class' => ['file[!0-9].txt', 'file5.txt', FALSE, FALSE];
    yield 'negated character class with a match' => ['file[!0-9].txt', 'filex.txt', FALSE, TRUE];
    yield 'caret negated character class' => ['file[^0-9].txt', 'filex.txt', FALSE, TRUE];
    yield 'negated character class stays in its segment' => ['/a[!x]b', 'a/b', FALSE, FALSE];
    yield 'closing bracket as the first member' => ['file[]a].txt', 'file].txt', FALSE, TRUE];
    yield 'closing bracket as the first negated member' => ['file[!]a].txt', 'file].txt', FALSE, FALSE];
    yield 'escaped closing bracket in a class' => ['file[a\]].txt', 'file].txt', FALSE, TRUE];
    yield 'literal characters in a class' => ['file[.+].txt', 'file+.txt', FALSE, TRUE];
    yield 'hyphen at the end of a class' => ['file[a-].txt', 'file-.txt', FALSE, TRUE];
    yield 'posix class' => ['file[[:digit:]].txt', 'file7.txt', FALSE, TRUE];
    yield 'posix class without a match' => ['file[[:digit:]].txt', 'filex.txt', FALSE, FALSE];
    yield 'unclosed bracket is literal' => ['file[.txt', 'file[.txt', FALSE, TRUE];
    yield 'leading double asterisk at the root' => ['**/cache', 'cache', TRUE, TRUE];
    yield 'leading double asterisk at any depth' => ['**/cache', 'a/b/cache', TRUE, TRUE];
    yield 'leading double asterisk keeps the rest anchored' => ['**/a/cache', 'x/b/cache', TRUE, FALSE];
    yield 'middle double asterisk without directories' => ['a/**/b', 'a/b', TRUE, TRUE];
    yield 'middle double asterisk with directories' => ['a/**/b', 'a/x/y/b', TRUE, TRUE];
    yield 'trailing double asterisk matches contents' => ['tmp/**', 'tmp/a/file.txt', FALSE, TRUE];
    yield 'trailing double asterisk skips the directory' => ['tmp/**', 'tmp', TRUE, FALSE];
    yield 'other double asterisks match in a segment' => ['foo**bar', 'a/fooxbar', FALSE, TRUE];
    yield 'other double asterisks stay in their segment' => ['/a**b', 'ax/yb', FALSE, FALSE];
    yield 'double asterisk alone' => ['**', 'a/b/c', FALSE, TRUE];
    yield 'negation re-includes' => [".claude/*\n!.claude/settings.json", '.claude/settings.json', FALSE, FALSE];
    yield 'negation keeps the rest ignored' => [".claude/*\n!.claude/settings.json", '.claude/settings.local.json', FALSE, TRUE];
    yield 'last match wins' => ["!build\nbuild", 'build', TRUE, TRUE];
    yield 'comment' => ['#build', '#build', FALSE, FALSE];
    yield 'escaped hash' => ['\#build', '#build', FALSE, TRUE];
    yield 'escaped exclamation mark' => ['\!build', '!build', FALSE, TRUE];
    yield 'trailing spaces' => ['build   ', 'build', TRUE, TRUE];
    yield 'escaped trailing space' => ['build\ ', 'build ', TRUE, TRUE];
    yield 'blank lines and windows line endings' => ["\r\n/build\r\n\r\n", 'build', TRUE, TRUE];
    yield 'lone slash and exclamation mark' => ["/\n!\n", 'build', TRUE, FALSE];
  }

  /**
   * The template's '.gitignore' leaves only template files to the walk.
   */
  #[DataProvider('dataProviderIsGitignoredTemplate')]
  public function testIsGitignoredTemplate(string $path, bool $is_dir, bool $expected): void {
    $rules = gitignore_rules(File::read(self::rootDir() . '/.gitignore'));

    $this->assertSame($expected, is_gitignored($path, $is_dir, $rules));
  }

  public static function dataProviderIsGitignoredTemplate(): \Iterator {
    yield 'build' => ['build', TRUE, TRUE];
    yield 'logs' => ['.logs', TRUE, TRUE];
    yield 'vendor' => ['vendor', TRUE, TRUE];
    yield 'node_modules' => ['node_modules', TRUE, TRUE];
    yield 'env' => ['.env', FALSE, TRUE];
    yield 'chromedriver' => ['.chromedriver', TRUE, TRUE];
    yield 'composer lock' => ['composer.lock', FALSE, TRUE];
    yield 'claude local settings' => ['.claude/settings.local.json', FALSE, TRUE];
    yield 'update skill' => ['.claude/skills/update-consumer-eddy', TRUE, TRUE];
    yield 'project page skill' => ['.claude/skills/convert-drupal-project-page', TRUE, TRUE];
    yield 'claude directory' => ['.claude', TRUE, FALSE];
    yield 'claude settings' => ['.claude/settings.json', FALSE, FALSE];
    yield 'claude skills' => ['.claude/skills', TRUE, FALSE];
    yield 'composer manifest' => ['composer.json', FALSE, FALSE];
    yield 'source directory' => ['src', TRUE, FALSE];
    yield 'nested build directory' => ['tests/build', TRUE, FALSE];
  }

  /**
   * Eddy's skills live in '.eddy/skills'.
   *
   * 'install.php' leaves '.claude/skills' in place, so a skill tracked there
   * ships to every generated project.
   */
  public function testClaudeSkillsTrackNoSkill(): void {
    $this->assertSame('', self::gitRun(self::rootDir(), ['ls-files', '--', '.claude/skills']));
  }

  #[DataProvider('dataProviderReplaceStringContent')]
  public function testReplaceStringContent(array $files, string $needle, string $replacement, array $expected_contents): void {
    chdir(self::$sut);
    foreach ($files as $name => $content) {
      File::dump(self::$sut . '/' . $name, $content);
    }

    replace_string_content($needle, $replacement);

    foreach ($expected_contents as $name => $expected) {
      $this->assertSame($expected, File::read(self::$sut . '/' . $name));
    }
  }

  public static function dataProviderReplaceStringContent(): \Iterator {
    yield 'simple replacement' => [
      ['file.txt' => 'Hello your_extension world'],
      'your_extension',
      'my_module',
      ['file.txt' => 'Hello my_module world'],
    ];

    yield 'multiple occurrences in file' => [
      ['file.txt' => "your_extension line1\nyour_extension line2"],
      'your_extension',
      'my_module',
      ['file.txt' => "my_module line1\nmy_module line2"],
    ];

    yield 'multiple files' => [
      ['a.txt' => 'has your_extension here', 'b.txt' => 'also your_extension here'],
      'your_extension',
      'my_module',
      ['a.txt' => 'has my_module here', 'b.txt' => 'also my_module here'],
    ];

    yield 'no match leaves file unchanged' => [
      ['file.txt' => 'no match here'],
      'your_extension',
      'my_module',
      ['file.txt' => 'no match here'],
    ];
  }

  #[DataProvider('dataProviderRemoveStringContent')]
  public function testRemoveStringContent(string $content, string $token, string $expected): void {
    chdir(self::$sut);
    File::dump(self::$sut . '/file.txt', $content);

    remove_string_content($token);

    $this->assertSame($expected, File::read(self::$sut . '/file.txt'));
  }

  public static function dataProviderRemoveStringContent(): \Iterator {
    yield 'remove line starting with token' => [
      "keep this\n# Remove me\nkeep this too",
      '# Remove me',
      "keep this\nkeep this too",
    ];

    yield 'remove multiple matching lines' => [
      "# Remove\nkeep\n# Remove again",
      '# Remove',
      'keep',
    ];

    yield 'no match leaves content unchanged' => [
      "line1\nline2\nline3",
      'no_match',
      "line1\nline2\nline3",
    ];

    yield 'remove comment instruction line' => [
      "# Uncomment the lines below in your project.\n.ahoy.yml export-ignore\n.circleci export-ignore",
      '# Uncomment the lines below in your project.',
      ".ahoy.yml export-ignore\n.circleci export-ignore",
    ];

    yield 'remove lines between blank lines' => [
      "keep\n\n# Remove me\n# Remove me too\n\nkeep this too\n",
      '# Remove me',
      "keep\n\nkeep this too\n",
    ];

    yield 'remove lines at end of file after a blank line' => [
      "keep\n\n# Remove me\n",
      '# Remove me',
      "keep\n",
    ];
  }

  #[DataProvider('dataProviderRemoveTokensWithContent')]
  public function testRemoveTokensWithContent(string $content, string $token, string $expected, string $file = 'file.txt'): void {
    chdir(self::$sut);
    File::dump(self::$sut . '/' . $file, $content);

    remove_tokens_with_content($token);

    $this->assertSame($expected, File::read(self::$sut . '/' . $file));
  }

  public static function dataProviderRemoveTokensWithContent(): \Iterator {
    yield 'remove single block' => [
      "before\n#;< META\nremove this\n#;> META\nafter",
      'META',
      "before\nafter",
    ];

    yield 'remove multiple blocks' => [
      "before\n#;< META\nblock1\n#;> META\nmiddle\n#;< META\nblock2\n#;> META\nafter",
      'META',
      "before\nmiddle\nafter",
    ];

    yield 'no markers leaves content unchanged' => [
      "line1\nline2\nline3",
      'META',
      "line1\nline2\nline3",
    ];

    yield 'nested content removed' => [
      "keep\n#;< TOKEN\nline1\nline2\nline3\n#;> TOKEN\nkeep",
      'TOKEN',
      "keep\nkeep",
    ];

    yield 'block at start of file' => [
      "#;< META\nremoved\n#;> META\nkept",
      'META',
      'kept',
    ];

    yield 'block at end of file' => [
      "kept\n#;< META\nremoved\n#;> META",
      'META',
      'kept',
    ];

    yield 'block between blank lines' => [
      "before\n\n#;< META\nremoved\n#;> META\n\nafter\n",
      'META',
      "before\n\nafter\n",
    ];

    yield 'adjacent blocks between blank lines' => [
      "before\n\n#;< META\nblock1\n#;> META\n\n#;< META\nblock2\n#;> META\n\nafter\n",
      'META',
      "before\n\nafter\n",
    ];

    yield 'block holding its blank line' => [
      "before\n#;< META\n\nremoved\n#;> META\n\nafter\n",
      'META',
      "before\n\nafter\n",
    ];

    yield 'block between blank lines at start of file' => [
      "#;< META\nremoved\n#;> META\n\nkept\n",
      'META',
      "kept\n",
    ];

    yield 'block between blank lines at end of file' => [
      "kept\n\n#;< META\nremoved\n#;> META\n",
      'META',
      "kept\n",
    ];

    yield 'block of another token kept' => [
      "before\n\n#;< META\nremoved\n#;> META\n#;< OTHER\nkept\n#;> OTHER\n\nafter\n",
      'META',
      "before\n\n#;< OTHER\nkept\n#;> OTHER\n\nafter\n",
    ];

    yield 'installer left as it is' => [
      "before\n#;< META\ncode('#;');\n#;> META\nafter\n",
      'META',
      "before\n#;< META\ncode('#;');\n#;> META\nafter\n",
      'install.php',
    ];

    yield 'installer below the root' => [
      "before\n#;< META\ncode('#;');\n#;> META\nafter\n",
      'META',
      "before\nafter\n",
      'src/install.php',
    ];
  }

  /**
   * @param array<int, string> $lines
   * @param array<int, bool> $removed
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderRemoveLines')]
  public function testRemoveLines(array $lines, array $removed, array $expected): void {
    $this->assertSame($expected, remove_lines($lines, $removed));
  }

  public static function dataProviderRemoveLines(): \Iterator {
    yield 'nothing removed' => [['', 'a', '', '', 'b', ''], [FALSE, FALSE, FALSE, FALSE, FALSE, FALSE], ['', 'a', '', '', 'b', '']];
    yield 'between text' => [['a', 'x', 'b'], [FALSE, TRUE, FALSE], ['a', 'b']];
    yield 'blank line before' => [['a', '', 'x', 'b'], [FALSE, FALSE, TRUE, FALSE], ['a', '', 'b']];
    yield 'blank line after' => [['a', 'x', '', 'b'], [FALSE, TRUE, FALSE, FALSE], ['a', '', 'b']];
    yield 'blank line on each side' => [['a', '', 'x', 'y', '', 'b'], [FALSE, FALSE, TRUE, TRUE, FALSE, FALSE], ['a', '', 'b']];
    yield 'only the doubled blank line goes' => [['a', '', 'x', '', '', 'b'], [FALSE, FALSE, TRUE, FALSE, FALSE, FALSE], ['a', '', '', 'b']];
    yield 'whitespace counts as blank' => [['a', '  ', 'x', "\t", 'b'], [FALSE, FALSE, TRUE, FALSE, FALSE], ['a', '  ', 'b']];
    yield 'separate removals' => [['a', '', 'x', '', 'y', '', 'b'], [FALSE, FALSE, TRUE, FALSE, TRUE, FALSE, FALSE], ['a', '', 'b']];
    yield 'start of content' => [['x', '', 'a'], [TRUE, FALSE, FALSE], ['a']];
    yield 'end of content' => [['a', '', 'x', ''], [FALSE, FALSE, TRUE, FALSE], ['a', '']];
    yield 'everything' => [['x', ''], [TRUE, FALSE], []];
  }

  #[DataProvider('dataProviderUncommentLine')]
  public function testUncommentLine(string $content, string $start_string, string $expected): void {
    $file = self::$sut . '/testfile';
    File::dump($file, $content);

    uncomment_line($file, $start_string);

    $this->assertSame($expected, File::read($file));
  }

  public static function dataProviderUncommentLine(): \Iterator {
    yield 'uncomment matching line' => [
      "# .ahoy.yml export-ignore\nother line",
      '.ahoy.yml',
      ".ahoy.yml export-ignore\nother line",
    ];

    yield 'only uncomments matching line' => [
      "# .ahoy.yml export-ignore\n# .circleci export-ignore\n# .eddy export-ignore",
      '.circleci',
      "# .ahoy.yml export-ignore\n.circleci export-ignore\n# .eddy export-ignore",
    ];

    yield 'no match leaves content unchanged' => [
      "# .ahoy.yml export-ignore\nother line",
      '.missing',
      "# .ahoy.yml export-ignore\nother line",
    ];

    yield 'multiple matching lines' => [
      "# tests line1\n# tests line2\nother",
      'tests',
      "tests line1\ntests line2\nother",
    ];

    yield 'line without hash prefix unchanged' => [
      ".ahoy.yml export-ignore\n# .ahoy.yml other",
      '.ahoy.yml',
      ".ahoy.yml export-ignore\n.ahoy.yml other",
    ];
  }

  public function testUncommentLineMissingFile(): void {
    uncomment_line(self::$sut . '/nonexistent', 'test');
    $this->addToAssertionCount(1);
  }

  #[DataProvider('dataProviderRemoveSpecialComments')]
  public function testRemoveSpecialComments(string $content, string $expected, string $file = 'file.txt'): void {
    chdir(self::$sut);
    File::dump(self::$sut . '/' . $file, $content);

    remove_special_comments();

    $this->assertSame($expected, File::read(self::$sut . '/' . $file));
  }

  public static function dataProviderRemoveSpecialComments(): \Iterator {
    yield 'remove lines with #;' => [
      "normal line\n#; special comment\nanother normal",
      "normal line\nanother normal",
    ];

    yield 'remove multiple special comments' => [
      "#; first\nnormal\n#; second\n#; third",
      'normal',
    ];

    yield 'no special comments unchanged' => [
      "line1\nline2\nline3",
      "line1\nline2\nline3",
    ];

    yield 'remove marker lines' => [
      "before\n#;< META\n#;> META\nafter",
      "before\nafter",
    ];

    yield 'mixed content' => [
      "keep\n#; remove\nkeep too\n  #; also remove\nand keep",
      "keep\nkeep too\nand keep",
    ];

    yield 'marker lines between blank lines' => [
      "before\n\n#;< META\n#;> META\n\nafter\n",
      "before\n\nafter\n",
    ];

    yield 'installer left as it is' => [
      "before\n#;< META\ncode('#;');\n#;> META\nafter\n",
      "before\n#;< META\ncode('#;');\n#;> META\nafter\n",
      'install.php',
    ];

    yield 'installer below the root' => [
      "before\n#;< META\ncode('#;');\n#;> META\nafter\n",
      "before\nafter\n",
      'src/install.php',
    ];
  }

  #[DataProvider('dataProviderNormalizeCspellWords')]
  public function testNormalizeCspellWords(?string $content, ?string $expected): void {
    chdir(self::$sut);

    if ($content !== NULL) {
      File::dump('.cspell-project-words.txt', $content);
    }

    normalize_cspell_words();

    $this->assertSame($expected, File::exists('.cspell-project-words.txt') ? File::read('.cspell-project-words.txt') : NULL);
  }

  public static function dataProviderNormalizeCspellWords(): \Iterator {
    yield 'duplicates in another case collapse' => ["force_crystal\nAhoy\nforce_crystal\nForce_Crystal\nyoyodyne\nahoy\n", "ahoy\nforce_crystal\nyoyodyne\n"];
    yield 'byte order' => ["zizmor\nwebroot2\nwebroot\nweb_root\n", "web_root\nwebroot\nwebroot2\nzizmor\n"];
    yield 'comments and blank lines go' => ["# Project words.\n\nahoy\n  \n#behat\n", "ahoy\n"];
    yield 'surrounding spaces go' => ["  ahoy \r\nbehat\n", "ahoy\nbehat\n"];
    yield 'no trailing new line' => ["behat\nahoy", "ahoy\nbehat\n"];
    yield 'empty file' => ['', ''];
    yield 'no file' => [NULL, NULL];
  }

  /**
   * @param array<int, string>|null $expected
   */
  #[DataProvider('dataProviderRemoveCspellEddyPaths')]
  public function testRemoveCspellEddyPaths(?string $cspell, ?array $expected): void {
    chdir(self::$sut);

    if ($cspell !== NULL) {
      File::dump('.cspell.json', $cspell);
    }

    remove_cspell_eddy_paths();

    if ($expected === NULL) {
      $this->assertSame($cspell, File::exists('.cspell.json') ? File::read('.cspell.json') : NULL, '.cspell.json changed.');

      return;
    }

    $config = json_decode(File::read('.cspell.json'), TRUE);
    $this->assertIsArray($config);
    $this->assertSame($expected, $config['ignorePaths'] ?? NULL);
    $this->assertSame(['**'], $config['files'] ?? NULL);
  }

  public static function dataProviderRemoveCspellEddyPaths(): \Iterator {
    $cspell = static fn(array $paths): string => json_encode(['files' => ['**'], 'ignorePaths' => $paths], JSON_THROW_ON_ERROR);

    yield 'eddy paths go' => [$cspell(['build/', '.eddy/docs/', '.eddy/tests/fixtures/', 'vendor/']), ['build/', 'vendor/']];
    yield 'anchored eddy path goes' => [$cspell(['/.eddy/docs/', 'build/']), ['build/']];
    yield 'eddy directory goes' => [$cspell(['.eddy', '.eddy/', 'build/']), ['build/']];
    yield 'every path goes' => [$cspell(['.eddy/docs/']), []];
    yield 'eddy path inside another directory stays' => [$cspell(['web/.eddy/', 'build/']), NULL];
    yield 'similar name stays' => [$cspell(['.eddyrc', '.eddy-cache/']), NULL];
    yield 'no eddy paths' => [$cspell(['build/']), NULL];
    yield 'no ignore paths' => ['{"files":["**"]}', NULL];
    yield 'no file' => [NULL, NULL];
  }

  /**
   * @param array<string, string> $files
   * @param array<string> $words
   */
  #[DataProvider('dataProviderRemoveUnusedCspellWords')]
  public function testRemoveUnusedCspellWords(?string $content, array $files, array $words, ?string $expected): void {
    chdir(self::$sut);

    if ($content !== NULL) {
      File::dump('.cspell-project-words.txt', $content);
    }

    foreach ($files as $name => $file_content) {
      File::dump($name, $file_content);
    }

    remove_unused_cspell_words($words);

    $this->assertSame($expected ?? $content, File::exists('.cspell-project-words.txt') ? File::read('.cspell-project-words.txt') : NULL);
  }

  public static function dataProviderRemoveUnusedCspellWords(): \Iterator {
    yield 'unused word goes' => ["ahoy\nlullabot\n", ['Makefile' => 'ahoy'], ['lullabot'], "ahoy\n"];
    yield 'word in another case goes' => ["Lullabot\nphpcs\n", ['phpcs.xml' => 'phpcs'], ['lullabot'], "phpcs\n"];
    yield 'word a file uses stays' => ["behat\nlullabot\n", ['README.md' => '# Behat Tools'], ['behat', 'lullabot'], "behat\n"];
    yield 'word inside another word goes' => ["ahoy\nrector\n", ['README.md' => 'ahoy directory'], ['rector'], "ahoy\n"];
    yield 'word not given stays' => ["gnomovision\nlullabot\n", [], ['lullabot'], "gnomovision\n"];
    yield 'every word goes' => ["lullabot\n", [], ['lullabot'], ''];
    yield 'word in the CSpell config stays' => ["lullabot\n", ['.cspell.json' => '{"words":["lullabot"]}'], ['lullabot'], NULL];
    yield 'comment in the word list goes with a removed word' => ["# Words of the project.\nahoy\nlullabot\n", [], ['lullabot'], "ahoy\n"];
    yield 'camel case part of a word stays' => ["chromedriver\n", ['Test.php' => 'class ChromedriverTest {}'], ['chromedriver'], NULL];
    yield 'no words given' => ["lullabot\n", [], [], NULL];
    yield 'empty word list' => ['', [], ['lullabot'], NULL];
    yield 'no file' => [NULL, ['README.md' => 'text'], ['lullabot'], NULL];
  }

  /**
   * @param array<string> $expected
   */
  #[DataProvider('dataProviderCspellTextWords')]
  public function testCspellTextWords(string $text, array $expected): void {
    $words = array_keys(cspell_text_words($text));
    sort($words);

    $this->assertSame($expected, $words);
  }

  public static function dataProviderCspellTextWords(): \Iterator {
    yield 'empty' => ['', []];
    yield 'separators and digits' => ['lullabot/mink-selenium2-driver', ['driver', 'lullabot', 'mink', 'selenium']];
    yield 'case' => ['Behat BEHAT behat', ['behat']];
    yield 'underscores' => ['CI_TWIGCSFIXER_IGNORE_FAILURE', ['ci', 'failure', 'ignore', 'twigcsfixer']];
    yield 'camel case' => ['ChromedriverTest', ['chromedriver', 'chromedrivertest', 'test']];
    yield 'acronym' => ['PHPUnitTest', ['php', 'phpunittest', 'test', 'unit']];
    yield 'word inside a word' => ['directory', ['directory']];
  }

  /**
   * @param array<string> $tools_remove
   * @param array<string> $expected
   */
  #[DataProvider('dataProviderAddDependentTools')]
  public function testAddDependentTools(array $tools_remove, array $expected): void {
    $this->assertSame($expected, add_dependent_tools($tools_remove));
  }

  public static function dataProviderAddDependentTools(): \Iterator {
    yield 'no tool' => [[], []];
    yield 'independent tool' => [['phpcs'], ['phpcs']];
    yield 'FunctionalJavascript' => [['functional_javascript'], ['functional_javascript']];
    yield 'PHPUnit' => [['phpunit'], ['phpunit', 'functional_javascript']];
    yield 'PHPUnit and FunctionalJavascript' => [['functional_javascript', 'phpunit'], ['functional_javascript', 'phpunit']];
  }

  /**
   * @param array<string> $tools_remove
   */
  #[DataProvider('dataProviderRemoveTools')]
  public function testRemoveTools(array $tools_remove, string $expected): void {
    chdir(self::$sut);
    File::dump('file.txt', "start\n#;< DEV_PHPCS\nphpcs\n#;> DEV_PHPCS\nend\n");

    remove_tools($tools_remove);

    $this->assertSame($expected, File::read('file.txt'));
  }

  public static function dataProviderRemoveTools(): \Iterator {
    yield 'unknown tool' => [['unknown'], "start\n#;< DEV_PHPCS\nphpcs\n#;> DEV_PHPCS\nend\n"];
    yield 'unknown and known tools' => [['unknown', 'phpcs'], "start\nend\n"];
  }

  /**
   * @param array<string> $languages
   */
  #[DataProvider('dataProviderQualityToolsNote')]
  public function testQualityToolsNote(array $languages, string $expected): void {
    $this->assertSame($expected, quality_tools_note($languages));
  }

  public static function dataProviderQualityToolsNote(): \Iterator {
    yield 'PHP and JavaScript' => [['PHP', 'JavaScript'], "- The PHP and JavaScript quality tools run from within the `build/` directory\n"];
    yield 'PHP' => [['PHP'], "- The PHP quality tools run from within the `build/` directory\n"];
    yield 'JavaScript' => [['JavaScript'], "- The JavaScript quality tools run from within the `build/` directory\n"];
    yield 'keyed languages' => [[3 => 'PHP', 7 => 'JavaScript'], "- The PHP and JavaScript quality tools run from within the `build/` directory\n"];
    yield 'no language' => [[], ''];
  }

  /**
   * The template 'AGENTS.md' holds the note for both languages once, so the
   * installer finds it to render for the selected tools.
   */
  public function testQualityToolsNoteTemplate(): void {
    $agents = File::read(self::rootDir() . '/AGENTS.md');

    $this->assertSame(1, substr_count($agents, quality_tools_note(['PHP', 'JavaScript'])), 'AGENTS.md does not hold the quality tools note for PHP and JavaScript exactly once.');
  }

  /**
   * @param array<string> $tools_remove
   * @param array<string> $expected
   */
  #[DataProvider('dataProviderToolCspellWords')]
  public function testToolCspellWords(array $tools_remove, array $expected): void {
    $this->assertSame($expected, tool_cspell_words($tools_remove));
  }

  public static function dataProviderToolCspellWords(): \Iterator {
    $functional_javascript = ['chromedriver', 'headful', 'lullabot', 'webdriver'];

    yield 'no tool' => [[], []];
    yield 'tool without words' => [['eslint'], []];
    yield 'unknown tool' => [['unknown'], []];
    yield 'tools with words' => [['rector', 'renovate'], ['palantirnet', 'renovatebot']];
    yield 'FunctionalJavascript' => [['functional_javascript'], $functional_javascript];
    yield 'PHPUnit takes FunctionalJavascript along' => [['phpunit'], ['behat', 'browserkit', 'codecov', 'mikey', 'phpspec', 'vfsstream', ...$functional_javascript]];
  }

  public function testToolSpecsCspellWordsAreTemplateWords(): void {
    $template_words = self::templateCspellWords();

    foreach (tool_specs() as $tool => $spec) {
      foreach ($spec['cspell_words'] ?? [] as $word) {
        $this->assertContains($word, $template_words, sprintf('The CSpell word "%s" of "%s" is not in .cspell-project-words.txt.', $word, $tool));
      }
    }
  }

  /**
   * @param array<string> $types
   * @param array<string> $expected
   */
  #[DataProvider('dataProviderExtensionTypeCspellWords')]
  public function testExtensionTypeCspellWords(array $types, array $expected): void {
    $this->assertSame($expected, extension_type_cspell_words($types));
  }

  public static function dataProviderExtensionTypeCspellWords(): \Iterator {
    yield 'no type' => [[], []];
    yield 'type without words' => [['theme'], []];
    yield 'type with words' => [['module'], ['noscript']];
    yield 'unknown type' => [['profile'], []];
  }

  public function testExtensionTypeSpecsCspellWordsAreTemplateWords(): void {
    $template_words = self::templateCspellWords();

    foreach (extension_type_specs() as $type => $spec) {
      foreach ($spec['cspell_words'] as $word) {
        $this->assertContains($word, $template_words, sprintf('The CSpell word "%s" of the %s type is not in .cspell-project-words.txt.', $word, $type));
      }
    }
  }

  public function testCspellConfigReadsProjectWords(): void {
    $config = json_decode(File::read(self::rootDir() . '/.cspell.json'), TRUE);
    $this->assertIsArray($config);

    $definitions = $config['dictionaryDefinitions'] ?? NULL;
    $dictionaries = $config['dictionaries'] ?? NULL;
    $this->assertIsArray($definitions);
    $this->assertIsArray($dictionaries);

    $this->assertArrayNotHasKey('words', $config, 'The project words belong in .cspell-project-words.txt.');
    $this->assertContains(['name' => 'project-words', 'path' => './.cspell-project-words.txt', 'addWords' => TRUE], $definitions);
    $this->assertContains('project-words', $dictionaries);
  }

  public function testCspellProjectWordsAreNormalized(): void {
    $content = File::read(self::rootDir() . '/.cspell-project-words.txt');
    $words = explode("\n", rtrim($content, "\n"));
    $normalized = array_values(array_unique(array_map(strtolower(...), $words)));
    sort($normalized, SORT_STRING);

    $this->assertNotContains('', $words, 'The word list holds a blank line.');
    $this->assertSame($normalized, $words, 'The word list is not lowercase, unique and in byte order.');
    $this->assertStringEndsWith("\n", $content);
  }

  /**
   * Read the words of the template's '.cspell-project-words.txt'.
   *
   * @return list<string>
   *   The words.
   */
  protected static function templateCspellWords(): array {
    return explode("\n", rtrim(File::read(self::rootDir() . '/.cspell-project-words.txt'), "\n"));
  }

  /**
   * @param array<string> $drupal_versions
   * @param array<string> $command_wrapper
   */
  #[DataProvider('dataProviderProcessValidation')]
  public function testProcessValidation(string $name, string $machine_name, string $type, array $drupal_versions, array $command_wrapper, string $expected_message): void {
    $this->expectException(\Exception::class);
    $this->expectExceptionMessage($expected_message);
    process($name, $machine_name, $type, $drupal_versions, $command_wrapper, [], FALSE, FALSE);
  }

  public static function dataProviderProcessValidation(): \Iterator {
    yield 'empty name' => ['', 'machine', 'module', ['10', '11'], ['ahoy'], 'Name is required.'];
    yield 'empty machine name' => ['Name', '', 'module', ['10', '11'], ['ahoy'], 'Machine name is required.'];
    yield 'machine name with hyphen' => ['Name', 'my-name', 'module', ['10', '11'], ['ahoy'], 'Machine name must start with a lowercase letter'];
    yield 'machine name with uppercase' => ['Name', 'MyName', 'module', ['10', '11'], ['ahoy'], 'Machine name must start with a lowercase letter'];
    yield 'machine name starting with digit' => ['Name', '1name', 'module', ['10', '11'], ['ahoy'], 'Machine name must start with a lowercase letter'];
    yield 'machine name with special char' => ['Name', 'name!', 'module', ['10', '11'], ['ahoy'], 'Machine name must start with a lowercase letter'];
    yield 'empty type' => ['Name', 'machine', '', ['10', '11'], ['ahoy'], 'Type is required.'];
    yield 'unsupported type' => ['Name', 'machine', 'profile', ['10', '11'], ['ahoy'], 'Unsupported extension type: profile.'];
    yield 'empty drupal versions' => ['Name', 'machine', 'module', [], ['ahoy'], 'At least one Drupal version is required.'];
    yield 'unsupported drupal version' => ['Name', 'machine', 'module', ['11', '9'], ['ahoy'], 'Unsupported Drupal version: 9.'];
    yield 'unsupported drupal versions' => ['Name', 'machine', 'module', ['9', '13'], ['ahoy'], 'Unsupported Drupal version: 9, 13.'];
  }

  /**
   * Build text that names command wrappers the way 'AGENTS.md' does.
   *
   * @param string $binaries
   *   The wrapper binaries.
   * @param string $build
   *   The build commands.
   * @param string $lint
   *   The lint commands.
   * @param string $test
   *   The test commands.
   * @param string $tooling
   *   The clause that names what runs the tooling installer.
   *
   * @return string
   *   The text.
   */
  protected static function wrapperText(string $binaries, string $build, string $lint, string $test, string $tooling): string {
    return 'When ' . $binaries . " exposes a command.\n1. Build: " . $build . "\n3. Lint: " . $lint . "\n4. Test: " . $test . "\n" . $tooling . " before the tooling commands.\n";
  }

  /**
   * Render PHP versions as a range the way 'AGENTS.md' does.
   *
   * @param array<int, string> $versions
   *   The PHP versions, in ascending order.
   *
   * @return string
   *   The range, such as '8.3-8.5', the version alone when there is 1, or an
   *   empty string when there are none.
   */
  protected static function phpVersionRange(array $versions): string {
    $versions = array_values($versions);

    if ($versions === []) {
      return '';
    }

    $lowest = $versions[0];
    $highest = $versions[count($versions) - 1];

    return $lowest === $highest ? $lowest : $lowest . '-' . $highest;
  }

}
