<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Installer\Config\ClaudeSettings;
use DrevOps\Eddy\Installer\Config\RenovateConfig;
use DrevOps\Eddy\Installer\Github\GithubPrompts;
use DrevOps\Eddy\Installer\Github\RepositoryName;
use DrevOps\Eddy\Installer\InstallSettings;
use DrevOps\Eddy\Installer\Installation;
use DrevOps\Eddy\Installer\Installer;
use DrevOps\Eddy\Installer\Options\CommandWrappers;
use DrevOps\Eddy\Installer\Options\DrupalVersions;
use DrevOps\Eddy\Installer\Options\ExtensionTypes;
use DrevOps\Eddy\Installer\Options\MachineName;
use DrevOps\Eddy\Installer\Options\ReleaseAge;
use DrevOps\Eddy\Installer\Options\SecurityEmail;
use DrevOps\Eddy\Installer\Options\Tools;
use DrevOps\Eddy\Installer\Step\CleanupStep;
use DrevOps\Eddy\Installer\Step\CommandWrapperStep;
use DrevOps\Eddy\Installer\Step\DrupalVersionsStep;
use DrevOps\Eddy\Installer\Step\ExtensionStep;
use DrevOps\Eddy\Installer\Step\ToolsStep;
use DrevOps\Eddy\Installer\Template\Downloader;
use DrevOps\Eddy\Installer\Template\Files;
use DrevOps\Eddy\Installer\Template\Release;
use DrevOps\Eddy\Installer\Utils\ErrorHandler;
use DrevOps\Eddy\Installer\Utils\Filesystem;
use DrevOps\Eddy\Installer\Utils\Git;
use DrevOps\Eddy\Installer\Utils\Gitignore;
use DrevOps\Eddy\Installer\Utils\Json;
use DrevOps\Eddy\Installer\Utils\Strings;
use DrevOps\Eddy\Installer\Workflow\BranchFilter;
use DrevOps\Eddy\Installer\Workflow\WorkflowBranches;
use DrevOps\Eddy\Installer\Workflow\WorkflowReader;
use DrevOps\Eddy\Installer\Tests\Traits\CiJobsTrait;
use DrevOps\Eddy\Installer\Tests\Traits\GitTrait;
use DrevOps\Eddy\Installer\Tests\Traits\InstallerHelpTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;

final class InstallHelpersTest extends UnitTestCase {

  use CiJobsTrait;
  use GitTrait;
  use InstallerHelpTrait;

  #[DataProvider('dataProviderConvertString')]
  public function testConvertString(string $input, string $type, string $expected): void {
    $this->assertSame($expected, Strings::convert($input, $type));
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
    Strings::convert('test', 'dummy_type');
  }

  #[DataProvider('dataProviderIsBinaryFile')]
  public function testIsBinaryFile(string $content, bool $expected): void {
    $file = self::$sut . '/test_file';
    File::dump($file, $content);
    $this->assertSame($expected, Filesystem::isBinary($file));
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
    // The only caller, 'Files::all()', passes files it has just found, so the
    // defensive 'fopen() === FALSE' branch is unreachable from production
    // code. 'fopen()' is allowed to warn, so the handler discards 'E_WARNING'
    // to keep PHPUnit's 'failOnWarning' from aborting the test.
    set_error_handler(static fn(): bool => TRUE, E_WARNING);
    try {
      $this->assertTrue(Filesystem::isBinary(self::$sut . '/nonexistent_file'));
    }
    finally {
      restore_error_handler();
    }
  }

  #[DataProvider('dataProviderPrintHelp')]
  public function testPrintHelp(string $needle): void {
    $output = $this->capture(fn() => Installer::printHelp());

    $this->assertStringContainsString($needle, $output);
  }

  public static function dataProviderPrintHelp(): \Iterator {
    yield 'Eddy - project installation.' => ['Eddy - project installation.'];
    yield 'Usage:' => ['Usage:'];
    yield 'install.php' => ['install.php'];
    yield '--help' => ['--help'];
    yield '--version' => ['--version'];
    yield 'empty directory' => ['downloads its own version of the template first'];
    yield 'defaults without a terminal' => ['Without a terminal, such as in CI, each prompt without its variable takes'];
    yield 'INSTALL_NAME' => ['INSTALL_NAME'];
    yield 'INSTALL_MACHINE_NAME' => ['INSTALL_MACHINE_NAME'];
    yield 'INSTALL_TYPE' => ['INSTALL_TYPE'];
    yield 'INSTALL_DRUPAL_VERSION' => ['INSTALL_DRUPAL_VERSION'];
    yield 'INSTALL_COMMAND_WRAPPER' => ['INSTALL_COMMAND_WRAPPER'];
    yield 'INSTALL_TOOLS' => ['INSTALL_TOOLS'];
    yield 'INSTALL_RENOVATE_AUTOMERGE' => ['INSTALL_RENOVATE_AUTOMERGE'];
    yield 'INSTALL_RENOVATE_MINIMUM_RELEASE_AGE' => ['INSTALL_RENOVATE_MINIMUM_RELEASE_AGE'];
    yield 'INSTALL_EXAMPLES' => ['INSTALL_EXAMPLES'];
    yield 'INSTALL_DEVCONTAINER' => ['INSTALL_DEVCONTAINER'];
    yield 'INSTALL_AGENTS' => ['INSTALL_AGENTS'];
    yield 'INSTALL_SECURITY_EMAIL' => ['INSTALL_SECURITY_EMAIL'];
    yield 'INSTALL_REMOVE_SELF' => ['INSTALL_REMOVE_SELF'];
    yield 'INSTALL_PROCEED' => ['INSTALL_PROCEED'];
    yield 'INSTALL_BRANCHES' => ['INSTALL_BRANCHES'];
    yield 'INSTALL_DEFAULT_BRANCH' => ['INSTALL_DEFAULT_BRANCH'];
    yield 'INSTALL_GITHUB_REPOSITORY' => ['INSTALL_GITHUB_REPOSITORY'];
    yield 'github command' => ['install.php github'];
    yield 'EDDY_GITHUB_TOKEN' => ['EDDY_GITHUB_TOKEN'];
    yield 'INSTALL_GITHUB' => ['INSTALL_GITHUB '];
    yield 'INSTALL_GITHUB_CREATE' => ['INSTALL_GITHUB_CREATE'];
    yield 'INSTALL_GITHUB_VISIBILITY' => ['INSTALL_GITHUB_VISIBILITY'];
    yield 'INSTALL_GITHUB_SETTINGS' => ['INSTALL_GITHUB_SETTINGS'];
    yield 'INSTALL_GITHUB_LABELS_PRUNE' => ['INSTALL_GITHUB_LABELS_PRUNE'];
    yield 'INSTALL_GITHUB_API_URL' => ['INSTALL_GITHUB_API_URL'];
    yield 'INSTALL_GITHUB_URL' => ['INSTALL_GITHUB_URL'];
    yield 'INSTALL_TEMPLATE_ARCHIVE' => ['INSTALL_TEMPLATE_ARCHIVE'];
    yield 'INSTALL_TEMPLATE_ARCHIVE_SHA256' => ['INSTALL_TEMPLATE_ARCHIVE_SHA256'];
  }

  public function testPrintHelpListsEveryVariable(): void {
    $source = '';

    foreach (File::scandir(self::installerDir() . '/src') as $file) {
      $source .= File::read($file);
    }

    // Prompty reads the answer to each step from the variable named by the
    // prefix and the step key in upper case.
    preg_match_all("/^ +->(?:text|select|multiselect|confirm)\(\s*'(\w+)'/m", $source, $prompts);
    preg_match_all("/getenv\('(INSTALL_\w+)'\)/", $source, $direct);
    $this->assertNotSame([], $prompts[1], 'The installer declares no prompts.');

    $read = array_unique([...array_map(static fn(string $key): string => 'INSTALL_' . strtoupper($key), $prompts[1]), ...$direct[1]]);
    $listed = self::installerHelpVariables($this->capture(fn() => Installer::printHelp()));
    sort($read);
    sort($listed);

    $this->assertSame($read, $listed, 'The help must list every variable that the installer reads, and no other.');
  }

  /**
   * @param array<int|string, string> $options
   */
  #[DataProvider('dataProviderPrintHelpListsEveryOption')]
  public function testPrintHelpListsEveryOption(string $variable, array $options): void {
    $listed = self::installerHelpOptions($this->capture(fn() => Installer::printHelp()), $variable);

    $this->assertSame(array_map(strval(...), array_keys($options)), $listed);
  }

  public static function dataProviderPrintHelpListsEveryOption(): \Iterator {
    yield 'Drupal majors' => ['INSTALL_DRUPAL_VERSION', DrupalVersions::options()];
    yield 'tools' => ['INSTALL_TOOLS', Tools::options()];
    yield 'GitHub settings' => ['INSTALL_GITHUB_SETTINGS', GithubPrompts::options()];
  }

  #[DataProvider('dataProviderPrintHelpUsage')]
  public function testPrintHelpUsage(?string $script, string $expected): void {
    $output = $this->capture(fn() => $script === NULL ? Installer::printHelp() : Installer::printHelp($script));

    $this->assertStringContainsString("Usage:\n  php " . $expected . "\n", $output);
  }

  public static function dataProviderPrintHelpUsage(): \Iterator {
    yield 'default name' => [NULL, 'install.php'];
    yield 'downloaded installer' => ['install.php', 'install.php'];
    yield 'installer under another name' => ['eddy.php', 'eddy.php'];
  }

  public function testMainHelpUsage(): void {
    $output = $this->capture(fn(): int => (new Installer())->run(['eddy.php', '--help']));

    $this->assertStringContainsString("Usage:\n  php eddy.php\n", $output);
  }

  public function testMainVersion(): void {
    $output = $this->capture(fn(): int => (new Installer())->run(['install.php', '--version']));

    // Code that runs from 'src/' keeps the placeholder that Box replaces.
    $this->assertSame('development' . "\n", $output);
  }

  public function testMainDownloadsIntoEmptyDirectory(): void {
    $archive = self::$tmp . '/missing.tar.gz';
    self::envSet('INSTALL_TEMPLATE_ARCHIVE', $archive);
    File::mkdir(self::$sut . '/.git');
    chdir(self::$sut);

    $output = $this->capture(fn() => $this->assertSame(1, (new Installer())->run(['install.php'])));

    $this->assertStringContainsString('Downloading Eddy development', $output);
    $this->assertStringContainsString(self::withoutLayout('Unable to download the template from ' . $archive), self::withoutLayout($output));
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
    $this->expectExceptionMessage(sprintf('The current directory holds no copy of the template and is not empty: %s. Run the installer from the root of a copy of the template, from the root of an Eddy project to update it, or in an empty directory to download the template there.', $expected));

    (new Installer())->run(['install.php']);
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
    $default = DrupalVersions::defaults();

    $checked = [];
    foreach (array_keys(DrupalVersions::options()) as $key) {
      $checked[(string) $key] = in_array((string) $key, $default, TRUE);
    }

    $this->assertSame(['11' => FALSE, '12' => TRUE], $checked);
  }

