<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Installer\Github\GithubCommand;
use DrevOps\Eddy\Installer\Installer;
use DrevOps\Eddy\Installer\Tests\Traits\GitTrait;
use DrevOps\Eddy\Installer\Tests\Traits\GithubApiServerTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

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
final class InstallMainTest extends UnitTestCase {

  use GithubApiServerTrait;
  use GitTrait;

  protected function setUp(): void {
    parent::setUp();
    self::locationsCopy(self::rootDir(), self::$sut, [], ['.idea', '.logs', '.phpunit.cache', '.artifacts', 'build', '.eddy']);
    // No step reads '.eddy', so 1 file stands in for its hundreds and the
    // cases can still assert that the directory goes.
    File::copy(self::rootDir() . '/.eddy/CLAUDE.md', self::$sut . '/.eddy/CLAUDE.md');
    chdir(self::$sut);
    self::envUnsetPrefix('INSTALL_');
    // A token in the host environment would show the GitHub prompt.
    self::envUnset('EDDY_GITHUB_TOKEN');
  }

  protected function tearDown(): void {
    $this->githubApiStop();
    parent::tearDown();
  }

  public function testMainGithubHiddenWithoutToken(): void {
    self::envSetMultiple(self::answers());

    $output = $this->capture(fn() => $this->assertSame(0, (new Installer())->run(['install.php'])));

    $this->assertStringNotContainsString('Configure the GitHub repository', $output);
  }

  public function testMainGithubDeclined(): void {
    self::envSetMultiple(self::answers() + ['EDDY_GITHUB_TOKEN' => 'secret']);

    $output = $this->capture(fn() => $this->assertSame(0, (new Installer())->run(['install.php'])));

    $this->assertStringContainsString('Configure the GitHub repository', $output);
    $this->assertStringNotContainsString('Configuring the GitHub repository', $output);
    $this->assertStringContainsString('1. Commit: git init', $output);
  }

  public function testMainGithub(): void {
    $url = $this->githubApiStart([
      'GET repos/acme/widgets' => [200, ['private' => FALSE, 'default_branch' => '1.x']],
      'GET repos/acme/widgets/branches?per_page=1' => [200, [['name' => '1.x']]],
      'PATCH repos/acme/widgets' => [200, []],
    ]);
    self::envSetMultiple(self::answers(['github' => 'true', 'github_repository' => 'acme/widgets', 'github_settings' => 'general']) + ['EDDY_GITHUB_TOKEN' => 'secret', 'INSTALL_GITHUB_API_URL' => $url]);

    $output = $this->capture(fn() => $this->assertSame(0, (new Installer())->run(['install.php'])));

    $this->assertStringContainsString('General settings: updated allow_merge_commit', $output);
    $this->assertStringContainsString('Configured the GitHub repository', $output);
    $this->assertStringContainsString('Acme Widgets (acme_widgets) is ready.', $output);
    $this->assertStringContainsString('https://codecov.io/gh/acme/widgets/graph/badge.svg', File::read(self::$sut . '/README.md'));
    $this->assertSame(['GET repos/acme/widgets', 'GET repos/acme/widgets/branches?per_page=1', 'GET repos/acme/widgets', 'GET repos/acme/widgets/branches?per_page=1', 'PATCH repos/acme/widgets'], array_column($this->githubApiRequests(), 'key'));
  }

  public function testMainGithubFails(): void {
    $url = $this->githubApiStart(['GET repos/acme/widgets' => [500, ['message' => 'Server Error']]]);
    self::envSetMultiple(self::answers(['github' => 'true', 'github_repository' => 'acme/widgets', 'github_create' => 'false']) + ['EDDY_GITHUB_TOKEN' => 'secret', 'INSTALL_GITHUB_API_URL' => $url]);

    // An installer in an empty directory removes the project of a failed
    // install, so a failed GitHub step keeps the exit code at 0.
    $output = $this->capture(fn() => $this->assertSame(0, (new Installer())->run(['install.php'])));

    $this->assertStringContainsString('HTTP 500 Server Error', $output);
    $this->assertStringContainsString('GitHub repository setup finished with errors', $output);
    $this->assertStringContainsString('To retry, run the github command of the installer', $output);
    $this->assertStringContainsString('1. Commit: git init', $output);
    $this->assertFileExists(self::$sut . '/acme_widgets.info.yml');
  }

