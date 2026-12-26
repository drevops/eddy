<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Installer\Installation;
use DrevOps\Eddy\Installer\InstallSettings;
use DrevOps\Eddy\Installer\Options\Tools;
use DrevOps\Eddy\Installer\Tests\Traits\GitTrait;
use DrevOps\Eddy\Installer\Update\Discovery;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests the discovery of the answers that a project holds.
 */
final class DiscoveryTest extends UnitTestCase {

  use GitTrait;

  protected function setUp(): void {
    parent::setUp();
    chdir(self::$sut);
    self::envUnsetPrefix('INSTALL_');
  }

  /**
   * @param array<int, string> $files
   */
  #[DataProvider('dataProviderIsProject')]
  public function testIsProject(array $files, bool $expected): void {
    self::dumpFiles(array_fill_keys($files, ''));

    $this->assertSame($expected, Discovery::isProject());
  }

  public static function dataProviderIsProject(): \Iterator {
    yield 'project' => [['scripts/eddy-tooling', 'acme.info.yml'], TRUE];
    yield '4.x project' => [['.devtools/assemble', 'acme.info.yml'], TRUE];
    yield 'project named as the template' => [['scripts/eddy-tooling', 'your_extension.info.yml'], TRUE];
    yield 'template' => [['scripts/eddy-tooling', 'your_extension.info.yml', 'README.dist.md'], FALSE];
    yield 'no tooling' => [['acme.info.yml'], FALSE];
    yield 'no info file' => [['scripts/eddy-tooling'], FALSE];
    yield 'info file below the root' => [['scripts/eddy-tooling', 'modules/acme/acme.info.yml'], FALSE];
    yield 'empty directory' => [[], FALSE];
  }

  public function testAnswersRefuseUnsupportedType(): void {
    self::dumpFiles(['blue_heron.info.yml' => "name: Blue Heron\ntype: profile\n"]);

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('Eddy does not support the type "profile" that blue_heron.info.yml names.');

    Discovery::answers();
  }

  #[DataProvider('dataProviderAnswersFromInfoFile')]
  public function testAnswersFromInfoFile(string $info, ?string $expected_name, ?string $expected_type): void {
    self::dumpFiles(['blue_heron.info.yml' => $info]);

    $answers = Discovery::answers();

    $this->assertSame('blue_heron', $answers->machineName);
    $this->assertSame($expected_name, $answers->name);
    $this->assertSame($expected_type, $answers->type);
  }

  public static function dataProviderAnswersFromInfoFile(): \Iterator {
    yield 'module' => ["name: Blue Heron\ntype: module\n", 'Blue Heron', 'module'];
    yield 'theme' => ["name: Blue Heron\ntype: theme\n", 'Blue Heron', 'theme'];
    yield 'quoted' => ["name: 'Blue: Heron'\ntype: \"module\"\n", 'Blue: Heron', 'module'];
    yield 'quoted keys' => ["\"name\": \"Blue Heron\"\n'type' : theme\n", 'Blue Heron', 'theme'];
    yield 'nested quoted keys only' => ["extra:\n  \"name\": Other\n  \"type\": theme\n", NULL, NULL];
    yield 'trailing comment' => ["name: Blue Heron # The bird.\ntype: module # Not a theme.\n", 'Blue Heron', 'module'];
    yield 'nested keys only' => ["extra:\n  name: Other\n  type: theme\n", NULL, NULL];
    yield 'empty values' => ["name:\ntype:\n", NULL, NULL];
  }

  /**
   * @param array<int, string> $files
   */
  #[DataProvider('dataProviderAnswersRequireSingleInfoFile')]
  public function testAnswersRequireSingleInfoFile(array $files, string $expected): void {
    self::dumpFiles(array_fill_keys($files, ''));

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage($expected);

    Discovery::answers();
  }

  public static function dataProviderAnswersRequireSingleInfoFile(): \Iterator {
    yield 'none' => [[], 'Expected 1 .info.yml file in the project root, found 0.'];
    yield 'several' => [['a.info.yml', 'b.info.yml'], 'Expected 1 .info.yml file in the project root, found 2: a.info.yml, b.info.yml.'];
  }

