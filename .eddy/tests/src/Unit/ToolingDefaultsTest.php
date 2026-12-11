<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use function DrevOps\Eddy\Tooling\render_tool_config;
use function DrevOps\Eddy\Tooling\tool_specs;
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
  protected const array CONFIG_FILES = ['phpcs.xml', 'phpstan.neon', 'rector.php', '.twig-cs-fixer.php', 'phpunit.xml', 'phpunit.d10.xml'];

  public static function setUpBeforeClass(): void {
    self::envSet('SCRIPT_RUN_SKIP', '1');
    require_once self::rootDir() . '/install.php';
    parent::setUpBeforeClass();
  }

  public function testBaseManifestMatchesTemplate(): void {
    $template = json_decode(File::read(self::rootDir() . '/composer.dev.json'), TRUE);
    $base = json_decode(File::read(self::toolingDir() . '/composer.dev.json'), TRUE);
    $this->assertIsArray($template);
    $this->assertIsArray($base);

    // The tooling package, its patches and the recorded answers belong to the
    // project.
    unset($template['require-dev']['drevops/eddy-tooling'], $template['extra']['eddy'], $template['extra']['patches']);

    $this->assertSame($template, $base, 'The base manifest of the tooling differs from composer.dev.json without its project entries.');
  }

  public function testConfigFilesAreShipped(): void {
    $listed = array_merge(...array_values(array_column(tool_specs(), 'config_files')));
    $shipped = array_map(basename(...), glob(self::toolingDir() . '/config/{,.}*', GLOB_BRACE) ?: []);
    $shipped = array_values(array_diff($shipped, ['.', '..']));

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

    $this->assertSame($without_meta, File::read(self::toolingDir() . '/config/' . $file), sprintf('The tooling copy of %s differs from the template copy without its META blocks.', $file));
  }

  public static function dataProviderConfigFileMatchesTemplate(): \Iterator {
    foreach (self::CONFIG_FILES as $file) {
      yield $file => [$file];
    }
  }

  #[DataProvider('dataProviderConfigFileRendersAsBaseline')]
  public function testConfigFileRendersAsBaseline(string $file): void {
    // The baseline fixture is a module with every tool that a module starts
    // with selected.
    $tools = array_values(array_diff(array_keys(tool_specs()), ['sdc_devel']));
    $rendered = render_tool_config(File::read(self::toolingDir() . '/config/' . $file), 'module', 'force_crystal', $tools);
    $expected = File::read(self::fixturesDir() . '/install/_baseline/' . $file);

    // The installer names the selected Drupal majors in the opening comment of
    // 'phpunit.xml', and the tooling copy names every major that uses it.
    $majors = '/<!-- Drupal [\d a-z]+ PHPUnit configuration\. -->/';
    $rendered = (string) preg_replace($majors, '', $rendered);
    $expected = (string) preg_replace($majors, '', $expected);

    $this->assertSame($expected, $rendered);
  }

  public static function dataProviderConfigFileRendersAsBaseline(): \Iterator {
    foreach (self::CONFIG_FILES as $file) {
      yield $file => [$file];
    }
  }

  public function testConfigFilesUseKnownTokens(): void {
    $tokens = array_merge(['EXTENSION_MODULE', 'EXTENSION_THEME'], array_column(tool_specs(), 'token'));

    foreach (self::CONFIG_FILES as $file) {
      preg_match_all('/#;[<>] ([A-Z0-9_]+)/', File::read(self::toolingDir() . '/config/' . $file), $matches);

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

      foreach ($spec['config_files'] as $file) {
        $this->assertContains($file, $install_spec['files'], sprintf('The tooling ships %s for %s, which the installer does not remove with the tool.', $file, $tool));
      }
    }
  }

}