  /**
   * @param array<int, string> $expected_unchecked
   *   The tools that start unchecked.
   */
  #[DataProvider('dataProviderToolDefault')]
  public function testToolDefault(string $type, array $expected_unchecked): void {
    $expected = array_values(array_diff(array_keys(Tools::options()), $expected_unchecked));

    $this->assertSame($expected, Tools::defaults($type));
  }

  public static function dataProviderToolDefault(): \Iterator {
    yield 'theme checks every tool' => ['theme', []];
    yield 'module leaves TwigStan and SDC Devel unchecked' => ['module', ['twigstan', 'sdc_devel']];
  }

  /**
   * Each selectable option of a prompt has a hint, and each hint an option.
   *
   * @param array<string, string> $options
   *   The options, keyed by value.
   * @param array<string, string> $hints
   *   The hints, keyed by value.
   */
  #[DataProvider('dataProviderOptionHints')]
  public function testOptionHints(array $options, array $hints): void {
    $this->assertSame(array_keys($options), array_keys($hints));

    foreach ($hints as $key => $hint) {
      $this->assertNotSame('', trim($hint), sprintf('The hint for "%s" is empty.', $key));
    }
  }

  public static function dataProviderOptionHints(): \Iterator {
    yield 'extension types' => [ExtensionTypes::options(), ExtensionTypes::hints()];
    yield 'command wrappers' => [CommandWrappers::options(), CommandWrappers::hints()];
    yield 'tools' => [Tools::options(), Tools::hints()];
  }

  /**
   * @param array<int|string> $majors
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderSortDrupalMajors')]
  public function testSortDrupalMajors(array $majors, array $expected): void {
    $this->assertSame($expected, DrupalVersions::sort($majors));
  }

  public static function dataProviderSortDrupalMajors(): \Iterator {
    yield 'none' => [[], []];
    yield 'sorted' => [['11', '12'], ['11', '12']];
    yield 'numeric order' => [['12', '9', '10'], ['9', '10', '12']];
    yield 'duplicates' => [['12', '11', '12'], ['11', '12']];
    yield 'integers' => [[12, 11], ['11', '12']];
  }

  /**
   * @param array<string> $versions
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderSortPhpVersions')]
  public function testSortPhpVersions(array $versions, array $expected): void {
    $this->assertSame($expected, DrupalVersions::sortPhpVersions($versions));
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
    $this->assertSame($expected, DrupalVersions::coreVersionRequirement($majors));
  }

  public static function dataProviderCoreVersionRequirement(): \Iterator {
    yield '1 major' => [['11'], 'core_version_requirement: ^11.4'];
    yield '2 majors' => [['11', '12'], 'core_version_requirement: ^11.4 || ^12'];
    yield 'unordered' => [['12', '11'], 'core_version_requirement: ^11.4 || ^12'];
    yield 'integers' => [[12, 11], 'core_version_requirement: ^11.4 || ^12'];
    yield 'a major without a constraint' => [['11', '13'], 'core_version_requirement: ^11.4 || ^13'];
  }

  /**
   * Every supported major has a constraint that allows only that major, and
   * the template's 'core_version_requirement' holds every constraint.
   */
  public function testDrupalVersionConstraints(): void {
    $constraints = DrupalVersions::constraints();

    $this->assertSame(array_keys(DrupalVersions::options()), array_keys($constraints), 'The constraints do not list every supported major.');

    foreach ($constraints as $major => $constraint) {
      $this->assertMatchesRegularExpression('/^\^' . $major . '(\.\d+)?$/', $constraint, sprintf('The constraint of Drupal %s does not start at a release of that major.', $major));
    }

    $this->assertStringContainsString("\n" . DrupalVersions::coreVersionRequirement(array_keys($constraints)) . "\n", File::read(self::rootDir() . '/your_extension.info.yml'), 'your_extension.info.yml does not hold the constraint of every supported major.');
  }

  /**
   * @param array<int|string> $majors
   */
  #[DataProvider('dataProviderPhpBadges')]
  public function testPhpBadges(array $majors, string $expected): void {
    $this->assertSame($expected, DrupalVersions::phpBadges($majors));
  }

  public static function dataProviderPhpBadges(): \Iterator {
    $php83 = '![PHP 8.3](https://img.shields.io/badge/PHP-8.3-777BB4.svg)';
    $php84 = '![PHP 8.4](https://img.shields.io/badge/PHP-8.4-777BB4.svg)';
    $php85 = '![PHP 8.5](https://img.shields.io/badge/PHP-8.5-777BB4.svg)';

    yield 'no major' => [[], ''];
    yield 'Drupal 11' => [['11'], implode("\n", [$php83, $php84, $php85])];
    yield 'Drupal 12' => [['12'], $php85];
    yield 'every major' => [['11', '12'], implode("\n", [$php83, $php84, $php85])];
    yield 'unordered' => [['12', '11'], implode("\n", [$php83, $php84, $php85])];
    yield 'integers' => [[12, 11], implode("\n", [$php83, $php84, $php85])];
    yield 'unknown major' => [['10', '12'], $php85];
    yield 'only an unknown major' => [['10'], ''];
  }

  /**
   * The template README holds the PHP badges of every supported major, so the
   * installer finds them to render for the selected majors.
   */
  public function testPhpBadgesTemplate(): void {
    $readme = File::read(self::rootDir() . '/README.dist.md');
    $badges = DrupalVersions::phpBadges(array_keys(DrupalVersions::options()));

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

    DrupalVersionsStep::processText($majors);

    foreach ($expected as $name => $content) {
      $this->assertSame($content, File::read(self::$sut . '/' . $name), $name . ' content mismatch.');
    }
  }