  /**
   * @param array<string, string> $files
   */
  #[DataProvider('dataProviderAnswersSwitches')]
  public function testAnswersSwitches(array $files, bool $expected_examples, bool $expected_devcontainer, bool $expected_agents): void {
    self::dumpFiles(['acme.info.yml' => ''] + $files);

    $answers = Discovery::answers();

    $this->assertSame($expected_examples, $answers->examples);
    $this->assertSame($expected_devcontainer, $answers->devcontainer);
    $this->assertSame($expected_agents, $answers->agents);
  }

  public static function dataProviderAnswersSwitches(): \Iterator {
    yield 'none' => [[], FALSE, FALSE, FALSE];
    yield '1 example script' => [['scripts/start-example.sh' => ''], TRUE, FALSE, FALSE];
    yield 'script of the project' => [['scripts/start-queue.sh' => ''], FALSE, FALSE, FALSE];
    yield 'dev container' => [['.devcontainer/devcontainer.json' => '{}'], FALSE, TRUE, FALSE];
    yield 'agent files' => [['AGENTS.md' => ''], FALSE, FALSE, TRUE];
  }

  /**
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderDrupalVersions')]
  public function testDrupalVersions(string $workflow, array $expected): void {
    self::dumpFiles(['.github/workflows/test.yml' => $workflow]);

    $this->assertSame($expected, Discovery::drupalVersions());
  }

  public static function dataProviderDrupalVersions(): \Iterator {
    yield 'major' => ["          - drupal-version: 11\n", ['11']];
    yield 'full version' => ["            drupal-version: '11.1.0'\n", ['11']];
    yield 'beta' => ["            drupal-version: \"12@beta\"\n", ['12']];
    yield 'several, repeated and out of order' => ["- drupal-version: 12\n- drupal-version: 11\n- drupal-version: 11.4.0\n", ['11', '12']];
    yield 'unsupported major' => ["- drupal-version: '10'\n- drupal-version: 11\n", ['10', '11']];
    yield 'expression' => ["        drupal-version: \${{ matrix.drupal-version }}\n", []];
    yield 'comment' => ["# drupal-version: 11\n", []];
    yield 'no version' => ["jobs:\n", []];
  }

  public function testDrupalVersionsWithoutWorkflow(): void {
    $this->assertSame([], Discovery::drupalVersions());
  }

  /**
   * @param array<int, string> $files
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderCommandWrappers')]
  public function testCommandWrappers(array $files, array $expected): void {
    self::dumpFiles(array_fill_keys($files, ''));

    $this->assertSame($expected, Discovery::commandWrappers());
  }

  public static function dataProviderCommandWrappers(): \Iterator {
    yield 'none' => [[], []];
    yield 'ahoy' => [['.ahoy.yml'], ['ahoy']];
    yield 'makefile' => [['Makefile'], ['makefile']];
    yield 'both' => [['Makefile', '.ahoy.yml'], ['ahoy', 'makefile']];
  }

  /**
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderTools')]
  public function testTools(string $file, string $content, array $expected): void {
    self::dumpFiles([$file => $content]);

    $this->assertSame($expected, Discovery::tools());
  }

  public static function dataProviderTools(): \Iterator {
    $workflow = '.github/workflows/test.yml';

    // The files that projects of earlier releases hold.
    yield 'phpcs file' => ['phpcs.xml', '', ['phpcs']];
    yield 'phpstan file' => ['phpstan.neon', '', ['phpstan']];
    yield 'rector file' => ['rector.php', '', ['rector']];
    yield 'twigcs file' => ['.twig-cs-fixer.php', '', ['twigcs']];
    yield 'twigstan file' => ['twigstan.php', '', ['twigstan']];
    yield 'sdc_devel package' => ['composer.dev.json', '{"require-dev": {"drupal/sdc_devel": "^1"}}', ['sdc_devel']];
    yield 'eslint file' => ['.eslintrc.json', '', ['eslint']];
    yield 'eslint flat file' => ['eslint.config.mjs', '', ['eslint']];
    yield 'stylelint file' => ['.stylelintrc.js', '', ['stylelint']];
    yield 'cspell file' => ['.cspell.json', '', ['cspell']];
    yield 'jest file' => ['jest.config.js', '', ['jest']];
    yield 'phpunit file' => ['phpunit.xml', '', ['phpunit']];

    // The steps of the workflow.
    yield 'phpcs step' => [$workflow, "      - name: Lint code with PHPCS\n", ['phpcs']];
    yield 'step with its name after another key' => [$workflow, "      - run: phpcs\n        name: Lint code with PHPCS\n", ['phpcs']];
    yield 'phpstan step' => [$workflow, "      - name: Lint code with PHPStan\n", ['phpstan']];
    yield 'rector step' => [$workflow, "      - name: Lint code with Rector\n", ['rector']];
    yield 'twigcs step' => [$workflow, "      - name: Lint code with Twig CS Fixer\n", ['twigcs']];
    yield 'twigstan step' => [$workflow, "      - name: Lint code with TwigStan\n", ['twigstan']];
    yield 'sdc_devel step' => [$workflow, "      - name: Validate Single Directory Components\n", ['sdc_devel']];
    yield 'composer_normalize step' => [$workflow, "      - name: Lint composer.json with Composer Normalize\n", ['composer_normalize']];
    yield 'cspell step' => [$workflow, "      - name: 'Lint code with CSpell'\n", ['cspell']];
    yield 'jest step' => [$workflow, "      - name: Run JavaScript tests\n", ['jest']];
    yield 'phpunit step' => [$workflow, "      - name: Run tests\n", ['phpunit']];
    yield 'other step' => [$workflow, "      - name: Run tests of another tool\n", []];

    // The lines of the contribution guide.
    yield 'eslint line' => ['CONTRIBUTING.md', "- ESLint checks JavaScript code.\n", ['eslint']];
    yield 'eslint line of an earlier release' => ['CONTRIBUTING.md', "- JavaScript code analysis with ESLint.\n", ['eslint']];
    yield 'stylelint line' => ['CONTRIBUTING.md', "- Stylelint checks CSS code.\n", ['stylelint']];
    yield 'stylelint line of an earlier release' => ['CONTRIBUTING.md', "- CSS code analysis with Stylelint.\n", ['stylelint']];
    yield 'other line' => ['CONTRIBUTING.md', "We use ESLint and Stylelint.\n", []];

    // The files that every release ships with the tool.
    yield 'functional_javascript' => ['tests/src/FunctionalJavascript/SmokeTest.php', '', ['functional_javascript']];
    yield 'renovate' => ['renovate.json', '{}', ['renovate']];
    yield 'audit' => ['.github/workflows/audit.yml', '', ['audit']];
    yield 'release_drafter' => ['.github/workflows/draft-release-notes.yml', '', ['release_drafter']];
    yield 'assign_author' => ['.github/workflows/assign-author.yml', '', ['assign_author']];
    yield 'pr_template' => ['.github/PULL_REQUEST_TEMPLATE.md', '', ['pr_template']];

    yield 'none' => ['README.md', '', []];
    yield 'invalid composer.dev.json' => ['composer.dev.json', '{', []];
    yield 'composer.dev.json without packages' => ['composer.dev.json', '{"require-dev": "none"}', []];
  }

  public function testToolsMarksCoverEveryTool(): void {
    $this->assertSame(array_keys(Tools::options()), array_keys(Tools::marks()));
  }

  #[DataProvider('dataProviderRenovateAutomerge')]
  public function testRenovateAutomerge(?string $content, ?bool $expected): void {
    self::dumpFiles($content === NULL ? [] : ['renovate.json' => $content]);

    $this->assertSame($expected, Discovery::renovateAutomerge());
  }

  public static function dataProviderRenovateAutomerge(): \Iterator {
    yield 'on' => ['{"automerge": true}', TRUE];
    yield 'off' => ['{"automerge": false}', FALSE];
    yield 'nested only' => ['{"lockFileMaintenance": {"automerge": false}}', FALSE];
    yield 'not a boolean' => ['{"automerge": "yes"}', FALSE];
    yield 'comments' => ["{\n  // Off.\n  \"automerge\": false\n}", FALSE];
    yield 'no file' => [NULL, NULL];
  }

  #[DataProvider('dataProviderRenovateMinimumReleaseAge')]
  public function testRenovateMinimumReleaseAge(?string $content, ?string $expected): void {
    self::dumpFiles($content === NULL ? [] : ['renovate.json' => $content]);

    $this->assertSame($expected, Discovery::renovateMinimumReleaseAge());
  }

  public static function dataProviderRenovateMinimumReleaseAge(): \Iterator {
    yield 'age' => ['{"minimumReleaseAge": "3 days"}', '3 days'];
    yield 'abbreviated' => ['{"minimumReleaseAge": "7d"}', '7d'];
    yield 'missing' => ['{"automerge": true}', NULL];
    yield 'null' => ['{"minimumReleaseAge": null}', NULL];
    yield 'not a string' => ['{"minimumReleaseAge": 3}', NULL];
    yield 'not a duration' => ['{"minimumReleaseAge": "soon"}', NULL];
    yield 'no file' => [NULL, NULL];
  }

  #[DataProvider('dataProviderSecurityEmail')]
  public function testSecurityEmail(?string $content, ?string $expected): void {
    self::dumpFiles($content === NULL ? [] : ['SECURITY.md' => $content]);

    $this->assertSame($expected, Discovery::securityEmail());
  }

  public static function dataProviderSecurityEmail(): \Iterator {
    yield 'email line' => ["- Otherwise, use GitHub.\n- Or email security@example.com.\n\nInclude the steps.\n", 'security@example.com'];
    yield 'Windows line endings' => ["- Or email security@example.com.\r\n", 'security@example.com'];
    yield 'no email line' => ["- Otherwise, use GitHub.\n", NULL];
    yield 'address in other text' => ["Write to security@example.com.\n", NULL];
    yield 'not an address' => ["- Or email us.\n", NULL];
    yield 'no file' => [NULL, NULL];
  }

  /**
   * @param array<int, string> $subjects
   */
  #[DataProvider('dataProviderInstalledVersion')]
  public function testInstalledVersion(array $subjects, ?string $composer_dev, ?string $override, ?string $expected): void {
    self::gitInit(self::$sut);

    foreach ($subjects as $subject) {
      self::gitRun(self::$sut, ['commit', '--quiet', '--allow-empty', '-m', $subject]);
    }

    if ($composer_dev !== NULL) {
      self::dumpFiles(['composer.dev.json' => $composer_dev]);
    }

    if ($override !== NULL) {
      self::envSet('INSTALL_INSTALLED_VERSION', $override);
    }

    $this->assertSame($expected, Discovery::installedVersion());
  }

