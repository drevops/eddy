<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

use function main;

/**
 * Tests the installation flow of 'install.php' with answers in the environment.
 *
 * Prompty takes an answer from its 'INSTALL_' variable without reading input,
 * and changes the terminal settings only when STDIN is a terminal. A child
 * process reads STDIN from a closed pipe, so every test runs in its own
 * process, where an unanswered prompt takes its default.
 *
 * 'INSTALL_REMOVE_SELF' is always 'false': '__FILE__' inside 'install.php'
 * resolves to the repository copy, which 'true' would delete.
 */
#[RunTestsInSeparateProcesses]
#[Group('p0')]
final class InstallMainTest extends UnitTestCase {

  protected function setUp(): void {
    parent::setUp();
    self::envSet('SCRIPT_RUN_SKIP', '1');
    require_once self::rootDir() . '/install.php';
    self::locationsCopy(self::rootDir(), self::$sut, [], ['.idea', '.logs', '.phpunit.cache', '.artifacts', 'build']);
    chdir(self::$sut);
    self::envUnsetPrefix('INSTALL_');
  }

  /**
   * @param array<string, string> $answers
   *   The answers that replace the defaults, keyed by prompt.
   * @param array<string> $expected_present
   *   The paths expected to exist.
   * @param array<string> $expected_absent
   *   The paths expected not to exist.
   * @param array<string> $expected_output
   *   The text expected in the output, such as the result line of a step.
   */
  #[DataProvider('dataProviderMain')]
  public function testMain(array $answers, array $expected_present, array $expected_absent, array $expected_output): void {
    self::envSetMultiple(self::answers($answers));

    $output = $this->capture(fn() => $this->assertSame(0, main(['install.php'])));

    $this->assertStringContainsString('Eddy - Drupal extension scaffold', $output);

    foreach ($expected_output as $text) {
      $this->assertStringContainsString($text, $output);
    }

    foreach ($expected_present as $path) {
      $this->assertFileExists(self::$sut . '/' . $path);
    }

    foreach ($expected_absent as $path) {
      $this->assertFileDoesNotExist(self::$sut . '/' . $path);
    }
  }

  public static function dataProviderMain(): \Iterator {
    yield 'default answers' => [
      [],
      ['acme_widgets.info.yml', 'acme_widgets.module', '.ahoy.yml', 'scripts/eddy-tooling', 'install.php'],
      ['your_extension.info.yml', 'Makefile', 'composer.dev.json', 'phpunit.d10.xml', 'phpstan.neon', 'package.json', '.cspell.json', 'scripts/assemble-example.sh'],
      ['Drupal 11', 'Kept Ahoy', 'Kept every tool', 'Left the dev dependencies and the tool configuration to the tooling', 'Named the module acme_widgets', 'Removed the example scripts', '2. Build: ahoy build', 'Acme Widgets (acme_widgets) is ready.'],
    ];
    yield 'machine name derived from an empty answer' => [
      ['machine_name' => ''],
      ['acme_widgets.info.yml'],
      ['my_extension.info.yml'],
      ['Named the module acme_widgets', 'Acme Widgets (acme_widgets) is ready.'],
    ];
    yield 'theme with tools removed' => [
      ['machine_name' => 'acme_theme', 'type' => 'theme', 'drupal_version' => '10,11', 'command_wrapper' => 'makefile', 'tools' => 'phpcs,phpunit'],
      ['acme_theme.info.yml', 'acme_theme.theme', 'Makefile'],
      ['acme_theme.module', '.ahoy.yml', 'composer.dev.json', 'phpcs.xml', 'phpunit.xml', 'phpunit.d10.xml', 'phpstan.neon', 'rector.php'],
      ['Drupal 10 and Drupal 11', 'Kept Makefile', 'Removed PHPStan, Rector, Twig CS Fixer', 'Named the theme acme_theme', '2. Build: make build'],
    ];
    yield 'no command wrapper' => [
      ['command_wrapper' => ''],
      ['acme_widgets.info.yml'],
      ['.ahoy.yml', 'Makefile'],
      ['No command wrapper, so the commands run directly', '2. Build and check: follow the commands in CONTRIBUTING.md'],
    ];
    yield 'kept examples' => [
      ['examples' => 'true'],
      ['scripts/assemble-example.sh', 'scripts/provision-example.sh', 'scripts/start-example.sh', 'scripts/stop-example.sh'],
      [],
      ['Acme Widgets (acme_widgets) is ready.'],
    ];
    yield 'dev container' => [
      ['devcontainer' => 'true'],
      ['.devcontainer/devcontainer.json'],
      [],
      ['Added the dev container'],
    ];
    yield 'no dev container' => [
      [],
      [],
      ['.devcontainer'],
      ['No dev container'],
    ];
    yield 'agent files' => [
      [],
      ['AGENTS.md', 'CLAUDE.md', '.claude/settings.json'],
      [],
      ['Kept the agent files'],
    ];
    yield 'no agent files' => [
      ['agents' => 'false'],
      ['acme_widgets.info.yml'],
      ['AGENTS.md', 'CLAUDE.md', '.claude/settings.json'],
      ['No agent files', 'Acme Widgets (acme_widgets) is ready.'],
    ];
  }