  public function testGithubCommand(): void {
    $enabled = ['status' => 'enabled'];
    $url = $this->githubApiStart([
      'GET repos/acme/widgets' => [200, ['private' => FALSE, 'default_branch' => '1.x', 'security_and_analysis' => ['secret_scanning' => $enabled, 'secret_scanning_push_protection' => $enabled]]],
      'GET repos/acme/widgets/branches?per_page=1' => [200, [['name' => '1.x']]],
      'GET repos/acme/widgets/vulnerability-alerts' => [204, NULL],
      'GET repos/acme/widgets/private-vulnerability-reporting' => [200, ['enabled' => TRUE]],
      'GET repos/acme/widgets/actions/permissions/workflow' => [200, ['default_workflow_permissions' => 'read']],
    ]);
    self::envSetMultiple(['EDDY_GITHUB_TOKEN' => 'secret', 'INSTALL_GITHUB_API_URL' => $url, 'INSTALL_GITHUB_REPOSITORY' => 'acme/widgets', 'INSTALL_GITHUB_SETTINGS' => 'security']);
    $files = ['README.md', 'your_extension.info.yml', '.github/workflows/test.yml'];
    $before = array_map(static fn(string $file): string => File::read(self::$sut . '/' . $file), $files);

    $output = $this->capture(fn() => $this->assertSame(0, (new Installer())->run(['install.php', 'github'])));

    $this->assertStringContainsString('Eddy - GitHub repository setup', $output);
    $this->assertStringContainsString('Workflow token: unchanged', $output);
    $this->assertStringContainsString('GitHub repository settings complete.', $output);
    $this->assertSame($before, array_map(static fn(string $file): string => File::read(self::$sut . '/' . $file), $files), 'The command leaves the project files untouched.');
  }

  public function testGithubCommandMissingRepository(): void {
    $url = $this->githubApiStart([]);
    self::envSetMultiple(['EDDY_GITHUB_TOKEN' => 'secret', 'INSTALL_GITHUB_API_URL' => $url, 'INSTALL_GITHUB_REPOSITORY' => 'acme/widgets']);

    $output = $this->capture(fn() => $this->assertSame(1, (new Installer())->run(['install.php', 'github'])));

    $this->assertStringContainsString('Create the repository', $output);
    $this->assertStringContainsString('does not exist, holds no commits', $output);
    $this->assertNotContains('POST user/repos', array_column($this->githubApiRequests(), 'key'), 'An existing project publishes nothing without an explicit answer.');
  }

  public function testGithubCommandFails(): void {
    $url = $this->githubApiStart(['GET repos/acme/widgets' => [200, ['private' => FALSE, 'default_branch' => '1.x']], 'GET repos/acme/widgets/branches?per_page=1' => [200, [['name' => '1.x']]]]);
    self::envSetMultiple(['EDDY_GITHUB_TOKEN' => 'secret', 'INSTALL_GITHUB_API_URL' => $url, 'INSTALL_GITHUB_REPOSITORY' => 'acme/widgets', 'INSTALL_GITHUB_SETTINGS' => 'immutable_releases']);

    $output = $this->capture(fn() => $this->assertSame(1, (new Installer())->run(['install.php', 'github'])));

    $this->assertStringContainsString('Immutable releases: failed', $output);
  }

