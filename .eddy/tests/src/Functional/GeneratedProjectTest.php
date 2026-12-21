<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Functional;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Tests\Traits\ComposerHomeTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the projects that 'install.php' generates, through the 'make' wrapper.
 *
 * Each project bundles extensions of the other type: 1 that ships with it and
 * 1 that only its tests use. The layout follows the bundled extensions guide.
 */
#[Group('p7')]
final class GeneratedProjectTest extends ToolingTestCase {

  use ComposerHomeTrait;

  #[DataProvider('dataProviderGeneratedProject')]
  public function testGeneratedProject(string $type, string $bundled_dir, string $bundled_type, string $bundled, string $bundled_hook_file, string $bundled_test, int $tests): void {
    // A copy of the template holds no installer, so the built one runs from
    // the root of the copy.
    File::copy(self::builtInstallerPath(), self::$sut . '/install.php');
    $this->processRun('php', [self::$sut . '/install.php'], [], [
      'INSTALL_NAME' => 'Force Crystal',
      'INSTALL_MACHINE_NAME' => 'force_crystal',
      'INSTALL_TYPE' => $type,
      'INSTALL_DRUPAL_VERSION' => '11',
      'INSTALL_COMMAND_WRAPPER' => 'makefile',
      'INSTALL_TOOLS' => 'phpcs,phpstan,rector,twigcs,sdc_devel,composer_normalize,eslint,stylelint,cspell,jest,phpunit,functional_javascript,renovate',
      'INSTALL_EXAMPLES' => 'false',
      'INSTALL_DEVCONTAINER' => 'false',
      'INSTALL_REMOVE_SELF' => 'true',
      'INSTALL_PROCEED' => 'true',
    ], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertFileContainsString(self::$sut . '/force_crystal.info.yml', 'type: ' . $type);

    // The fixture holds the bundled extensions, a Kernel test that uses them,
    // a Unit and a Jest test inside the one that ships and a provision script
    // that enables it.
    File::copy(self::fixturesDir() . '/bundled/' . $type, self::$sut);

    $this->installTooling();

    foreach (['phpcs.xml', 'phpstan.neon', 'phpunit.xml', 'package.json', 'composer.dev.json'] as $file) {
      $this->assertFileDoesNotExist(self::$sut . '/' . $file, 'The tooling supplies ' . $file . '.');
    }

    $this->processRun('make', ['eject', 'phpcs.xml'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('Ejected phpcs.xml.');

    $this->processRun('make', ['info'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('Committed files:    phpcs.xml');
    $this->assertProcessAnyOutputContains('Generated files:    .cspell-project-words.txt, ');
    $this->assertProcessAnyOutputNotContains(', phpcs.xml,');
    $override = str_replace('</ruleset>', "    <exclude-pattern>*/project-override/*</exclude-pattern>\n</ruleset>", File::read(self::$sut . '/phpcs.xml'));
    File::dump(self::$sut . '/phpcs.xml', $override);

    $this->processRun('make', ['assemble'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('ASSEMBLE COMPLETE');
    $this->assertProcessAnyOutputContains('Used the project copy of phpcs.xml.');
    $this->assertSame($override, File::read(self::$sut . '/build/phpcs.xml'), 'The project copy replaces the tooling copy.');
    $this->assertFalse(is_link(self::$sut . '/build/phpcs.xml'), 'The build holds a copy of the project file.');
    $this->assertFileExists(self::$sut . '/build/phpstan.neon', 'The tooling copy serves a file that the project does not have.');

    $extension_dir = self::$sut . '/build/web/' . ($type === 'theme' ? 'themes' : 'modules') . '/custom/force_crystal';
    $other_custom_dir = self::$sut . '/build/web/' . ($type === 'theme' ? 'modules' : 'themes') . '/custom';
    $this->assertTrue(is_link($extension_dir . '/' . $bundled_dir), 'The directory of the bundled extensions is symlinked into the extension.');
    $this->assertTrue(is_link($extension_dir . '/tests'), 'The directory of the test-only extensions is symlinked into the extension.');
    $this->assertFileExists($extension_dir . '/' . $bundled_dir . '/' . $bundled . '/' . $bundled . '.info.yml');
    $this->assertTrue(File::dirIsEmpty($other_custom_dir), 'Nothing is mapped into the custom directory of the other type.');

    $this->processRun('make', ['start'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('ENVIRONMENT READY');

    $this->processRun('make', ['provision'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('PROVISION COMPLETE');

    $this->processRun('make', ['drush', '--', 'pml', '--type', $bundled_type, '--status', 'enabled', '--format', 'json'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('"' . $bundled . '"');

    $this->processRun('make', ['lint'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertLintWarningsEmpty();

    $this->processRun('make', ['test'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('OK (' . $tests . ' tests,');
    // Jest prints no file names here, so the suite count shows that the
    // bundled extension's test ran with the extension's own.
    $this->assertProcessAnyOutputContains('Test Suites: 2 passed, 2 total');

    $cobertura = self::$sut . '/.logs/coverage/phpunit/cobertura.xml';
    $this->assertFileContainsString($cobertura, $bundled_hook_file, 'The hook file of the bundled extension counts toward coverage.');
    $this->assertFileNotContainsString($cobertura, $bundled_test, 'The tests of the bundled extension are left out of coverage.');
  }

  public static function dataProviderGeneratedProject(): \Iterator {
    // The 4 tests are the Unit and the FunctionalJavascript tests, the Kernel
    // test of the bundled modules and the Unit test in a bundled module.
    yield 'theme bundling modules' => ['theme', 'modules', 'module', 'force_crystal_companion', 'force_crystal_companion.module', 'ForceCrystalCompanionUnitTest.php', 4];
    // The 20 tests are the 7 Unit, the 9 Kernel, the Functional and the
    // FunctionalJavascript tests, the Kernel test of the bundled themes and
    // the Unit test in a bundled theme.
    yield 'module bundling themes' => ['module', 'themes', 'theme', 'force_crystal_admin', 'force_crystal_admin.theme', 'ForceCrystalAdminUnitTest.php', 20];
  }

  /**
   * Assert that the last lint run printed no warning.
   *
   * A tool exits with 0 on a warning, such as Rector on a deprecated rule in
   * its configuration, so only the output shows it.
   */
  protected function assertLintWarningsEmpty(): void {
    $process = $this->processGet();
    $output = (string) preg_replace('/\e\[[0-9;]*m/', '', $process->getOutput() . "\n" . $process->getErrorOutput());

    // Rector, PHPStan and Twig CS Fixer print '[WARNING]', PHPCS prints
    // 'WARNING' in its report, and ESLint and Stylelint count the warnings in
    // their summary. A case-insensitive match would also hit the
    // '--max-warnings=0' that npm echoes.
    $warnings = preg_grep('/\bWARNINGS?\b|\b[1-9]\d* warnings?\b/', explode("\n", $output)) ?: [];

    $this->assertSame([], array_values($warnings), "Lint printed warnings:\n" . implode("\n", $warnings));
  }

  /**
   * Install the in-tree tooling as the newest release.
   *
   * 'install.php' removes '.eddy', so the generated project installs the
   * tooling from a release, as every project created from the template does.
   */
  protected function installTooling(): void {
    $constraint = self::toolingConstraint();

    if (preg_match('/\d+(?:\.\d+)*/', $constraint, $matches) !== 1) {
      $this->fail(sprintf('The tooling constraint "%s" names no version.', $constraint));
    }

    self::composerHomeWrite($matches[0], FALSE);

    $this->processRun('php', ['scripts/eddy-tooling'], [], ['COMPOSER_HOME' => self::composerHomeDir()], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('Installed drevops/eddy-tooling ' . $matches[0] . '.');
  }

}