  public static function dataProviderInstalledVersion(): \Iterator {
    $composer_dev = '{"extra": {"eddy": {"version": "5.0.0"}}}';

    yield 'newest commit' => [['Updated scaffold to 5.2.0.', 'Updated scaffold to 5.3.1.', 'Added a service.'], NULL, NULL, '5.3.1'];
    yield 'commit of a merged pull request' => [['[ABC-1] Updated scaffold to v5.3.1. (#12)'], NULL, NULL, '5.3.1'];
    yield 'commit that names Eddy and the tooling' => [['Updated scaffold to Eddy 5.3.1 with tooling 1.5.4. (#12)'], NULL, NULL, '5.3.1'];
    yield 'commit that names Eddy and a prefixed version' => [['Updated scaffold to Eddy v5.3.1.'], NULL, NULL, '5.3.1'];
    yield 'commit that names Eddy after one that does not' => [['Updated scaffold to 5.2.0.', 'Updated scaffold to Eddy 5.3.1.'], NULL, NULL, '5.3.1'];
    yield 'commit that names only the tooling' => [['Updated scaffold to tooling 1.5.4.'], NULL, NULL, NULL];
    yield 'pre-release' => [['Updated scaffold to 5.3.0-rc.1.'], NULL, NULL, '5.3.0-rc.1'];
    yield 'commit before composer.dev.json' => [['Updated scaffold to 5.3.1.'], $composer_dev, NULL, '5.3.1'];
    yield 'commit that names a commit after a tag' => [['Updated scaffold to 5.3.1.', 'Updated scaffold to 5.3.1-2-g1a2b3c4.'], NULL, NULL, '5.3.1'];
    yield 'only a commit after a tag' => [['Updated scaffold to 5.3.1-2-g1a2b3c4.'], NULL, NULL, NULL];
    yield 'commit without a version' => [['Updated scaffold to the latest release.'], NULL, NULL, NULL];
    yield 'commit without a version after one with it' => [['Updated scaffold to 5.2.0.', 'Updated scaffold to the latest release.'], NULL, NULL, NULL];
    yield 'commit without a version before composer.dev.json' => [['Updated scaffold to 5.2.0.', 'Updated scaffold to the latest release.'], $composer_dev, NULL, '5.0.0'];
    yield 'commit that names the update in its body' => [['Updated scaffold to 5.3.1.', "Added a service.\n\nUpdated scaffold to the latest release."], NULL, NULL, '5.3.1'];
    yield 'composer.dev.json' => [['Initial commit.'], $composer_dev, NULL, '5.0.0'];
    yield 'composer.dev.json without a version' => [['Initial commit.'], '{"extra": {"eddy": "5.0.0"}}', NULL, NULL];
    yield 'composer.dev.json with a branch' => [['Initial commit.'], '{"extra": {"eddy": {"version": "main"}}}', NULL, NULL];
    yield 'variable' => [['Updated scaffold to 5.3.1.'], $composer_dev, '5.1.0', '5.1.0'];
    yield 'no evidence' => [['Initial commit.'], NULL, NULL, NULL];
    yield 'no commit' => [[], NULL, NULL, NULL];
  }