  /**
   * @param array<string, array{int, mixed}> $responses
   */
  #[DataProvider('dataProviderGithubCommandDryRun')]
  public function testGithubCommandDryRun(array $responses, int $expected_code, string $expected_output, string $expected_progress): void {
    $url = $this->githubApiStart($responses + [
      'GET repos/acme/widgets/branches?per_page=1' => [200, [['name' => '1.x']]],
      'GET repos/acme/widgets/actions/permissions/workflow' => [200, ['default_workflow_permissions' => 'read']],
    ]);
    self::envSetMultiple(['EDDY_GITHUB_TOKEN' => 'secret', 'INSTALL_GITHUB_API_URL' => $url, 'INSTALL_GITHUB_REPOSITORY' => 'acme/widgets', 'INSTALL_GITHUB_SETTINGS' => 'general,security']);
    $progress = '';

    $output = $this->capture(function () use ($expected_code, &$progress): void {
      $this->assertSame($expected_code, (new GithubCommand())->run(['--dry-run'], static function (string $chunk) use (&$progress): void {
        $progress .= $chunk;
      }));
    });

    $this->assertSame($expected_output, $output, 'Only the plan lines go to stdout.');
    $this->assertStringContainsString('Eddy - GitHub repository dry run', $progress);
    $this->assertStringContainsString($expected_progress, $progress);
    $this->assertStringNotContainsString('Create the repository', $progress, 'A dry run creates nothing, so it asks nothing about creating.');
    $this->assertSame([], array_filter(array_column($this->githubApiRequests(), 'key'), static fn(mixed $key): bool => !is_string($key) || !str_starts_with($key, 'GET ')), 'A dry run sends no write.');
  }

  public static function dataProviderGithubCommandDryRun(): \Iterator {
    $enabled = ['status' => 'enabled'];
    $state = ['private' => FALSE, 'default_branch' => '1.x', 'allow_merge_commit' => FALSE, 'allow_squash_merge' => TRUE, 'allow_rebase_merge' => TRUE, 'squash_merge_commit_title' => 'PR_TITLE', 'squash_merge_commit_message' => 'BLANK', 'allow_auto_merge' => TRUE, 'allow_update_branch' => TRUE, 'delete_branch_on_merge' => TRUE, 'has_issues' => TRUE, 'has_wiki' => FALSE, 'has_projects' => FALSE, 'has_discussions' => FALSE, 'security_and_analysis' => ['secret_scanning' => $enabled, 'secret_scanning_push_protection' => $enabled]];
    $security = [
      'GET repos/acme/widgets/vulnerability-alerts' => [204, NULL],
      'GET repos/acme/widgets/private-vulnerability-reporting' => [200, ['enabled' => TRUE]],
    ];

    yield 'matches' => [['GET repos/acme/widgets' => [200, $state]] + $security, 0, '', 'The repository matches the project'];
    yield 'differs' => [
      ['GET repos/acme/widgets' => [200, ['has_wiki' => TRUE] + $state], 'GET repos/acme/widgets/vulnerability-alerts' => [404, ['message' => 'Vulnerability alerts are disabled.']]] + $security,
      2,
      "SETTING has_wiki SET true -> false\nSETTING vulnerability_alerts SET false -> true\n",
      'The plan holds differences',
    ];
    yield 'unreadable' => [['GET repos/acme/widgets' => [200, $state], 'GET repos/acme/widgets/private-vulnerability-reporting' => [403, ['message' => 'Resource not accessible by personal access token']]] + $security, 2, "UNREADABLE private_vulnerability_reporting (token lacks Administration: read)\n", 'The plan holds differences'];
    yield 'missing repository' => [[], 1, '', 'so it has no settings to compare'];
  }

  /**
   * @param list<string> $arguments
   */
  #[DataProvider('dataProviderGithubCommandArguments')]
  public function testGithubCommandArguments(array $arguments, string $expected): void {
    self::envSet('EDDY_GITHUB_TOKEN', 'secret');

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage($expected);

    (new Installer())->run(['install.php', 'github', ...$arguments]);
  }

  public static function dataProviderGithubCommandArguments(): \Iterator {
    yield 'misspelled option' => [['--dryrun'], 'The github command takes only --dry-run, not --dryrun.'];
    yield 'option and others' => [['--dry-run', 'now', '-n'], 'The github command takes only --dry-run, not now and -n.'];
  }