  public static function dataProviderProcessDrupalVersionText(): \Iterator {
    $info = static fn(string $constraint): string => "name: Test\ncore_version_requirement: " . $constraint . "\n";
    $readme = static fn(string ...$versions): string => "<div>\n" . implode('', array_map(static fn(string $version): string => '![PHP ' . $version . '](https://img.shields.io/badge/PHP-' . $version . "-777BB4.svg)\n", $versions)) . "</div>\n";
    $template = [
      'test.info.yml' => $info('^11.4 || ^12'),
      'README.md' => $readme('8.3', '8.4', '8.5'),
    ];

    yield 'every major' => [['11', '12'], $template, $template];
    yield 'only the oldest major' => [['11'], $template, ['test.info.yml' => $info('^11.4'), 'README.md' => $readme('8.3', '8.4', '8.5')]];
    yield 'only a major without the older PHP versions' => [['12'], $template, ['test.info.yml' => $info('^12'), 'README.md' => $readme('8.5')]];
    yield 'unordered selection' => [['12', '11'], $template, $template];

    yield 'text for other majors stays' => [
      ['11'],
      ['test.info.yml' => $info('^10 || ^11'), 'README.md' => $readme('8.3', '8.4')],
      ['test.info.yml' => $info('^10 || ^11'), 'README.md' => $readme('8.3', '8.4')],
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

    DrupalVersionsStep::removeVersions($majors);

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
    $template = ['test.yml' => $workflow('11', '12')];

    yield 'no major' => [[], $template, $template];
    yield 'a major' => [['11'], $template, ['test.yml' => $workflow('12')]];
    yield 'every major' => [['11', '12'], $template, ['test.yml' => $workflow()]];
    yield 'a major without blocks' => [['10'], $template, $template];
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

    ExtensionStep::removeTypes($types);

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
   * The PHP versions of every supported major span the PHP versions of its CI
   * test jobs, 'AGENTS.md' states the same range, and the prerequisites of
   * 'CONTRIBUTING.dist.md' name its lowest version.
   */
  public function testDrupalVersionPhpVersions(): void {
    $php_versions = DrupalVersions::phpVersions();

    $this->assertSame(array_keys(DrupalVersions::options()), array_keys($php_versions), 'The PHP versions do not list every supported major.');

    $tested = [];

    foreach (self::ciJobs(['test']) as $job) {
      $tested[(int) $job['drupal']][] = $job['php'];
    }

    $agents = File::read(self::rootDir() . '/AGENTS.md');
    $contributing = File::read(self::rootDir() . '/CONTRIBUTING.dist.md');

    foreach ($php_versions as $major => $versions) {
      $tested_versions = DrupalVersions::sortPhpVersions($tested[$major] ?? []);

      $this->assertSame(DrupalVersions::sortPhpVersions($versions), $versions, sprintf('The PHP versions of Drupal %s are not unique and in ascending order.', $major));
      $this->assertSame([], array_diff($tested_versions, $versions), sprintf('test.yml tests Drupal %s on a PHP version it does not list.', $major));
      $this->assertSame(self::phpVersionRange($tested_versions), self::phpVersionRange($versions), sprintf('The PHP versions of Drupal %s do not span the PHP versions of its test jobs.', $major));
      $this->assertStringContainsString("\n  - Drupal " . $major . ' on PHP ' . self::phpVersionRange($versions) . "\n", $agents, sprintf('AGENTS.md does not state the PHP range of Drupal %s.', $major));
      $this->assertStringContainsString('<!-- #;< DRUPAL_' . $major . " -->\n     - PHP " . $versions[0] . ' or newer for Drupal ' . $major . "\n<!-- #;> DRUPAL_" . $major . " -->\n", $contributing, sprintf('CONTRIBUTING.dist.md does not name the lowest PHP version of Drupal %s in its prerequisites.', $major));
    }
  }

  public function testCiTestJobsBuildDistinctPairs(): void {
    $pairs = [];

    foreach (self::ciJobs(['test']) as $job) {
      $pairs[] = 'Drupal ' . $job['drupal'] . ' on PHP ' . $job['php'];
    }

    $duplicates = array_keys(array_filter(array_count_values($pairs), static fn(int $count): bool => $count > 1));

    $this->assertSame([], $duplicates, sprintf('test.yml builds the same pair in several test jobs: %s', implode(', ', $duplicates)));
  }

  public function testExtensionTypeSpecsNameTemplateFiles(): void {
    $this->assertSame(['module', 'theme'], array_keys(ExtensionTypes::specs()));

    foreach (ExtensionTypes::specs() as $type => $spec) {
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
    $this->assertSame($expected, CommandWrappers::text($command_wrapper, $command));
  }

  public static function dataProviderCommandWrapperText(): \Iterator {
    yield 'both wrappers' => [['ahoy', 'makefile'], 'build', '`make build` or `ahoy build`'];
    yield 'both wrappers, selected in the other order' => [['makefile', 'ahoy'], 'build', '`make build` or `ahoy build`'];
    yield 'ahoy' => [['ahoy'], 'lint', '`ahoy lint`'];
    yield 'makefile' => [['makefile'], 'test', '`make test`'];
    yield 'command with an argument' => [['ahoy', 'makefile'], 'eject <file>', '`make eject <file>` or `ahoy eject <file>`'];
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

    CommandWrapperStep::processText($command_wrapper);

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
    $this->assertSame($expected, Strings::joinList($items, $conjunction));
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
  public function testNextSteps(array $command_wrapper, bool $committed, array $expected, ?string $branch = NULL): void {
    $this->assertSame(implode("\n", $expected), Installer::nextSteps($command_wrapper, $committed, $branch));
  }

  public static function dataProviderNextSteps(): \Iterator {
    $commit = '  1. Commit: git init && git add -A && git commit -m "Initial commit."';

    yield 'ahoy' => [['ahoy'], FALSE, ['Next steps:', $commit, '  2. Build: ahoy build', '  3. Check: ahoy lint && ahoy test', '  4. Docs: https://eddy.drevops.com']];
    yield 'makefile' => [['makefile'], FALSE, ['Next steps:', $commit, '  2. Build: make build', '  3. Check: make lint && make test', '  4. Docs: https://eddy.drevops.com']];
    yield 'both wrappers' => [['ahoy', 'makefile'], FALSE, ['Next steps:', $commit, '  2. Build: make build', '  3. Check: make lint && make test', '  4. Docs: https://eddy.drevops.com']];
    yield 'no wrapper' => [[], FALSE, ['Next steps:', $commit, '  2. Build and check: follow the commands in CONTRIBUTING.md', '  3. Docs: https://eddy.drevops.com']];
    yield 'first branch' => [[], FALSE, ['Next steps:', '  1. Commit: git init --initial-branch=1.x && git add -A && git commit -m "Initial commit."', '  2. Build and check: follow the commands in CONTRIBUTING.md', '  3. Docs: https://eddy.drevops.com'], '1.x'];
    yield 'committed' => [['ahoy'], TRUE, ['Next steps:', '  1. Build: ahoy build', '  2. Check: ahoy lint && ahoy test', '  3. Docs: https://eddy.drevops.com']];
    yield 'committed without a wrapper' => [[], TRUE, ['Next steps:', '  1. Build and check: follow the commands in CONTRIBUTING.md', '  2. Docs: https://eddy.drevops.com']];
  }

  public function testInstallDrupalVersionsWithoutMajor(): void {
    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('At least one Drupal version is required.');

    (new DrupalVersionsStep())->run(new InstallSettings('My Extension', 'my_extension', 'module', [], [], [], FALSE, FALSE));
  }

  #[DataProvider('dataProviderMachineNameError')]
  public function testMachineNameError(string $machine_name, ?string $expected): void {
    $this->assertSame($expected, MachineName::error($machine_name));
  }

  public static function dataProviderMachineNameError(): \Iterator {
    yield 'valid' => ['force_crystal', NULL];
    yield 'digits after the first letter' => ['crystal2', NULL];
    yield 'empty' => ['', 'Machine name is required.'];
    yield 'uppercase' => ['Force_Crystal', 'Machine name must start with a lowercase letter and contain only lowercase letters, digits, and underscores.'];
    yield 'leading digit' => ['2crystal', 'Machine name must start with a lowercase letter and contain only lowercase letters, digits, and underscores.'];
  }

  #[DataProvider('dataProviderReleaseAgeError')]
  public function testReleaseAgeError(string $age, ?string $expected): void {
    $this->assertSame($expected, ReleaseAge::error($age));
  }

  public static function dataProviderReleaseAgeError(): \Iterator {
    $invalid = 'Minimum release age must be a number and a unit, such as 12 hours or 3 days.';

    yield 'default' => [ReleaseAge::DEFAULT, NULL];
    yield 'singular' => ['1 day', NULL];
    yield 'abbreviated' => ['3d', NULL];
    yield 'months' => ['2 months', NULL];
    yield 'several parts' => ['1 week 2 days', NULL];
    yield 'no wait' => ['0 days', NULL];
    yield 'capitalized unit' => ['14 Days', NULL];
    yield 'capitalized units' => ['1 Week 2 Days', NULL];
    yield 'uppercase unit' => ['3 DAYS', NULL];
    yield 'uppercase units' => ['1 WEEK 2 DAYS', $invalid];
    yield 'capitalized months' => ['2 Months', $invalid];
    yield 'decimal' => ['1.5 weeks', NULL];
    yield 'decimal months' => ['1.5 months', $invalid];
    yield 'empty' => ['', 'Minimum release age is required.'];
    yield 'no unit' => ['12', $invalid];
    yield 'no number' => ['days', $invalid];
    yield 'misspelled unit' => ['12 huors', $invalid];
    yield 'negative' => ['-3 days', $invalid];
    yield 'text after the age' => ['3 days ago', $invalid];
    yield 'new line' => ["3 days\n", $invalid];
  }

  #[DataProvider('dataProviderSecurityEmailError')]
  public function testSecurityEmailError(string $email, ?string $expected): void {
    $this->assertSame($expected, SecurityEmail::error($email));
  }

  public static function dataProviderSecurityEmailError(): \Iterator {
    $invalid = 'Security contact email must be an email address, such as security@example.com.';

    yield 'none' => ['', NULL];
    yield 'address' => ['security@example.com', NULL];
    yield 'address with a tag' => ['jane.doe+security@mail.example.com', NULL];
    yield 'address with an underscore' => ['security_team-1@example.com', NULL];
    yield 'apostrophe' => ["o'neil_1@example.com", $invalid];
    yield 'percent sign' => ['team%security@example.com', $invalid];
    yield 'Markdown characters' => ['`security`@example.com', $invalid];
    yield 'no domain' => ['security', $invalid];
    yield 'no local part' => ['@example.com', $invalid];
    yield 'name and address' => ['Security <security@example.com>', $invalid];
    yield 'text after the address' => ['security@example.com or call', $invalid];
  }

  #[DataProvider('dataProviderTemplateVersion')]
  public function testTemplateVersion(string $describe, ?string $expected): void {
    $this->assertSame($expected, Release::version($describe));
  }

  public static function dataProviderTemplateVersion(): \Iterator {
    yield 'release tag' => ['5.0.0', '5.0.0'];
    yield 'pre-release tag' => ['5.0.0-alpha1', '5.0.0-alpha1'];
    yield 'commit after a tag' => ['5.0.0-3-g1a2b3c4', '5.0.0-3-g1a2b3c4'];
    yield 'build metadata' => ['5.0.0+build.1', '5.0.0+build.1'];
    yield 'placeholder of the source' => ['@eddy-version@', NULL];
    yield 'development build' => ['development', NULL];
    yield 'no tag to describe' => ['', NULL];
    yield 'whitespace' => ['5.0.0 ', NULL];
    yield 'slash' => ['release/5.0.0', NULL];
  }

  /**
   * Each Box replacement names a placeholder that the source holds once.
   *
   * A release build sets the values, so a placeholder that the source spells
   * differently ships unreplaced.
   */
  public function testBoxReplacementsNamePlaceholders(): void {
    $box = json_decode(File::read(self::rootDir() . '/.eddy/installer/box.json'), TRUE);
    $this->assertIsArray($box);
    $this->assertSame(['eddy-version' => 'development', 'eddy-template-archive-url' => '', 'eddy-template-archive-sha256' => ''], $box['replacements'] ?? NULL);

    $source = File::read(self::installerPath());

    foreach (File::scandir(self::rootDir() . '/.eddy/installer/src') as $file) {
      $source .= File::read($file);
    }

    foreach (array_keys($box['replacements']) as $placeholder) {
      $this->assertSame(1, substr_count($source, '@' . $placeholder . '@'), sprintf('The installer source holds @%s@ once.', $placeholder));
    }

    $this->assertNull(Release::version('development'), 'The default version of a build reads as no version.');
    $this->assertSame([Release::archiveUrl(NULL), NULL], Release::archive(NULL, '', ''), 'The default archive of a build is the GitHub archive.');
  }

  #[DataProvider('dataProviderTemplateArchiveUrl')]
  public function testTemplateArchiveUrl(?string $version, string $expected): void {
    $this->assertSame($expected, Release::archiveUrl($version));
  }

  public static function dataProviderTemplateArchiveUrl(): \Iterator {
    yield 'release tag' => ['5.0.0', 'https://github.com/drevops/eddy/archive/refs/tags/5.0.0.tar.gz'];
    yield 'pre-release tag' => ['5.0.0-alpha4', 'https://github.com/drevops/eddy/archive/refs/tags/5.0.0-alpha4.tar.gz'];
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

    $this->assertSame($expected, Release::archive($version, $url, $sha256));
  }

  public static function dataProviderTemplateArchive(): \Iterator {
    $url = 'https://github.com/drevops/eddy/releases/download/5.0.0/eddy-5.0.0.tar.gz';
    $sha256 = str_repeat('a', 64);
    $no_url = '@eddy-template-archive-url@';
    $no_sha256 = '@eddy-template-archive-sha256@';

    yield 'stamped archive' => [[], '5.0.0', $url, $sha256, [$url, $sha256]];
    yield 'stamped archive with an uppercase checksum' => [[], '5.0.0', $url, strtoupper($sha256), [$url, $sha256]];
    yield 'stamped archive with a malformed checksum' => [[], '5.0.0', $url, 'abc', NULL, 'The checksum of ' . $url . ' is not a SHA-256 checksum: "abc".'];
    yield 'stamped archive without a checksum' => [[], '5.0.0', $url, $no_sha256, NULL, 'The checksum of ' . $url . ' is not a SHA-256 checksum: "@eddy-template-archive-sha256@".'];
    yield 'stamped archive with an empty checksum' => [[], '5.0.0', $url, '', NULL, 'The checksum of ' . $url . ' is not a SHA-256 checksum: "".'];
    yield 'release version without a stamped archive' => [[], '5.0.0', $no_url, $no_sha256, ['https://github.com/drevops/eddy/archive/refs/tags/5.0.0.tar.gz', NULL]];
    yield 'development version' => [[], NULL, $no_url, $no_sha256, ['https://github.com/drevops/eddy/archive/main.tar.gz', NULL]];
    yield 'development build' => [[], NULL, '', '', ['https://github.com/drevops/eddy/archive/main.tar.gz', NULL]];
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

    $this->assertSame($expected, Release::archiveSha256($sha256, 'The value'));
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

    $this->assertSame($expected, (new Downloader(self::$sut, self::$sut . '/' . $installer))->entries());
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
      '.eddy/installer/install.php' => '<?php // Template installer.',
      '.gitignore' => '/build',
      '.claude/settings.json' => '{}',
      'src/Example.php' => '<?php // Example.',
    ]);
    File::dump(self::$sut . '/install.php', '<?php // Downloaded installer.');
    File::dump(self::$sut . '/.claude/settings.local.json', '{"local": true}');

    (new Downloader(self::$sut, ''))->download($archive);

    $this->assertSame('<?php // Template installer.', File::read(self::$sut . '/.eddy/installer/install.php'));
    $this->assertSame('<?php // Downloaded installer.', File::read(self::$sut . '/install.php'));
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

    (new Downloader(self::$sut, ''))->download($archive, hash_file('sha256', $archive) ?: '');

    $this->assertSame('<?php // Template installer.', File::read(self::$sut . '/install.php'));
  }

  public function testDownloadTemplateChecksumMismatch(): void {
    $archive = self::templateArchive(['install.php' => '<?php // Template installer.']);
    $sha256 = str_repeat('a', 64);
    File::dump(self::$sut . '/install.php', '<?php // Downloaded installer.');

    try {
      (new Downloader(self::$sut, ''))->download($archive, $sha256);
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

    (new Downloader(self::$sut, ''))->download($archive);
  }

  public function testDownloadTemplateInvalid(): void {
    $archive = self::$tmp . '/broken.tar.gz';
    File::dump($archive, 'Not an archive.');

    try {
      (new Downloader(self::$sut, ''))->download($archive);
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
      (new Downloader(self::$sut, ''))->download($archive);
      $this->fail('A truncated archive was extracted.');
    }
    catch (\Exception $exception) {
      $this->assertStringStartsWith('Unable to extract the template from ' . $archive . ': ', $exception->getMessage());
    }

    $this->assertSame([], File::scandir(self::$sut, [], TRUE));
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
    Filesystem::moveEntries(self::$tmp . '/src', self::$sut);

    foreach ($expected as $path => $content) {
      $this->assertSame($content, File::read(self::$sut . '/' . $path));
    }

    $this->assertSame([], File::scandir(self::$tmp . '/src', [], TRUE));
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

  #[DataProvider('dataProviderInstallFromArchive')]
  public function testInstallFromArchive(string $installer): void {
    self::envSet('INSTALL_TEMPLATE_ARCHIVE', self::templateArchive(['your_extension.info.yml' => 'name: Your Extension']));
    $installer_path = self::$sut . '/' . $installer;
    File::dump($installer_path, '<?php // Downloaded installer.');
    chdir(self::$sut);

    $output = $this->capture(fn() => $this->assertSame(0, (new Downloader(self::$sut, $installer_path))->install(self::stubInstall())));

    self::assertDownloadOutput($output, TRUE);
    $this->assertContains('your_extension.info.yml', self::stubInstallEntries(self::$sut), 'The install runs on the extracted template.');
    $this->assertSame('<?php // Downloaded installer.', File::read($installer_path), "The installer stays for 'Remove this script' to remove.");
  }

  public static function dataProviderInstallFromArchive(): \Iterator {
    yield 'saved as install.php' => ['install.php'];
    yield 'saved under another name' => ['installer.php'];
    yield 'outside the directory' => ['../elsewhere/install.php'];
  }

  public function testInstallFromArchiveChecksum(): void {
    $archive = self::templateArchive(['your_extension.info.yml' => 'name: Your Extension']);
    self::envSet('INSTALL_TEMPLATE_ARCHIVE', $archive);
    self::envSet('INSTALL_TEMPLATE_ARCHIVE_SHA256', hash_file('sha256', $archive) ?: '');
    File::dump(self::$sut . '/installer.php', '<?php // Downloaded installer.');
    chdir(self::$sut);

    $output = $this->capture(fn() => $this->assertSame(0, (new Downloader(self::$sut, self::$sut . '/installer.php'))->install(self::stubInstall())));

    self::assertDownloadOutput($output, FALSE);
    $this->assertContains('your_extension.info.yml', self::stubInstallEntries(self::$sut));
  }

  public function testInstallFromArchiveChecksumMismatch(): void {
    $archive = self::templateArchive(['your_extension.info.yml' => 'name: Your Extension']);
    self::envSet('INSTALL_TEMPLATE_ARCHIVE', $archive);
    self::envSet('INSTALL_TEMPLATE_ARCHIVE_SHA256', str_repeat('a', 64));
    File::dump(self::$sut . '/installer.php', '<?php // Downloaded installer.');
    chdir(self::$sut);

    $output = $this->capture(fn() => $this->assertSame(1, (new Downloader(self::$sut, self::$sut . '/installer.php'))->install(self::stubInstall())));

    $message = sprintf('The template from %s does not match its SHA-256 checksum: expected %s, got %s.', $archive, str_repeat('a', 64), hash_file('sha256', $archive));
    $this->assertStringContainsString(self::withoutLayout($message), self::withoutLayout($output));
    $this->assertStringContainsString('Failed.', $output);
    $this->assertSame(['.', '..', 'installer.php'], scandir(self::$sut), 'A template that fails its checksum is never installed.');
  }

  /**
   * @param array<int, string> $expected_entries
   */
  #[DataProvider('dataProviderInstallFromArchiveFailure')]
  public function testInstallFromArchiveFailure(string $installer, array $expected_entries): void {
    self::envSet('INSTALL_TEMPLATE_ARCHIVE', self::templateArchive([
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
    chdir(self::$sut);

    // The install overwrites the installer, as a rewrite of every file would.
    $install = static function () use ($installer_path): int {
      File::dump($installer_path, 'Rewritten.');

      return 3;
    };

    $this->capture(fn() => $this->assertSame(3, (new Downloader(self::$sut, $installer_path))->install($install)));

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
    self::envSet('INSTALL_TEMPLATE_ARCHIVE', self::templateArchive(['your_extension.info.yml' => 'name: Your Extension']));
    $installer_path = self::$tmp . '/elsewhere/install.php';
    File::dump($installer_path, '<?php // Downloaded installer.');
    chdir(self::$sut);

    $this->capture(fn() => $this->assertSame(3, (new Downloader(self::$sut, $installer_path))->install(self::stubInstall(3))));

    $this->assertSame([], File::scandir(self::$sut, [], TRUE), 'A failed installation leaves the directory empty.');
    $this->assertSame('<?php // Downloaded installer.', File::read($installer_path));
  }

  #[DataProvider('dataProviderInstallFromArchiveInstallThrows')]
  public function testInstallFromArchiveInstallThrows(\Throwable $thrown): void {
    self::envSet('INSTALL_TEMPLATE_ARCHIVE', self::templateArchive(['your_extension.info.yml' => 'name: Your Extension', 'src/Example.php' => '<?php']));
    File::dump(self::$sut . '/installer.php', '<?php // Downloaded installer.');
    chdir(self::$sut);

    $install = static function () use ($thrown): int {
      File::dump(self::$sut . '/installer.php', 'Rewritten.');

      throw $thrown;
    };

    $caught = NULL;

    try {
      $this->capture(fn(): int => (new Downloader(self::$sut, self::$sut . '/installer.php'))->install($install));
    }
    catch (\Throwable $throwable) {
      $caught = $throwable;
    }

    $this->assertSame($thrown, $caught, 'The install rethrows what the install threw.');
    $this->assertSame(['.', '..', 'installer.php'], scandir(self::$sut), 'An install that throws leaves nothing of the template.');
    $this->assertSame('<?php // Downloaded installer.', File::read(self::$sut . '/installer.php'), 'An install that throws writes the installer back.');
  }

  public static function dataProviderInstallFromArchiveInstallThrows(): \Iterator {
    yield 'exception' => [new \Exception('The install failed.')];
    yield 'error' => [new \TypeError('The install failed.')];
  }

  public function testInstallFromArchiveMoveFailure(): void {
    // 'm.txt' is a directory here, so the file of the same name from the
    // template fails to move after 'a.txt' has moved.
    self::envSet('INSTALL_TEMPLATE_ARCHIVE', self::templateArchive(['a.txt' => 'a', 'm.txt' => 'm', 'z.txt' => 'z']));
    File::dump(self::$sut . '/installer.php', '<?php // Downloaded installer.');
    File::dump(self::$sut . '/m.txt/kept.txt', 'kept');
    chdir(self::$sut);

    // The entrypoint of the installer turns warnings into exceptions.
    set_error_handler(ErrorHandler::handle(...));

    try {
      $output = $this->capture(fn() => $this->assertSame(1, (new Downloader(self::$sut, self::$sut . '/installer.php'))->install(self::stubInstall())));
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

    (new Downloader(self::$sut, self::$sut . '/install.php'))->restore($entries, $installer_content);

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

    (new Downloader(self::$sut, self::$sut . '/install.php'))->restore([], NULL);

    $this->assertSame([], File::scandir(self::$sut, [], TRUE));
    $this->assertSame('a', File::read(self::$tmp . '/target/a.txt'), 'A link is removed without what it points to.');
  }

  /**
   * @param array<int, string> $checksum_files
   */
  #[DataProvider('dataProviderInstallFromArchiveRemovesChecksumFiles')]
  public function testInstallFromArchiveRemovesChecksumFiles(array $checksum_files): void {
    self::envSet('INSTALL_TEMPLATE_ARCHIVE', self::templateArchive(['your_extension.info.yml' => 'name: Your Extension']));
    File::dump(self::$sut . '/install.php', '<?php // Downloaded installer.');

    foreach ($checksum_files as $file) {
      File::dump(self::$sut . '/' . $file, 'Checksums.');
    }

    chdir(self::$sut);

    $this->capture(fn() => $this->assertSame(0, (new Downloader(self::$sut, self::$sut . '/install.php'))->install(self::stubInstall())));

    $this->assertFileDoesNotExist(self::$sut . '/SHA256SUMS');
    $this->assertFileDoesNotExist(self::$sut . '/SHA256SUMS.asc');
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
   * Build an install that records the entries it ran on into 'run.json'.
   *
   * @param int $exit_code
   *   The exit code of the install.
   *
   * @return \Closure
   *   The install, for 'Downloader::install()'.
   */
  protected static function stubInstall(int $exit_code = 0): \Closure {
    return static function () use ($exit_code): int {
      $entries = array_values(array_diff(scandir(File::cwd()) ?: [], ['.', '..']));
      File::dump('run.json', (string) json_encode($entries));

      return $exit_code;
    };
  }

  /**
   * Read the entries that the install from 'stubInstall()' ran on.
   *
   * @param string $dir
   *   The directory the install ran in.
   *
   * @return array<mixed>
   *   The names of the entries.
   */
  protected static function stubInstallEntries(string $dir): array {
    $entries = json_decode(File::read($dir . '/run.json'), TRUE);
    self::assertIsArray($entries);

    return $entries;
  }

  /**
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderWorkflowPushBranches')]
  public function testWorkflowPushBranches(string $content, array $expected): void {
    $this->assertSame($expected, WorkflowReader::pushBranches($content));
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

    WorkflowBranches::set('workflow.yml', $branches);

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
      "on:\n  push:\n    branches:\n      - '1.x'\n  pull_request:\n    branches:\n      - '1.x'\n",
    ];

    yield 'several branches' => [
      "on:\n  push:\n    branches:\n      - main\n",
      ['main', '[0-9]+.x'],
      "on:\n  push:\n    branches:\n      - 'main'\n      - '[0-9]+.x'\n",
    ];

    yield 'single quote in a branch' => [
      "on:\n  push:\n    branches:\n      - main\n",
      ["it's"],
      "on:\n  push:\n    branches:\n      - 'it''s'\n",
    ];

    yield 'other items' => [
      "on:\n  push:\n    branches:\n      - main\n      - mainline\n    tags:\n      - main-*\n",
      ['1.x'],
      "on:\n  push:\n    branches:\n      - '1.x'\n      - mainline\n    tags:\n      - main-*\n",
    ];

    yield 'windows line endings' => [
      "on:\r\n  push:\r\n    branches:\r\n      - main\r\n",
      ['1.x', '2.x'],
      "on:\r\n  push:\r\n    branches:\r\n      - '1.x'\r\n      - '2.x'\r\n",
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

    $this->assertSame($expected, WorkflowBranches::committed('.github/workflows/test.yml'));
  }

  public static function dataProviderCommittedWorkflowBranches(): \Iterator {
    $project = "on:\n  push:\n    branches:\n      - 2.x\n";
    $template = "on:\n  push:\n    branches:\n      - main\njobs:\n  test:\n    #;< DRUPAL_11\n    name: test\n    #;> DRUPAL_11\n";

    yield 'no repository' => [NULL, '', []];
    yield 'no committed workflow' => [[], '', []];
    yield 'committed template copy' => [['.github/workflows/test.yml' => $template], '', []];
    yield 'committed project copy' => [['.github/workflows/test.yml' => $project], '', ['2.x']];
    yield 'committed quoted pattern' => [['.github/workflows/test.yml' => "on:\n  push:\n    branches:\n      - 'main'\n      - '[0-9]+.x'\n      - \"3.x\"\n"], '', ['main', '[0-9]+.x', '3.x']];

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
    $this->assertSame($expected, BranchFilter::parseList($list));
  }

  public static function dataProviderParseBranchList(): \Iterator {
    yield 'empty' => ['', []];
    yield 'single branch' => ['1.x', ['1.x']];
    yield 'several branches' => ['1.x,2.x', ['1.x', '2.x']];
    yield 'spaces around branches' => [' 1.x , 2.x ', ['1.x', '2.x']];
    yield 'empty items' => [',1.x,,2.x,', ['1.x', '2.x']];
    yield 'only separators' => [' , ', []];
    yield 'quotes removed' => ["'2.x',\"3.x\"", ['2.x', '3.x']];
    yield 'escaped single quote' => ["'it''s'", ["it's"]];
    yield 'empty quoted branch' => ["'',1.x", ['1.x']];
    yield 'pattern' => ['releases/**', ['releases/**']];
    yield 'major pattern' => ['main,[0-9]+.x', ['main', '[0-9]+.x']];
    yield 'quoted major pattern' => ["main,'[0-9]+.x'", ['main', '[0-9]+.x']];
  }

  #[DataProvider('dataProviderParseBranchListInvalid')]
  public function testParseBranchListInvalid(string $list, string $expected_message): void {
    $this->expectException(\Exception::class);
    $this->expectExceptionMessage($expected_message);
    BranchFilter::parseList($list);
  }

  public static function dataProviderParseBranchListInvalid(): \Iterator {
    yield 'space inside a branch' => ['1.x 2.x', 'Invalid branch: "1.x 2.x". Separate branches with commas.'];
    yield 'tab inside a branch' => ["1.x,2.x\t3.x", "Invalid branch: \"2.x\t3.x\"."];
    yield 'new line inside a branch' => ["1.x\n- 2.x", "Invalid branch: \"1.x\n- 2.x\"."];
    yield 'control character' => ["1.x\x1b", "Invalid branch: \"1.x\x1b\"."];
  }

  /**
   * @param array<string> $tools_remove
   */
  #[DataProvider('dataProviderRemoveNpm')]
  public function testRemoveNpm(array $tools_remove, string $expected): void {
    chdir(self::$sut);
    File::dump(self::$sut . '/AGENTS.md', "- `DEBUG` - Stream the output (Composer, npm, Drush)\n#;< DEV_NPM\nnpm ci\n#;> DEV_NPM\n");

    ToolsStep::removeNpm($tools_remove);

    $this->assertSame($expected, File::read(self::$sut . '/AGENTS.md'));
  }

  public static function dataProviderRemoveNpm(): \Iterator {
    $agents = "- `DEBUG` - Stream the output (Composer, npm, Drush)\n#;< DEV_NPM\nnpm ci\n#;> DEV_NPM\n";

    yield 'no npm tool' => [['phpcs'], $agents];
    yield 'some npm tools' => [['eslint', 'stylelint', 'cspell'], $agents];
    yield 'every npm tool' => [['eslint', 'stylelint', 'cspell', 'jest'], "- `DEBUG` - Stream the output (Composer, Drush)\n"];
  }

  #[DataProvider('dataProviderRemoveRenovateManager')]
  public function testRemoveRenovateManager(string $manager, ?string $content, ?string $expected): void {
    chdir(self::$sut);

    if ($content !== NULL) {
      File::dump('renovate.json', $content);
    }

    RenovateConfig::removeManager($manager);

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
   *
   * @param bool $audit
   *   Whether the project has the audit workflow.
   */
  #[DataProvider('dataProviderRemoveRenovateEddyManagers')]
  public function testRemoveRenovateEddyManagers(bool $audit): void {
    chdir(self::$sut);
    File::copy(self::rootDir() . '/renovate.json', self::$sut . '/renovate.json');

    if ($audit) {
      File::copy(self::rootDir() . '/.github/workflows/audit.yml', self::$sut . '/.github/workflows/audit.yml');
    }

    RenovateConfig::removeEddyManagers();

    $config = Json::read('renovate.json');
    $this->assertIsArray($config);
    $this->assertSame($audit ? ['github-actions', 'npm', 'devcontainer', 'custom.regex'] : ['github-actions', 'npm', 'devcontainer'], $config['enabledManagers'] ?? NULL);
    $this->assertArrayHasKey('lockFileMaintenance', $config, 'npm keeps its lock file maintenance.');

    foreach ((array) ($config['packageRules'] ?? []) as $rule) {
      $this->assertIsArray($rule);
      $this->assertNotContains('dockerfile', (array) ($rule['matchManagers'] ?? []), 'A package rule still names a manager of the template image.');
      $this->assertNotSame(['nodejs/release-keys'], $rule['matchDepNames'] ?? NULL, 'A package rule still names a dependency of the template image.');
    }

    if (!$audit) {
      $this->assertArrayNotHasKey('customManagers', $config);

      return;
    }

    $custom_managers = (array) ($config['customManagers'] ?? []);
    $this->assertCount(1, $custom_managers);
    $custom = $custom_managers[0];
    $this->assertIsArray($custom);
    $this->assertSame(['/^\.github/workflows/audit\.yml$/'], $custom['managerFilePatterns'] ?? NULL);
    $this->assertCount(1, (array) ($custom['matchStrings'] ?? []));
  }

  public static function dataProviderRemoveRenovateEddyManagers(): \Iterator {
    yield 'without audit workflow' => [FALSE];
    yield 'with audit workflow' => [TRUE];
  }

  /**
   * @param array<string, string> $files
   *   The project files, keyed by path.
   * @param array<mixed>|null $content
   *   The content of 'renovate.json', or NULL for no file.
   * @param array<mixed>|null $expected
   *   The expected content of 'renovate.json', or NULL for no file.
   */
  #[DataProvider('dataProviderScopeRenovateRegexManagers')]
  public function testScopeRenovateRegexManagers(array $files, ?array $content, ?array $expected): void {
    chdir(self::$sut);

    foreach ($files as $path => $file_content) {
      File::dump($path, $file_content);
    }

    if ($content !== NULL) {
      Json::write('renovate.json', $content, inline_lists: TRUE);
    }

    RenovateConfig::scopeRegexManagers();

    if ($expected === NULL) {
      $this->assertFileDoesNotExist('renovate.json');

      return;
    }

    $this->assertSame($expected, Json::read('renovate.json'));
  }

  public static function dataProviderScopeRenovateRegexManagers(): \Iterator {
    $image = "# renovate: depName=org/image\nA_IMAGE: org/image:1.0\n";
    $image_string = 'renovate: depName=(?<depName>[a-z/]+)';
    $keys_string = 'keys=(?<currentDigest>[0-9a-f]+)';
    $regex = static fn(array $patterns, array $strings, array $extra = []): array => ['customType' => 'regex', 'managerFilePatterns' => $patterns] + $extra + ['matchStrings' => $strings];

    yield 'missing file' => [[], NULL, NULL];

    yield 'no custom managers' => [
      [],
      ['enabledManagers' => ['github-actions', 'custom.regex']],
      ['enabledManagers' => ['github-actions']],
    ];

    yield 'pattern that matches no file' => [
      ['audit.yml' => $image],
      ['enabledManagers' => ['github-actions', 'custom.regex'], 'packageRules' => [['matchManagers' => ['custom.regex'], 'enabled' => FALSE]], 'customManagers' => [$regex(['/^Dockerfile$/'], [$image_string])]],
      ['enabledManagers' => ['github-actions'], 'packageRules' => []],
    ];

    yield 'match string that matches no file' => [
      ['audit.yml' => $image],
      ['enabledManagers' => ['custom.regex'], 'customManagers' => [$regex(['/^audit\.yml$/'], [$keys_string])]],
      ['enabledManagers' => []],
    ];

    yield 'invalid match string' => [
      ['audit.yml' => $image],
      ['enabledManagers' => ['custom.regex'], 'customManagers' => [$regex(['/^audit\.yml$/'], ['(?<depName'])]],
      ['enabledManagers' => []],
    ];

    yield 'patterns and match strings scoped to the project files' => [
      ['audit.yml' => $image, 'other.yml' => "name: other\n"],
      [
        'enabledManagers' => ['github-actions', 'custom.regex'],
        'packageRules' => [
          ['matchManagers' => ['custom.regex'], 'matchDepNames' => ['nodejs/release-keys'], 'automerge' => FALSE],
          ['matchManagers' => ['custom.regex', 'github-actions'], 'matchDepNames' => ['nodejs/release-keys'], 'enabled' => FALSE],
          ['matchManagers' => ['custom.regex'], 'matchDepNames' => ['org/image'], 'automerge' => FALSE],
          ['matchManagers' => ['custom.regex'], 'enabled' => TRUE],
          ['matchPackageNames' => ['*'], 'groupSlug' => 'all'],
        ],
        'customManagers' => [
          $regex(['/^Dockerfile$/', '/^audit\.yml$/', '/^other\.yml$/'], [$keys_string, $image_string]),
          $regex(['/^Dockerfile$/'], [$keys_string], ['depNameTemplate' => 'nodejs/release-keys']),
        ],
      ],
      [
        'enabledManagers' => ['github-actions', 'custom.regex'],
        'packageRules' => [
          ['matchManagers' => ['github-actions'], 'matchDepNames' => ['nodejs/release-keys'], 'enabled' => FALSE],
          ['matchManagers' => ['custom.regex'], 'matchDepNames' => ['org/image'], 'automerge' => FALSE],
          ['matchManagers' => ['custom.regex'], 'enabled' => TRUE],
          ['matchPackageNames' => ['*'], 'groupSlug' => 'all'],
        ],
        'customManagers' => [$regex(['/^audit\.yml$/'], [$image_string])],
      ],
    ];

    yield 'glob pattern and dependency name template' => [
      ['nested/keys.txt' => "keys=abc123\n"],
      [
        'enabledManagers' => ['custom.regex'],
        'packageRules' => [['matchManagers' => ['custom.regex'], 'matchDepNames' => ['nodejs/release-keys'], 'automerge' => FALSE]],
        'customManagers' => [$regex(['nested/*.txt'], [$keys_string], ['depNameTemplate' => 'nodejs/release-keys'])],
      ],
      [
        'enabledManagers' => ['custom.regex'],
        'packageRules' => [['matchManagers' => ['custom.regex'], 'matchDepNames' => ['nodejs/release-keys'], 'automerge' => FALSE]],
        'customManagers' => [$regex(['nested/*.txt'], [$keys_string], ['depNameTemplate' => 'nodejs/release-keys'])],
      ],
    ];

    yield 'custom manager of another type' => [
      ['audit.yml' => $image],
      ['enabledManagers' => ['custom.regex', 'custom.jsonata'], 'customManagers' => [['customType' => 'jsonata', 'fileFormat' => 'json'], $regex(['/^audit\.yml$/', '/^Dockerfile$/'], [$image_string])]],
      ['enabledManagers' => ['custom.regex', 'custom.jsonata'], 'customManagers' => [['customType' => 'jsonata', 'fileFormat' => 'json'], $regex(['/^audit\.yml$/'], [$image_string])]],
    ];

    yield 'only another type left' => [
      ['audit.yml' => $image],
      ['enabledManagers' => ['custom.regex', 'custom.jsonata'], 'customManagers' => [['customType' => 'jsonata', 'fileFormat' => 'json'], $regex(['/^Dockerfile$/'], [$image_string])]],
      ['enabledManagers' => ['custom.jsonata'], 'customManagers' => [['customType' => 'jsonata', 'fileFormat' => 'json']]],
    ];
  }

  /**
   * A configuration that reads only project files stays byte for byte.
   */
  public function testScopeRenovateRegexManagersKeepsUnchangedFile(): void {
    chdir(self::$sut);
    File::dump('audit.yml', "# renovate: depName=org/image\n");
    $content = '{"enabledManagers": ["custom.regex"], "customManagers": [{"customType": "regex", "managerFilePatterns": ["/^audit\\\\.yml$/"], "matchStrings": ["depName=(?<depName>\\\\S+)"]}]}';
    File::dump('renovate.json', $content);

    RenovateConfig::scopeRegexManagers();

    $this->assertSame($content, File::read('renovate.json'));
  }

  #[DataProvider('dataProviderRenovateFilePatternMatches')]
  public function testRenovateFilePatternMatches(string $pattern, string $path, bool $expected): void {
    $this->assertSame($expected, RenovateConfig::filePatternMatches($pattern, $path));
  }

  public static function dataProviderRenovateFilePatternMatches(): \Iterator {
    yield 'regex' => ['/^\.github/workflows/audit\.yml$/', '.github/workflows/audit.yml', TRUE];
    yield 'regex of another file' => ['/^\.github/workflows/audit\.yml$/', '.github/workflows/test.yml', FALSE];
    yield 'regex with a hash' => ['/^a#b$/', 'a#b', TRUE];
    yield 'regex with JavaScript flags' => ['/^AUDIT\.YML$/gi', 'audit.yml', TRUE];
    yield 'invalid regex' => ['/^(audit$/', 'audit', FALSE];
    yield 'glob' => ['.github/workflows/*.yml', '.github/workflows/audit.yml', TRUE];
    yield 'glob of another file' => ['*.json', '.github/workflows/audit.yml', FALSE];
    yield 'glob star stays in a directory' => ['*.yml', '.github/workflows/audit.yml', FALSE];
    yield 'glob globstar across directories' => ['.github/**/*.yml', '.github/workflows/audit.yml', TRUE];
    yield 'glob globstar of no directory' => ['.github/**/*.yml', '.github/audit.yml', TRUE];
    yield 'glob trailing globstar' => ['.github/**', '.github/workflows/audit.yml', TRUE];
    yield 'glob question mark' => ['audit.y?l', 'audit.yml', TRUE];
    yield 'glob question mark stays in a directory' => ['a?b', 'a/b', FALSE];
    yield 'glob with a hash and a dot' => ['a#b.yml', 'a#bxyml', FALSE];
    yield 'single slash' => ['/', '/', TRUE];
  }

  /**
   * @param array<string, string> $contents
   *   The file contents, keyed by path.
   * @param list<string>|null $expected
   *   The expected dependency names, or NULL for no match.
   */
  #[DataProvider('dataProviderRenovateMatchStringDepNames')]
  public function testRenovateMatchStringDepNames(string $match_string, array $contents, ?array $expected): void {
    $this->assertSame($expected, RenovateConfig::matchStringDepNames($match_string, $contents));
  }

  public static function dataProviderRenovateMatchStringDepNames(): \Iterator {
    yield 'no files' => ['depName=(?<depName>\S+)', [], NULL];
    yield 'no match' => ['depName=(?<depName>\S+)', ['a' => 'nothing'], NULL];
    yield 'invalid regex' => ['(?<depName', ['a' => 'depName=x'], NULL];
    yield 'names across files' => ['depName=(?<depName>\S+)', ['a' => "depName=x\ndepName=y", 'b' => 'none', 'c' => 'depName=z'], ['x', 'y', 'z']];
    yield 'no name group' => ['keys=(?<currentDigest>\w+)', ['a' => 'keys=abc'], []];
    yield 'optional name group' => ['keys=\w+(?: depName=(?<depName>\S+))?', ['a' => "keys=abc\nkeys=def depName=x"], ['x']];
    yield 'tilde' => ['a~b', ['a' => 'a~b'], []];
  }

  /**
   * The template's 'renovate.json' survives a read and an inline-list write.
   *
   * 'RenovateConfig::removeManager()' writes the file this way, so any other
   * layout of the template would reformat the whole file in a project without
   * npm.
   */
  public function testRenovateJsonKeepsLayout(): void {
    $template = self::rootDir() . '/renovate.json';
    $config = Json::read($template);
    $this->assertIsArray($config);

    Json::write(self::$sut . '/renovate.json', $config, inline_lists: TRUE);

    $this->assertSame(File::read($template), File::read(self::$sut . '/renovate.json'), 'renovate.json must keep each list of scalars on 1 line and lay out everything else as JSON_PRETTY_PRINT does, so a project without npm gets only the npm lines removed.');
  }

  #[DataProvider('dataProviderSetRenovateAutomerge')]
  public function testSetRenovateAutomerge(bool $automerge, ?string $content, ?string $expected): void {
    chdir(self::$sut);

    if ($content !== NULL) {
      File::dump('renovate.json', $content);
    }

    RenovateConfig::setAutomerge($automerge);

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

    RenovateConfig::setAutomerge(FALSE);

    $this->assertSame(str_replace("\n    \"automerge\": true,\n", "\n    \"automerge\": false,\n", $template), File::read('renovate.json'));
    $this->assertNotSame($template, File::read('renovate.json'), 'The template turns automerge on at the top level.');
  }

  #[DataProvider('dataProviderSetRenovateMinimumReleaseAge')]
  public function testSetRenovateMinimumReleaseAge(?string $content, ?string $expected): void {
    chdir(self::$sut);

    if ($content !== NULL) {
      File::dump('renovate.json', $content);
    }

    RenovateConfig::setMinimumReleaseAge('3 days');

    if ($expected === NULL) {
      $this->assertFileDoesNotExist('renovate.json');

      return;
    }

    $this->assertSame($expected, File::read('renovate.json'));
  }

  public static function dataProviderSetRenovateMinimumReleaseAge(): \Iterator {
    // An unchanged value leaves the file as it is, layout included.
    $same = '{"minimumReleaseAge": "3 days", "enabledManagers": ["npm"]}';
    $template = File::read(self::rootDir() . '/renovate.json');

    yield 'missing file' => [NULL, NULL];
    yield 'unchanged' => [$same, $same];
    yield 'changed' => ['{"minimumReleaseAge": "12 hours", "enabledManagers": ["npm"]}', "{\n    \"minimumReleaseAge\": \"3 days\",\n    \"enabledManagers\": [\"npm\"]\n}\n"];
    yield 'added when missing' => ['{"automerge": true}', "{\n    \"automerge\": true,\n    \"minimumReleaseAge\": \"3 days\"\n}\n"];
    yield 'only 1 line of the template' => [$template, str_replace(sprintf('"minimumReleaseAge": "%s"', ReleaseAge::DEFAULT), '"minimumReleaseAge": "3 days"', $template)];
  }

  /**
   * @param array<int|string, mixed> $content
   */
  #[DataProvider('dataProviderInlineJsonLists')]
  public function testInlineJsonLists(array $content, string $expected): void {
    $this->assertSame($expected, Json::inlineLists((string) json_encode($content, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)));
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
    $this->assertSame($expected, RepositoryName::parse($value));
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
    RepositoryName::parse($value);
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
    $this->assertSame($expected, RepositoryName::fromUrl($url));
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

    $this->assertSame($expected, RepositoryName::fromOrigin());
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
   * @param array<int, array<int, string>> $commands
   */
  #[DataProvider('dataProviderCurrentGitBranch')]
  public function testCurrentGitBranch(array $commands, string $directory, ?string $expected): void {
    foreach ($commands as $command) {
      self::gitRun(self::$sut, $command);
    }

    File::mkdir(self::$sut . '/' . $directory, 0755);
    chdir(self::$sut . '/' . $directory);

    $this->assertSame($expected, Git::currentBranch());
  }

  /**
   * @param array<int, array<int, string>> $commands
   */
  #[DataProvider('dataProviderOriginDefaultBranch')]
  public function testOriginDefaultBranch(array $commands, string $directory, ?string $expected): void {
    foreach ($commands as $command) {
      self::gitRun(self::$sut, $command);
    }

    File::mkdir(self::$sut . '/' . $directory, 0755);
    chdir(self::$sut . '/' . $directory);

    $this->assertSame($expected, Git::originDefaultBranch());
  }

  public static function dataProviderOriginDefaultBranch(): \Iterator {
    $init = ['init', '--initial-branch=feature'];
    $origin_head = static fn(string $target): array => ['symbolic-ref', 'refs/remotes/origin/HEAD', $target];

    yield 'no repository' => [[], '', NULL];
    yield 'no origin head' => [[$init], '', NULL];
    yield 'origin head' => [[$init, $origin_head('refs/remotes/origin/main')], '', 'main'];
    yield 'origin head below a directory' => [[$init, $origin_head('refs/remotes/origin/release/2.x')], '', 'release/2.x'];
    yield 'origin head outside origin' => [[$init, $origin_head('refs/heads/main')], '', NULL];
    yield 'origin head named like a tag' => [[$init, ['-c', 'user.name=Test User', '-c', 'user.email=test@example.com', 'commit', '--allow-empty', '--message', 'Initial commit'], ['tag', 'origin/main'], $origin_head('refs/remotes/origin/main')], '', 'main'];
    yield 'directory inside the repository' => [[$init, $origin_head('refs/remotes/origin/main')], 'extension', NULL];
  }

  #[DataProvider('dataProviderWorkflowScalar')]
  public function testWorkflowScalar(string $value, string $expected): void {
    $this->assertSame($expected, WorkflowReader::scalar($value));
  }

  public static function dataProviderWorkflowScalar(): \Iterator {
    yield 'plain' => ['1.x', '1.x'];
    yield 'plain with a comment' => ['1.x # Current.', '1.x'];
    yield 'single-quoted' => ["'[0-9]+.x'", '[0-9]+.x'];
    yield 'single-quoted with a quote' => ["'it''s'", "it's"];
    yield 'double-quoted' => ['"[0-9]+.x"', '[0-9]+.x'];
    yield 'double-quoted with a comment' => ['"[0-9]+.x" # Majors.', '[0-9]+.x'];
    yield 'short unicode escape' => ['"\\u0031.x"', '1.x'];
    yield 'long unicode escape' => ['"\U00000031.x"', '1.x'];
    yield 'hex escape' => ['"\x31.x"', '1.x'];
    yield 'escaped quote' => ['"a\"b"', 'a"b'];
    yield 'escaped backslash before u' => ['"a\\\\u0031"', 'a\\u0031'];
  }

  #[DataProvider('dataProviderWorkflowGlobEscape')]
  public function testWorkflowGlobEscape(string $branch, string $expected, string $other): void {
    $pattern = BranchFilter::escape($branch);

    $this->assertSame($expected, $pattern);
    $this->assertTrue(BranchFilter::matches([$pattern], $branch), 'The pattern matches the branch.');
    $this->assertFalse(BranchFilter::matches([$pattern], $other), 'The pattern matches only the branch.');
  }

  public static function dataProviderWorkflowGlobEscape(): \Iterator {
    yield 'plain name' => ['main', 'main', 'mainline'];
    yield 'repetition' => ['release+next', 'release\+next', 'releaseenext'];
    yield 'leading negation' => ['!hotfix', '\!hotfix', 'hotfix'];
    yield 'every operator' => ['a*b?c+d[e]f!g\h', 'a\*b\?c\+d\[e\]f\!g\\\\h', 'aXbcdefgh'];
  }

  public static function dataProviderCurrentGitBranch(): \Iterator {
    $init = ['init', '--initial-branch=main'];
    $commit = ['-c', 'user.name=Test User', '-c', 'user.email=test@example.com', 'commit', '--allow-empty', '--message', 'Initial commit'];

    yield 'no repository' => [[], '', NULL];
    yield 'branch without commits' => [[$init], '', 'main'];
    yield 'branch with commits' => [[$init, $commit, ['switch', '--create', '2.x']], '', '2.x'];
    yield 'detached head' => [[$init, $commit, ['switch', '--detach']], '', NULL];
    yield 'branch named like a tag' => [[$init, $commit, ['tag', 'main']], '', 'main'];
    yield 'directory inside the repository' => [[$init], 'extension', NULL];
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

    ExtensionStep::processTypeText($type);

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
    $template = [
      'CONTRIBUTING.md' => $contributing(' (`web/themes/custom/` for a theme)', 'modules'),
      'AGENTS.md' => $agents('`build/web/modules/custom/` (module) or `build/web/themes/custom/` (theme)'),
      'phpunit.xml' => $config,
      'TestBase.php' => $test_base($module_setup),
    ];

    yield 'module' => [
      'module',
      $template,
      [
        'CONTRIBUTING.md' => $contributing('', 'modules'),
        'AGENTS.md' => $agents('`build/web/modules/custom/`'),
        'phpunit.xml' => $config,
        'TestBase.php' => $test_base($module_setup),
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
      ],
    ];
  }

  #[DataProvider('dataProviderRemoveDir')]
  public function testRemoveDir(callable $setup, string $dir_name): void {
    $dir = self::$sut . '/' . $dir_name;
    $setup($dir);
    $this->assertDirectoryExists($dir);
    Filesystem::removeDir($dir);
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

  #[DoesNotPerformAssertions]
  public function testRemoveDirMissing(): void {
    Filesystem::removeDir(self::$sut . '/nonexistent');
  }

  /**
   * @param array<int, string> $files
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderRemoveDirKeep')]
  public function testRemoveDirKeep(array $files, string $keep, array $expected): void {
    foreach ($files as $file) {
      File::dump(self::$sut . '/' . $file, 'content');
    }

    File::dump(self::$tmp . '/elsewhere/install.php', 'content');

    Filesystem::removeDir(self::$sut . '/.eddy', str_starts_with($keep, '/') ? self::$tmp . $keep : self::$sut . '/' . $keep);

    $actual = array_map(static fn(string $file): string => str_replace(DIRECTORY_SEPARATOR, '/', substr($file, strlen(self::$sut) + 1)), File::scandir(self::$sut));
    sort($actual);

    $this->assertSame($expected, $actual);
    $this->assertSame($expected === [], !File::exists(self::$sut . '/.eddy'));
  }

  public static function dataProviderRemoveDirKeep(): \Iterator {
    $files = ['.eddy/installer/install.php', '.eddy/installer/verify-release.php', '.eddy/docs/README.md', '.eddy/CLAUDE.md'];

    yield 'file inside' => [$files, '.eddy/installer/install.php', ['.eddy/installer/install.php']];
    yield 'file at the top' => [$files, '.eddy/CLAUDE.md', ['.eddy/CLAUDE.md']];
    yield 'file outside' => [$files, '/elsewhere/install.php', []];
    yield 'missing file' => [$files, '.eddy/installer/missing.php', []];
    yield 'name that starts like a kept directory' => [['.eddy/installer/install.php', '.eddy/installer-old/install.php'], '.eddy/installer/install.php', ['.eddy/installer/install.php']];
  }

  /**
   * @param array<int, string> $files
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderRemoveInstaller')]
  public function testRemoveInstaller(array $files, string $installer, array $expected): void {
    foreach ($files as $file) {
      File::dump(self::$sut . '/' . $file, 'content');
    }

    File::dump(self::$tmp . '/elsewhere/install.php', 'content');
    chdir(self::$sut);

    CleanupStep::removeInstaller(str_starts_with($installer, '/') ? self::$tmp . $installer : self::$sut . '/' . $installer);

    $actual = array_map(static fn(string $file): string => str_replace(DIRECTORY_SEPARATOR, '/', substr($file, strlen(self::$sut) + 1)), File::scandir(self::$sut));
    sort($actual);

    $this->assertSame($expected, $actual);
    $this->assertSame(in_array('.eddy/CLAUDE.md', $expected, TRUE), File::exists(self::$sut . '/.eddy'), 'Only a directory that holds other files stays.');
    $this->assertSame($installer === '/elsewhere/install.php', !File::exists(self::$tmp . '/elsewhere/install.php'), 'An installer outside the project is removed only when it is the one running.');
  }

  public static function dataProviderRemoveInstaller(): \Iterator {
    yield 'installer in its own directories' => [['.eddy/installer/install.php', 'README.md'], '.eddy/installer/install.php', ['README.md']];
    yield 'directory that holds other files' => [['.eddy/installer/install.php', '.eddy/CLAUDE.md'], '.eddy/installer/install.php', ['.eddy/CLAUDE.md']];
    yield 'installer at the root' => [['install.php', 'README.md'], 'install.php', ['README.md']];
    yield 'installer outside the directory' => [['README.md'], '/elsewhere/install.php', ['README.md']];
    yield 'missing installer' => [['README.md'], '.eddy/installer/install.php', ['README.md']];
  }

  #[Group('posix')]
  public function testRemoveDirKeepLinks(): void {
    File::dump(self::$sut . '/.eddy/installer/install.php', 'content');
    symlink(self::$sut . '/.eddy/installer/install.php', self::$sut . '/.eddy/file_link');
    symlink(self::$sut . '/.eddy/installer', self::$sut . '/.eddy/directory_link');

    Filesystem::removeDir(self::$sut . '/.eddy', self::$sut . '/.eddy/installer/install.php');

    $this->assertSame(['.', '..', 'installer'], scandir(self::$sut . '/.eddy'), 'A link to the kept installer is removed.');
    $this->assertSame('content', File::read(self::$sut . '/.eddy/installer/install.php'));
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

    Filesystem::removeDir(self::$sut . '/dir');
    Filesystem::removeDir(self::$sut . '/link');

    $this->assertSame([], File::scandir(self::$sut, [], TRUE));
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

    Filesystem::removeFile($file);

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
          ErrorHandler::handle($severity, 'The message.', '/path/to/file.php', 12);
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

      $this->assertFalse(ErrorHandler::handle($severity, 'The message.', '/path/to/file.php', 12));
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
    $files = Files::all();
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

  #[DataProvider('dataProviderIsTemplatePath')]
  public function testIsTemplatePath(string $path, bool $is_dir, bool $expected): void {
    $rules = Gitignore::rules("/build\n/.env\n");

    $this->assertSame($expected, Files::isTemplatePath($path, $is_dir, $rules));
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
    yield 'scaffold file' => ['RELEASING.md', FALSE, FALSE];
    yield 'scaffold file below the root' => ['docs/RELEASING.md', FALSE, TRUE];
    yield 'licence file' => ['LICENSE', FALSE, TRUE];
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
      // name, which 'Files::scaffoldPaths()' leaves in the template.
      if (preg_match('#^/(\S+?)\s+export-ignore$#', $line, $matches) === 1) {
        $ignored[] = $matches[1];
      }
    }

    $expected = Files::scaffoldPaths();
    sort($expected);
    sort($ignored);

    $this->assertSame($expected, $ignored, 'The root .gitattributes marks every template-only path export-ignore, anchored at the root, and nothing else, so a release archive holds only what a project keeps.');
  }

  #[DataProvider('dataProviderIsGitignored')]
  public function testIsGitignored(string $gitignore, string $path, bool $is_dir, bool $expected): void {
    $this->assertSame($expected, Gitignore::isIgnored($path, $is_dir, Gitignore::rules($gitignore)));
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
    $rules = Gitignore::rules(File::read(self::rootDir() . '/.gitignore'));

    $this->assertSame($expected, Gitignore::isIgnored($path, $is_dir, $rules));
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

    Files::replace($needle, $replacement);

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

    Files::removeLinesStartingWith($token);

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

    Files::removeBlocks($token);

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
      '.eddy/installer/install.php',
    ];

    yield 'file named like the installer at the root' => [
      "before\n#;< META\ncode('#;');\n#;> META\nafter\n",
      'META',
      "before\nafter\n",
      'install.php',
    ];
  }

  /**
   * @param array<int, string> $lines
   * @param array<int, bool> $removed
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderRemoveLines')]
  public function testRemoveLines(array $lines, array $removed, array $expected): void {
    $this->assertSame($expected, Files::removeLines($lines, $removed));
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

    Files::uncommentLine($file, $start_string);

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

  #[DoesNotPerformAssertions]
  public function testUncommentLineMissingFile(): void {
    Files::uncommentLine(self::$sut . '/nonexistent', 'test');
  }

  #[DataProvider('dataProviderRemoveSpecialComments')]
  public function testRemoveSpecialComments(string $content, string $expected, string $file = 'file.txt'): void {
    chdir(self::$sut);
    File::dump(self::$sut . '/' . $file, $content);

    Files::removeMarkerLines();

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
      '.eddy/installer/install.php',
    ];

    yield 'file named like the installer at the root' => [
      "before\n#;< META\ncode('#;');\n#;> META\nafter\n",
      "before\nafter\n",
      'install.php',
    ];
  }

  /**
   * @param array<string> $tools_remove
   * @param array<string> $expected
   */
  #[DataProvider('dataProviderAddDependentTools')]
  public function testAddDependentTools(array $tools_remove, array $expected): void {
    $this->assertSame($expected, Tools::withDependents($tools_remove));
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

    ToolsStep::removeTools($tools_remove);

    $this->assertSame($expected, File::read('file.txt'));
  }

  public static function dataProviderRemoveTools(): \Iterator {
    yield 'unknown tool' => [['unknown'], "start\n#;< DEV_PHPCS\nphpcs\n#;> DEV_PHPCS\nend\n"];
    yield 'unknown and known tools' => [['unknown', 'phpcs'], "start\nend\n"];
  }

  /**
   * @param array<int, mixed> $allow
   * @param array<string> $commands
   * @param array<int, mixed> $expected
   */
  #[DataProvider('dataProviderRemoveClaudeSettingsCommands')]
  public function testRemoveClaudeSettingsCommands(array $allow, array $commands, array $expected): void {
    chdir(self::$sut);
    File::dump('.claude/settings.json', (string) json_encode(['permissions' => ['allow' => $allow, 'deny' => []]]));

    ClaudeSettings::removeCommands($commands);

    $this->assertSame(['permissions' => ['allow' => $expected, 'deny' => []]], json_decode(File::read('.claude/settings.json'), TRUE));
  }

  public static function dataProviderRemoveClaudeSettingsCommands(): \Iterator {
    $allow = ['Bash(ahoy lint)', 'Bash(ahoy lint-sdc)', 'Bash(make lint-sdc)', 'Bash(make lint-sdc:*)', 'Bash(ahoy lint-sdc --verbose)', 'Bash(make lint-sdc-extra)', 'Bash(make:*)', 'Bash(git lint-sdc)', 'Read(lint-sdc)'];

    yield 'no command' => [$allow, [], $allow];
    yield 'command of both wrappers' => [$allow, ['lint-sdc'], ['Bash(ahoy lint)', 'Bash(make lint-sdc-extra)', 'Bash(make:*)', 'Bash(git lint-sdc)', 'Read(lint-sdc)']];
    yield 'several commands' => [['Bash(ahoy test)', 'Bash(ahoy test-unit)', 'Bash(make test-kernel)', 'Bash(make test-functional)'], ['test-unit', 'test-kernel'], ['Bash(ahoy test)', 'Bash(make test-functional)']];
    yield 'unknown command' => [$allow, ['unknown'], $allow];
    yield 'non-string permission' => [[42, 'Bash(ahoy lint-sdc)'], ['lint-sdc'], [42]];
  }

  public function testRemoveClaudeSettingsCommandsSkipsMissingFile(): void {
    chdir(self::$sut);

    ClaudeSettings::removeCommands(['lint-sdc']);

    $this->assertFileDoesNotExist(self::$sut . '/.claude/settings.json');
  }

  /**
   * The 'commands' of each tool in 'Tools::specs()' are the commands that its
   * blocks define in the template wrappers, so a removed tool takes the
   * permissions of exactly those commands.
   */
  public function testToolSpecsCommandsMatchWrapperBlocks(): void {
    $ahoy = File::read(self::rootDir() . '/.ahoy.yml');
    $makefile = File::read(self::rootDir() . '/Makefile');

    foreach (Tools::specs() as $tool => $spec) {
      $expected = $spec['commands'] ?? [];
      sort($expected);

      $ahoy_block = self::tokenBlocks($ahoy, $spec['token']);
      preg_match_all('/^  ([a-z][\w-]*):\s*$/m', $ahoy_block, $names);
      preg_match_all('/^    aliases: \[(.+)\]$/m', $ahoy_block, $aliases);
      $ahoy_commands = [...$names[1], ...array_merge(...array_map(static fn(string $list): array => explode(', ', $list), $aliases[1]))];
      sort($ahoy_commands);
      $this->assertSame($expected, $ahoy_commands, sprintf('The commands of "%s" in Tools::specs() differ from its blocks in .ahoy.yml.', $tool));

      preg_match_all('/^TARGETS \+= (.+)$/m', self::tokenBlocks($makefile, $spec['token']), $targets);
      $make_commands = array_merge(...array_map(static fn(string $list): array => explode(' ', $list), $targets[1]));
      sort($make_commands);
      $this->assertSame($expected, $make_commands, sprintf('The commands of "%s" in Tools::specs() differ from its TARGETS in the Makefile.', $tool));
    }
  }

  /**
   * Join the content of every block of a token.
   *
   * @param string $content
   *   The file content.
   * @param string $token
   *   The token, such as 'DEV_SDC'.
   *
   * @return string
   *   The lines inside the blocks, without the marker lines.
   */
  protected static function tokenBlocks(string $content, string $token): string {
    preg_match_all('/^[^\n]*#;< ' . preg_quote($token, '/') . '\n(.*?)^[^\n]*#;> ' . preg_quote($token, '/') . '$/ms', $content, $matches);

    return implode('', $matches[1]);
  }

  /**
   * @param array<string> $languages
   */
  #[DataProvider('dataProviderQualityToolsNote')]
  public function testQualityToolsNote(array $languages, string $expected): void {
    $this->assertSame($expected, ToolsStep::qualityToolsNote($languages));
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

    $this->assertSame(1, substr_count($agents, ToolsStep::qualityToolsNote(['PHP', 'JavaScript'])), 'AGENTS.md does not hold the quality tools note for PHP and JavaScript exactly once.');
  }

  /**
   * @param array<string> $drupal_versions
   * @param array<string> $command_wrapper
   */
  #[DataProvider('dataProviderProcessValidation')]
  public function testProcessValidation(string $name, string $machine_name, string $type, array $drupal_versions, array $command_wrapper, string $expected_message): void {
    $this->expectException(\Exception::class);
    $this->expectExceptionMessage($expected_message);
    Installation::run(new InstallSettings($name, $machine_name, $type, $drupal_versions, $command_wrapper, [], FALSE, FALSE));
  }

  public static function dataProviderProcessValidation(): \Iterator {
    yield 'empty name' => ['', 'machine', 'module', ['11', '12'], ['ahoy'], 'Name is required.'];
    yield 'empty machine name' => ['Name', '', 'module', ['11', '12'], ['ahoy'], 'Machine name is required.'];
    yield 'machine name with hyphen' => ['Name', 'my-name', 'module', ['11', '12'], ['ahoy'], 'Machine name must start with a lowercase letter'];
    yield 'machine name with uppercase' => ['Name', 'MyName', 'module', ['11', '12'], ['ahoy'], 'Machine name must start with a lowercase letter'];
    yield 'machine name starting with digit' => ['Name', '1name', 'module', ['11', '12'], ['ahoy'], 'Machine name must start with a lowercase letter'];
    yield 'machine name with special char' => ['Name', 'name!', 'module', ['11', '12'], ['ahoy'], 'Machine name must start with a lowercase letter'];
    yield 'empty type' => ['Name', 'machine', '', ['11', '12'], ['ahoy'], 'Type is required.'];
    yield 'unsupported type' => ['Name', 'machine', 'profile', ['11', '12'], ['ahoy'], 'Unsupported extension type: profile.'];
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