  public function testInstalledVersionInvalid(): void {
    self::envSet('INSTALL_INSTALLED_VERSION', 'latest');

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('Invalid installed version: "latest". Use a release such as 5.6.0.');

    Discovery::installedVersion();
  }

  /**
   * Install a project, then discover the answers it was installed with.
   *
   * @param array<string, mixed> $answers
   */
  #[DataProvider('dataProviderAnswersOfInstalledProject')]
  public function testAnswersOfInstalledProject(array $answers): void {
    self::locationsCopy(self::rootDir(), self::$sut, [], ['.idea', '.logs', '.phpunit.cache', '.artifacts', 'build', '.eddy']);
    $settings = InstallSettings::fromAnswers($answers + ['remove_self' => FALSE], ['1.x'], NULL);

    foreach (Installation::steps() as $step) {
      $step->run($settings);
    }

    $discovered = Discovery::answers();

    $this->assertTrue(Discovery::isProject());
    $this->assertSame($answers, [
      'name' => $discovered->name,
      'machine_name' => $discovered->machineName,
      'type' => $discovered->type,
      'drupal_version' => $discovered->drupalVersions,
      'command_wrapper' => $discovered->commandWrapper,
      'tools' => $discovered->tools,
      'renovate_automerge' => $discovered->renovateAutomerge,
      'examples' => $discovered->examples,
      'devcontainer' => $discovered->devcontainer,
      'agents' => $discovered->agents,
      'renovate_minimum_release_age' => $discovered->renovateMinimumReleaseAge,
      'security_email' => $discovered->securityEmail,
    ]);
  }