  public function testGithubCommandWithoutToken(): void {
    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('Set EDDY_GITHUB_TOKEN to a GitHub token to configure the GitHub repository.');

    (new Installer())->run(['install.php', 'github']);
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

    $output = $this->capture(fn() => $this->assertSame(0, (new Installer())->run(['install.php'])));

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
      ['acme_widgets.info.yml', 'acme_widgets.module', '.ahoy.yml', 'scripts/eddy-tooling'],
      ['your_extension.info.yml', 'Makefile', 'composer.dev.json', 'phpstan.neon', 'package.json', '.cspell.json', 'scripts/assemble-example.sh', '.eddy'],
      ['Drupal 11', 'Kept Ahoy', 'Kept every tool', 'Left the dev dependencies and the tool configuration to the tooling', 'Named the module acme_widgets', 'Removed the example scripts', '2. Build: ahoy build', 'Acme Widgets (acme_widgets) is ready.'],
    ];
    yield 'machine name derived from an empty answer' => [
      ['machine_name' => ''],
      ['acme_widgets.info.yml'],
      ['my_extension.info.yml'],
      ['Named the module acme_widgets', 'Acme Widgets (acme_widgets) is ready.'],
    ];
    yield 'theme with tools removed' => [
      ['machine_name' => 'acme_theme', 'type' => 'theme', 'drupal_version' => '11,12', 'command_wrapper' => 'makefile', 'tools' => 'phpcs,phpunit'],
      ['acme_theme.info.yml', 'acme_theme.theme', 'Makefile'],
      ['acme_theme.module', '.ahoy.yml', 'composer.dev.json', 'phpcs.xml', 'phpunit.xml', 'phpstan.neon', 'rector.php'],
      ['Drupal 11 and Drupal 12', 'Kept Makefile', 'Removed PHPStan, Rector, Twig CS Fixer', 'Named the theme acme_theme', '2. Build: make build'],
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

    $output = $this->capture(fn() => $this->assertSame(0, (new Installer())->run(['install.php'])));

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

    $this->capture(fn() => $this->assertSame(0, (new Installer())->run(['install.php'])));

    $config = json_decode(File::read(self::$sut . '/renovate.json'), TRUE);
    $this->assertIsArray($config);
    $this->assertTrue($config['automerge'] ?? NULL, 'Automerge defaults to on.');
  }

  /**
   * @param array<string, string> $answers
   *   The answers that replace the defaults, keyed by prompt.
   * @param string|null $expected
   *   The expected 'minimumReleaseAge' of 'renovate.json', or NULL when the
   *   project has no 'renovate.json'.
   */
  #[DataProvider('dataProviderMainRenovateMinimumReleaseAge')]
  public function testMainRenovateMinimumReleaseAge(array $answers, ?string $expected): void {
    self::envSetMultiple(self::answers($answers));

    $output = $this->capture(fn() => $this->assertSame(0, (new Installer())->run(['install.php'])));

    $this->assertSame($expected !== NULL, str_contains($output, 'Minimum release age'), 'The release age prompt shows only with Renovate.');

    if ($expected === NULL) {
      $this->assertFileDoesNotExist(self::$sut . '/renovate.json');

      return;
    }

    $config = json_decode(File::read(self::$sut . '/renovate.json'), TRUE);
    $this->assertIsArray($config);
    $this->assertSame($expected, $config['minimumReleaseAge'] ?? NULL);
  }

  public static function dataProviderMainRenovateMinimumReleaseAge(): \Iterator {
    yield 'unanswered' => [[], '12 hours'];
    yield 'answered' => [['renovate_minimum_release_age' => '3 days'], '3 days'];
    yield 'without Renovate' => [['tools' => 'phpcs', 'renovate_minimum_release_age' => '3 days'], NULL];
  }

  public function testMainSecurityEmail(): void {
    self::envSetMultiple(self::answers(['security_email' => 'jane@acme.org']));

    $output = $this->capture(fn() => $this->assertSame(0, (new Installer())->run(['install.php'])));

    $this->assertStringContainsString('Security contact email', $output);
    $this->assertStringContainsString("\n- Or email jane@acme.org.\n", File::read(self::$sut . '/SECURITY.md'));
  }

  public function testMainReadsBranchesAndRepository(): void {
    self::envSetMultiple(self::answers() + ['INSTALL_BRANCHES' => '2.x,3.x', 'INSTALL_GITHUB_REPOSITORY' => 'acme/widgets']);

    $output = $this->capture(fn() => $this->assertSame(0, (new Installer())->run(['install.php'])));

    $this->assertStringContainsString('Set to 2.x and 3.x', $output);

    $workflow = File::read(self::$sut . '/.github/workflows/test.yml');
    $this->assertStringContainsString("    branches:\n      - '2.x'\n      - '3.x'\n", $workflow);
    $this->assertStringNotContainsString('- main', $workflow);
    $this->assertStringContainsString('https://codecov.io/gh/acme/widgets/graph/badge.svg', File::read(self::$sut . '/README.md'));
  }