  /**
   * @param array<string, string> $answers
   *   The answers that replace the defaults, keyed by prompt.
   * @param bool|null $expected
   *   The expected top-level 'automerge' of 'renovate.json', or NULL when the
   *   project has no 'renovate.json'.
   * @param bool $expected_prompt
   *   Whether the automerge prompt is expected in the output.
   */
  #[DataProvider('dataProviderMainRenovateAutomerge')]
  public function testMainRenovateAutomerge(array $answers, ?bool $expected, bool $expected_prompt): void {
    self::envSetMultiple(self::answers($answers));

    $output = $this->capture(fn() => $this->assertSame(0, main(['install.php'])));

    $this->assertSame($expected_prompt, str_contains($output, 'Automerge Renovate updates'), 'The automerge prompt shows only with Renovate.');

    if ($expected === NULL) {
      $this->assertFileDoesNotExist(self::$sut . '/renovate.json');

      return;
    }

    $config = json_decode(File::read(self::$sut . '/renovate.json'), TRUE);
    $this->assertIsArray($config);
    $this->assertSame($expected, $config['automerge'] ?? NULL);
  }

  public static function dataProviderMainRenovateAutomerge(): \Iterator {
    yield 'on' => [[], TRUE, TRUE];
    yield 'off' => [['renovate_automerge' => 'false'], FALSE, TRUE];
    yield 'without Renovate' => [['tools' => 'phpcs', 'renovate_automerge' => 'false'], NULL, FALSE];
  }

  public function testMainRenovateAutomergeUnanswered(): void {
    self::envSetMultiple(self::answers());
    self::envUnsetMultiple(['INSTALL_RENOVATE_AUTOMERGE']);

    $this->capture(fn() => $this->assertSame(0, main(['install.php'])));

    $config = json_decode(File::read(self::$sut . '/renovate.json'), TRUE);
    $this->assertIsArray($config);
    $this->assertTrue($config['automerge'] ?? NULL, 'Automerge defaults to on.');
  }

  public function testMainReadsBranchesAndRepository(): void {
    self::envSetMultiple(self::answers() + ['INSTALL_BRANCHES' => '2.x,3.x', 'INSTALL_GITHUB_REPOSITORY' => 'acme/widgets']);

    $output = $this->capture(fn() => $this->assertSame(0, main(['install.php'])));

    $this->assertStringContainsString('Set to 2.x and 3.x', $output);

    $workflow = File::read(self::$sut . '/.github/workflows/test.yml');
    $this->assertStringContainsString("    branches:\n      - 2.x\n      - 3.x\n", $workflow);
    $this->assertStringNotContainsString('- main', $workflow);
    $this->assertStringContainsString('https://codecov.io/gh/acme/widgets/graph/badge.svg', File::read(self::$sut . '/README.md'));
  }