  public static function dataProviderAnswersOfInstalledProject(): \Iterator {
    $answers = [
      'name' => 'Blue Heron',
      'machine_name' => 'blue_heron',
      'type' => 'module',
      'drupal_version' => ['11', '12'],
      'command_wrapper' => ['ahoy', 'makefile'],
      'tools' => array_keys(Tools::options()),
      'renovate_automerge' => TRUE,
      'examples' => TRUE,
      'devcontainer' => TRUE,
      'agents' => TRUE,
      'renovate_minimum_release_age' => '3 days',
      'security_email' => 'alexskrypnyk@yourproject.com',
    ];

    yield 'everything' => [$answers];

    yield 'nothing' => [
      array_replace($answers, ['drupal_version' => ['12'], 'command_wrapper' => [], 'tools' => [], 'renovate_automerge' => NULL, 'examples' => FALSE, 'devcontainer' => FALSE, 'agents' => FALSE, 'renovate_minimum_release_age' => NULL, 'security_email' => NULL]),
    ];

    yield 'theme without automerge' => [array_replace($answers, ['type' => 'theme', 'drupal_version' => ['11'], 'command_wrapper' => ['ahoy'], 'renovate_automerge' => FALSE])];

    // Each tool is in 1 of the 2 sets, so a mark that another tool leaves
    // behind shows up.
    yield 'first half of the tools' => [array_replace($answers, ['tools' => ['phpcs', 'rector', 'sdc_devel', 'eslint', 'cspell', 'phpunit', 'functional_javascript', 'audit', 'assign_author'], 'renovate_automerge' => NULL, 'renovate_minimum_release_age' => NULL])];
    yield 'second half of the tools' => [array_replace($answers, ['tools' => ['phpstan', 'twigcs', 'twigstan', 'composer_normalize', 'stylelint', 'jest', 'renovate', 'release_drafter', 'pr_template']])];
  }

  /**
   * Write files into the current directory.
   *
   * @param array<string, string> $files
   *   The content of each file, keyed by path.
   */
  protected static function dumpFiles(array $files): void {
    foreach ($files as $file => $content) {
      File::dump(self::$sut . '/' . $file, $content);
    }
  }

}