  /**
   * @param array<string, string> $answers
   * @param array<string> $expected_output
   * @param array<string> $unexpected_output
   */
  #[DataProvider('dataProviderMainDefaultBranch')]
  public function testMainDefaultBranch(string $branch, bool $has_origin, array $answers, int $expected_code, string $expected_branch, string $expected_filter, array $expected_output, array $unexpected_output): void {
    $this->createRepository($branch, $has_origin);
    self::envSetMultiple(self::answers($answers));

    $output = $this->capture(fn() => $this->assertSame($expected_code, (new Installer())->run(['install.php'])));

    $this->assertSame($expected_branch, self::gitRun(self::$sut, ['symbolic-ref', '--short', 'HEAD']));
    $this->assertStringContainsString("    branches:\n" . $expected_filter . "  pull_request:\n", File::read(self::$sut . '/.github/workflows/test.yml'));

    foreach ($expected_output as $text) {
      $this->assertStringContainsString($text, $output);
    }

    foreach ($unexpected_output as $text) {
      $this->assertStringNotContainsString($text, $output);
    }
  }

  public static function dataProviderMainDefaultBranch(): \Iterator {
    $versioned = "      - '[0-9]+.x'\n";
    $both = "      - 'main'\n" . $versioned;
    $warning = 'The default branch main is not versioned.';

    yield 'renamed' => ['main', FALSE, ['default_branch' => '1.x'], 0, '1.x', $versioned, ['Renamed main to 1.x'], [$warning]];
    yield 'unanswered' => ['main', FALSE, [], 0, 'main', $both, [$warning, 'git branch -m main 1.x', "Replace main with '[0-9]+.x'"], ['Renaming the default branch']];
    yield 'empty answer' => ['main', FALSE, ['default_branch' => ''], 0, 'main', $both, [$warning], ['Renaming the default branch']];
    yield 'versioned' => ['2.x', FALSE, ['default_branch' => '1.x'], 0, '2.x', $versioned, [], ['Renaming the default branch', 'is not versioned']];
    yield 'branch on origin' => ['main', TRUE, ['default_branch' => '1.x'], 0, 'main', $versioned, [$warning, 'Rename main to 1.x on your git host'], ['Renaming the default branch']];
    yield 'invalid name' => ['main', FALSE, ['default_branch' => 'develop'], 1, 'main', "      - main\n", ['Failed.'], []];
  }

  public function testMainDefaultBranchOnGithub(): void {
    $this->createRepository('main', TRUE);
    self::gitRun(self::$sut, ['remote', 'set-url', 'origin', 'https://github.com/acme/widgets.git']);
    $url = $this->githubApiStart([
      'GET repos/acme/widgets' => [200, ['private' => FALSE, 'default_branch' => 'main']],
      'GET repos/acme/widgets/branches?per_page=1' => [200, [['name' => 'main']]],
      'POST repos/acme/widgets/branches/main/rename' => [201, ['name' => '1.x']],
      'PATCH repos/acme/widgets' => [200, []],
    ]);
    self::envSetMultiple(self::answers(['default_branch' => '1.x', 'github' => 'true', 'github_repository' => 'acme/widgets', 'github_settings' => 'general']) + ['EDDY_GITHUB_TOKEN' => 'secret', 'INSTALL_GITHUB_API_URL' => $url]);

    $output = $this->capture(fn() => $this->assertSame(0, (new Installer())->run(['install.php'])));

    $this->assertStringContainsString('renamed main to 1.x on GitHub and in this clone', $output);
    $this->assertStringNotContainsString('is not versioned', $output);
    $this->assertSame('1.x', self::gitRun(self::$sut, ['symbolic-ref', '--short', 'HEAD']));
    $this->assertContains('POST repos/acme/widgets/branches/main/rename', array_column($this->githubApiRequests(), 'key'));
  }