  /**
   * @param array<string> $unanswered
   *   The prompts left without an answer.
   * @param array<string> $expected_present
   *   The paths expected to exist.
   * @param array<string> $expected_absent
   *   The paths expected not to exist.
   * @param array<string> $expected_output
   *   The text expected in the output, such as the result line of a step.
   */
  #[DataProvider('dataProviderMainUnanswered')]
  public function testMainUnanswered(array $unanswered, array $expected_present, array $expected_absent, array $expected_output): void {
    self::envSetMultiple(self::answers());
    self::envUnsetMultiple(array_map(static fn(string $prompt): string => 'INSTALL_' . strtoupper($prompt), $unanswered));

    $output = $this->capture(fn() => $this->assertSame(0, main(['install.php'])));

    $this->assertStringNotContainsString('Cancelled.', $output);

    foreach ($expected_output as $text) {
      $this->assertStringContainsString($text, $output);
    }

    foreach ($expected_present as $path) {
      $this->assertFileExists(self::$sut . '/' . $path);
    }

    foreach ($expected_absent as $path) {
      $this->assertFileDoesNotExist(self::$sut . '/' . $path);
    }
  }

  public static function dataProviderMainUnanswered(): \Iterator {
    yield 'proceed' => [['proceed'], ['acme_widgets.info.yml'], ['your_extension.info.yml'], ['Acme Widgets (acme_widgets) is ready.']];

    // 'remove_self' stays answered, so the repository copy is kept.
    yield 'every prompt but remove_self' => [
      ['name', 'machine_name', 'type', 'drupal_version', 'command_wrapper', 'tools', 'renovate_automerge', 'examples', 'devcontainer', 'agents', 'proceed'],
      ['my_extension.info.yml', 'my_extension.module', 'AGENTS.md', 'CLAUDE.md', '.claude/settings.json'],
      ['your_extension.info.yml', '.ahoy.yml', 'Makefile', 'phpunit.d10.xml', '.devcontainer', 'scripts/assemble-example.sh'],
      ['Drupal 12', 'No command wrapper', 'Named the module my_extension', 'No dev container', 'Kept the agent files', 'My Extension (my_extension) is ready.'],
    ];
  }

  /**
   * @param array<string, string> $answers
   *   The answers that replace the defaults, keyed by prompt.
   */
  #[DataProvider('dataProviderMainAborts')]
  public function testMainAborts(array $answers, string $expected_output): void {
    self::envSetMultiple(self::answers($answers));

    $output = $this->capture(fn() => $this->assertSame(1, main(['install.php'])));

    $this->assertStringContainsString($expected_output, $output);
    $this->assertFileExists(self::$sut . '/your_extension.info.yml', 'The project is left as it was.');
    $this->assertFileDoesNotExist(self::$sut . '/acme_widgets.info.yml');
  }

  public static function dataProviderMainAborts(): \Iterator {
    yield 'installation declined' => [['proceed' => 'false'], 'Cancelled.'];
    yield 'invalid machine name' => [['machine_name' => 'Acme-Widgets'], 'Failed.'];
  }

  /**
   * Build the 'INSTALL_' variables that answer every prompt.
   *
   * @param array<string, string> $answers
   *   The answers that replace the defaults, keyed by prompt.
   *
   * @return array<string, string>
   *   The variables, keyed by name.
   */
  protected static function answers(array $answers = []): array {
    $answers += [
      'name' => 'Acme Widgets',
      'machine_name' => 'acme_widgets',
      'type' => 'module',
      'drupal_version' => '11',
      'command_wrapper' => 'ahoy',
      'tools' => 'phpcs,phpstan,rector,twigcs,sdc_devel,eslint,stylelint,cspell,jest,phpunit,functional_javascript,renovate,audit,release_drafter,assign_author,pr_template',
      'renovate_automerge' => 'true',
      'examples' => 'false',
      'devcontainer' => 'false',
      'agents' => 'true',
      'remove_self' => 'false',
      'proceed' => 'true',
    ];

    $variables = [];

    foreach ($answers as $prompt => $answer) {
      $variables['INSTALL_' . strtoupper($prompt)] = $answer;
    }

    return $variables;
  }

}