  /**
   * @param array<string, string> $variables
   */
  #[DataProvider('dataProviderGithubCommandDefaultBranch')]
  public function testGithubCommandDefaultBranch(array $variables, bool $dry_run, int $expected_code, bool $expected_rename, string $expected_output, bool $expected_warning): void {
    $url = $this->githubApiStart([
      'GET repos/acme/widgets' => [200, ['private' => FALSE, 'default_branch' => 'main']],
      'GET repos/acme/widgets/branches?per_page=1' => [200, [['name' => 'main']]],
      'GET repos/acme/widgets/immutable-releases' => [200, ['enabled' => TRUE]],
      'POST repos/acme/widgets/branches/main/rename' => [201, ['name' => '1.x']],
    ]);
    File::rmdir(self::$sut . '/.git');
    self::envSetMultiple($variables + ['EDDY_GITHUB_TOKEN' => 'secret', 'INSTALL_GITHUB_API_URL' => $url, 'INSTALL_GITHUB_REPOSITORY' => 'acme/widgets', 'INSTALL_GITHUB_SETTINGS' => 'immutable_releases']);
    $progress = '';

    $output = $this->capture(function () use ($dry_run, $expected_code, &$progress): void {
      $this->assertSame($expected_code, (new GithubCommand())->run($dry_run ? ['--dry-run'] : [], static function (string $chunk) use (&$progress): void {
        $progress .= $chunk;
      }));
    });

    $this->assertStringContainsString($expected_output, $output);
    $this->assertSame($expected_warning, str_contains($output . $progress, 'The default branch main is not versioned.'));
    $this->assertSame($expected_rename, in_array('POST repos/acme/widgets/branches/main/rename', array_column($this->githubApiRequests(), 'key'), TRUE));
  }

  public static function dataProviderGithubCommandDefaultBranch(): \Iterator {
    $answer = ['INSTALL_DEFAULT_BRANCH' => '1.x'];

    yield 'renamed' => [$answer, FALSE, 0, TRUE, 'renamed main to 1.x on GitHub', FALSE];
    yield 'unanswered' => [[], FALSE, 0, FALSE, 'https://github.com/acme/widgets/settings', TRUE];
    yield 'dry run of a rename' => [$answer, TRUE, 2, FALSE, "SETTING default_branch SET main -> 1.x\n", FALSE];
    yield 'dry run unanswered' => [[], TRUE, 0, FALSE, "SETTING default_branch KEEP main\n", TRUE];
  }

  /**
   * Replace the repository of the template copy with a new one.
   */
  protected function createRepository(string $branch, bool $has_origin): void {
    File::rmdir(self::$sut . '/.git');
    self::gitInit(self::$sut, ['--quiet', '--initial-branch=' . $branch]);
    self::gitRun(self::$sut, ['commit', '--quiet', '--allow-empty', '--message', 'Initial commit.']);

    if ($has_origin) {
      self::gitCreateOrigin(self::$sut, self::$tmp . '/origin.git', $branch);
    }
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

    $output = $this->capture(fn() => $this->assertSame(0, (new Installer())->run(['install.php'])));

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
      ['your_extension.info.yml', '.ahoy.yml', 'Makefile', '.devcontainer', 'scripts/assemble-example.sh'],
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

    $output = $this->capture(fn() => $this->assertSame(1, (new Installer())->run(['install.php'])));

    $this->assertStringContainsString($expected_output, $output);
    $this->assertFileExists(self::$sut . '/your_extension.info.yml', 'The project is left as it was.');
    $this->assertFileDoesNotExist(self::$sut . '/acme_widgets.info.yml');
  }

  public static function dataProviderMainAborts(): \Iterator {
    yield 'installation declined' => [['proceed' => 'false'], 'Cancelled.'];
    yield 'invalid machine name' => [['machine_name' => 'Acme-Widgets'], 'Failed.'];
    yield 'invalid release age' => [['renovate_minimum_release_age' => '12 huors'], 'Failed.'];
    yield 'invalid security email' => [['security_email' => 'security'], 'Failed.'];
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
      'tools' => 'phpcs,phpstan,rector,twigcs,twigstan,sdc_devel,composer_normalize,eslint,stylelint,cspell,jest,phpunit,functional_javascript,renovate,audit,release_drafter,assign_author,pr_template',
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
