<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Tests\Functional;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\Snapshot\Testing\SnapshotTrait;
use DrevOps\Eddy\Installer\Tests\Traits\GitTrait;
use DrevOps\Eddy\Installer\Tests\Traits\GithubApiServerTrait;
use DrevOps\Eddy\Installer\Tests\Traits\VersionReplacerTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

final class InstallTest extends FunctionalTestCase {

  use GithubApiServerTrait;
  use GitTrait;
  use SnapshotTrait;
  use VersionReplacerTrait;

  /**
   * The directory that holds the template archive and its extraction.
   *
   * The tests of the class share it, and tearDownAfterClass() removes it.
   */
  protected static ?string $archiveDir = NULL;

  /**
   * The commit that the template archive holds.
   */
  protected static string $archiveCommit;

  public static function tearDownAfterClass(): void {
    if (self::$archiveDir !== NULL) {
      File::rmdir(self::$archiveDir);
      self::$archiveDir = NULL;
    }

    parent::tearDownAfterClass();
  }

  /**
   * Point the repository at the template archive, built once per class.
   *
   * Each test copies what it needs from it.
   */
  protected function setUp(): void {
    parent::setUp();

    self::$archiveDir ??= self::archiveTemplate(dirname(self::$workspace));
    self::$repo = self::$archiveDir . '/eddy';
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->githubApiStop();

    if (empty(self::$fixtures)) {
      throw new \RuntimeException('Fixtures directory is not set.');
    }

    if (str_contains(self::$fixtures, '/install/')) {
      $this->snapshotUpdateOnFailure(self::$fixtures, self::$sut, self::$tmp);
    }

    parent::tearDown();
  }

  #[DataProvider('dataProviderInstall')]
  public function testInstall(array $answers = []): void {
    $fixtures = $this->locationsFixtureDir();
    self::$fixtures = $fixtures;

    File::copy(self::$repo, self::$sut);
    // A copy of the template holds no installer, so the built installer runs
    // from the root of the copy.
    File::copy(self::builtInstallerPath(), self::$sut . '/install.php');

    $this->processRun('php', [self::$sut . '/install.php'], [], self::installEnv(array_replace(self::defaultAnswers(), $answers)));

    $this->assertProcessSuccessful();

    $this->assertProcessOutputContainsOrNot([
      'Eddy - Drupal extension scaffold',
    ]);

    // A kept installer must still run.
    if (File::exists(self::$sut . '/install.php')) {
      $this->processRun('php', [self::$sut . '/install.php', '--help']);
      $this->assertProcessSuccessful();
      $this->assertProcessOutputContains('Eddy - project installation.');
    }

    // A kept installer holds the placeholders it replaces.
    foreach (File::scandir(self::$sut, [self::$sut . '/install.php']) as $file) {
      $this->assertStringNotContainsString('yourExtension', File::read($file), substr($file, strlen(self::$sut) + 1) . ' holds the camelCase placeholder.');
    }

    $baseline = File::dir($fixtures . '/../' . self::BASELINE_DIR);
    self::replaceVersions(self::$sut);

    $this->assertSnapshotMatchesBaseline($baseline, $fixtures, self::$sut);
  }

  public static function dataProviderInstall(): \Iterator {
    yield self::BASELINE_DATASET => [
      [],
    ];

    yield 'theme' => [
      [
        'type' => 'theme',
      ],
    ];

    yield 'gha_makefile' => [
      [
        'command_wrapper' => 'makefile',
      ],
    ];

    yield 'gha_both_wrappers' => [
      [
        'command_wrapper' => 'ahoy,makefile',
      ],
    ];

    yield 'gha_no_command_wrapper' => [
      [
        'command_wrapper' => '',
      ],
    ];

    yield 'd11_only' => [
      [
        'drupal_version' => '11',
      ],
    ];

    yield 'd12_only' => [
      [
        'drupal_version' => '12',
      ],
    ];

    yield 'keep_script' => [
      [
        'remove_self' => 'false',
      ],
    ];

    yield 'keep_examples' => [
      [
        'examples' => 'true',
      ],
    ];

    yield 'devcontainer' => [
      [
        'devcontainer' => 'true',
      ],
    ];

    yield 'devcontainer_d12_only' => [
      [
        'devcontainer' => 'true',
        'drupal_version' => '12',
      ],
    ];

    yield 'no_agents' => [
      [
        'agents' => 'false',
      ],
    ];

    yield 'branches' => [
      [
        'branches' => 'main,[0-9]+.x',
      ],
    ];

    yield 'github_repository' => [
      [
        'github_repository' => 'alexskrypnyk/force_crystal',
      ],
    ];

    yield 'no_php_lint' => [
      [
        'tools' => 'sdc_devel,eslint,stylelint,cspell,jest,phpunit,functional_javascript,renovate,audit,release_drafter,assign_author,pr_template',
      ],
    ];

    yield 'no_javascript_lint' => [
      [
        'tools' => 'phpcs,phpstan,rector,twigcs,twigstan,sdc_devel,composer_normalize,cspell,jest,phpunit,functional_javascript,renovate,audit,release_drafter,assign_author,pr_template',
      ],
    ];

    yield 'no_cspell' => [
      [
        'tools' => 'phpcs,phpstan,rector,twigcs,twigstan,sdc_devel,composer_normalize,eslint,stylelint,jest,phpunit,functional_javascript,renovate,audit,release_drafter,assign_author,pr_template',
      ],
    ];

    yield 'no_twigstan' => [
      [
        'tools' => 'phpcs,phpstan,rector,twigcs,sdc_devel,composer_normalize,eslint,stylelint,cspell,jest,phpunit,functional_javascript,renovate,audit,release_drafter,assign_author,pr_template',
      ],
    ];

    yield 'no_sdc_devel' => [
      [
        'tools' => 'phpcs,phpstan,rector,twigcs,twigstan,composer_normalize,eslint,stylelint,cspell,jest,phpunit,functional_javascript,renovate,audit,release_drafter,assign_author,pr_template',
      ],
    ];

    yield 'no_composer_normalize' => [
      [
        'tools' => 'phpcs,phpstan,rector,twigcs,twigstan,sdc_devel,eslint,stylelint,cspell,jest,phpunit,functional_javascript,renovate,audit,release_drafter,assign_author,pr_template',
      ],
    ];

    yield 'no_jest' => [
      [
        'tools' => 'phpcs,phpstan,rector,twigcs,twigstan,sdc_devel,composer_normalize,eslint,stylelint,cspell,phpunit,functional_javascript,renovate,audit,release_drafter,assign_author,pr_template',
      ],
    ];

    yield 'no_npm' => [
      [
        'tools' => 'phpcs,phpstan,rector,twigcs,twigstan,sdc_devel,composer_normalize,phpunit,functional_javascript,renovate,audit,release_drafter,assign_author,pr_template',
      ],
    ];

    yield 'no_functional_javascript' => [
      [
        'tools' => 'phpcs,phpstan,rector,twigcs,twigstan,sdc_devel,composer_normalize,eslint,stylelint,cspell,jest,phpunit,renovate,audit,release_drafter,assign_author,pr_template',
      ],
    ];

    yield 'no_phpunit' => [
      [
        'tools' => 'phpcs,phpstan,rector,twigcs,twigstan,sdc_devel,composer_normalize,eslint,stylelint,cspell,jest,functional_javascript,renovate,audit,release_drafter,assign_author,pr_template',
      ],
    ];

    yield 'no_renovate' => [
      [
        'tools' => 'phpcs,phpstan,rector,twigcs,twigstan,sdc_devel,composer_normalize,eslint,stylelint,cspell,jest,phpunit,functional_javascript,audit,release_drafter,assign_author,pr_template',
      ],
    ];

    yield 'renovate_automerge_off' => [
      [
        'renovate_automerge' => 'false',
      ],
    ];

    yield 'renovate_minimum_release_age' => [
      [
        'renovate_minimum_release_age' => '3 days',
      ],
    ];

    yield 'security_email' => [
      [
        'security_email' => 'security@example.com',
      ],
    ];

    yield 'no_audit' => [
      [
        'tools' => 'phpcs,phpstan,rector,twigcs,twigstan,sdc_devel,composer_normalize,eslint,stylelint,cspell,jest,phpunit,functional_javascript,renovate,release_drafter,assign_author,pr_template',
      ],
    ];

    yield 'no_release_drafter' => [
      [
        'tools' => 'phpcs,phpstan,rector,twigcs,twigstan,sdc_devel,composer_normalize,eslint,stylelint,cspell,jest,phpunit,functional_javascript,renovate,audit,assign_author,pr_template',
      ],
    ];

    yield 'no_assign_author' => [
      [
        'tools' => 'phpcs,phpstan,rector,twigcs,twigstan,sdc_devel,composer_normalize,eslint,stylelint,cspell,jest,phpunit,functional_javascript,renovate,audit,release_drafter,pr_template',
      ],
    ];

    yield 'no_pr_template' => [
      [
        'tools' => 'phpcs,phpstan,rector,twigcs,twigstan,sdc_devel,composer_normalize,eslint,stylelint,cspell,jest,phpunit,functional_javascript,renovate,audit,release_drafter,assign_author',
      ],
    ];

    yield 'no_tools' => [
      [
        'command_wrapper' => 'ahoy,makefile',
        'tools' => '',
      ],
    ];
  }

  public function testTemplateArchive(): void {
    $root = self::rootDir();

    $tree = new Process(['git', 'ls-tree', '-r', '-z', '--name-only', self::$archiveCommit], $root);
    $tree->mustRun();
    $tracked = array_values(array_filter(explode("\0", $tree->getOutput()), static fn(string $path): bool => $path !== ''));

    // 'git check-attr' reports an 'export-ignore' directory on the directory
    // only, so the ancestors of each file are checked too.
    $paths = array_unique(array_merge(...array_map(self::pathAncestors(...), $tracked)));
    $check = new Process(['git', 'check-attr', '-z', '--stdin', 'export-ignore'], $root);
    $check->setInput(implode("\0", $paths) . "\0");
    $check->mustRun();

    $ignored = [];

    foreach (array_chunk(explode("\0", rtrim($check->getOutput(), "\0")), 3) as [$path, , $value]) {
      if ($value === 'set') {
        $ignored[$path] = TRUE;
      }
    }

    $expected = array_values(array_filter($tracked, static fn(string $file): bool => array_intersect_key(array_flip(self::pathAncestors($file)), $ignored) === []));
    $repo = File::dir(self::$repo);
    $actual = array_map(static fn(string $file): string => str_replace(DIRECTORY_SEPARATOR, '/', substr($file, strlen($repo) + 1)), File::scandir($repo));
    sort($expected);
    sort($actual);

    $this->assertSame([], array_values(array_filter($actual, static fn(string $file): bool => str_starts_with($file, '.eddy/'))), 'The archive holds nothing of .eddy: a release ships the installer as an asset of its own.');
    $this->assertSame($expected, $actual, 'The archive holds every tracked file that .gitattributes does not mark export-ignore, and nothing else.');
  }

  /**
   * @param array<int, string> $expected_present
   * @param array<int, string> $expected_absent
   */
  #[DataProvider('dataProviderInstallDownload')]
  public function testInstallDownload(string $installer, callable $setup, array $answers, array $expected_present, array $expected_absent): void {
    $archive = self::$archiveDir . '/eddy.tar.gz';
    $project = $this->createProject($installer, $setup);

    $this->processRun('php', [$installer], [], self::installEnv(array_replace(self::defaultAnswers(), $answers, ['template_archive' => $archive])));

    $this->assertProcessSuccessful();
    $this->assertProcessOutputContains([
      'Downloading Eddy development',
      'Downloaded from',
      'No SHA-256 checksum is known for',
      'Force Crystal (force_crystal) is ready.',
    ]);
    $this->assertSame(1, substr_count($this->processGet()->getOutput(), 'Eddy - Drupal extension scaffold'), 'The install draws a second intro.');

    foreach ($expected_present as $path) {
      $this->assertFileExists($project . '/' . $path);
    }

    foreach ($expected_absent as $path) {
      $this->assertFileDoesNotExist($project . '/' . $path);
    }
  }

  public static function dataProviderInstallDownload(): \Iterator {
    $none = static function (string $dir): void {};
    $installed = ['force_crystal.info.yml', 'README.md', 'scripts/eddy-tooling'];
    $template = ['your_extension.info.yml', 'README.dist.md', '.eddy', '.eddy-template.tar.gz'];

    yield 'installer' => ['install.php', $none, [], $installed, [...$template, 'install.php']];

    yield 'git repository' => [
      'install.php',
      static function (string $dir): void {
        self::gitInit($dir);
        File::dump($dir . '/.DS_Store', '');
      },
      [],
      [...$installed, '.git/HEAD', '.DS_Store'],
      [...$template, 'install.php'],
    ];

    yield 'checksum files' => [
      'install.php',
      static function (string $dir): void {
        File::dump($dir . '/SHA256SUMS', 'Checksums.');
        File::dump($dir . '/SHA256SUMS.asc', 'Signature.');
      },
      [],
      $installed,
      [...$template, 'install.php', 'SHA256SUMS', 'SHA256SUMS.asc'],
    ];

    yield 'installer under another name' => ['installer.php', $none, [], $installed, [...$template, 'install.php', 'installer.php']];

    yield 'kept installer' => ['install.php', $none, ['remove_self' => 'false'], [...$installed, 'install.php'], $template];
  }

  /**
   * @param array<string, string> $answers
   * @param array<int, string> $expected_output
   */
  #[DataProvider('dataProviderInstallDownloadDefaultBranch')]
  public function testInstallDownloadDefaultBranch(array $answers, string $expected_branch, string $expected_filter, array $expected_output): void {
    $answers = array_replace(self::defaultAnswers(), $answers, ['template_archive' => self::$archiveDir . '/eddy.tar.gz']);
    $project = $this->createProject('install.php', static function (string $dir): void {
      self::gitInit($dir, ['--initial-branch=main']);
    });

    $this->processRun('php', ['install.php'], [], self::installEnv($answers));

    $this->assertProcessSuccessful();
    $this->assertProcessOutputContains($expected_output);
    $this->assertSame('refs/heads/' . $expected_branch, self::gitRun($project, ['symbolic-ref', 'HEAD']));
    $this->assertStringContainsString("    branches:\n" . $expected_filter . "  pull_request:\n", File::read($project . '/.github/workflows/test.yml'));
  }

  public static function dataProviderInstallDownloadDefaultBranch(): \Iterator {
    yield 'renamed' => [['default_branch' => '1.x'], '1.x', "      - '[0-9]+.x'\n", ['Renamed main to 1.x']];
    yield 'without the variable' => [[], 'main', "      - 'main'\n      - '[0-9]+.x'\n", ['The default branch main is not versioned.', 'git branch -m main 1.x']];
  }

  public function testInstallDownloadToFile(): void {
    $archive = self::$archiveDir . '/eddy.tar.gz';
    $project = $this->createProject('install.php', static function (string $dir): void {});

    // The output goes to a file outside of the project, which must be empty.
    $this->processRun('sh', ['-c', 'php install.php > ../install.log'], [], self::installEnv(array_replace(self::defaultAnswers(), ['template_archive' => $archive])));

    $output = File::read(dirname($project) . '/install.log');
    $this->assertSame(0, $this->processGet()->getExitCode(), $output . $this->processGet()->getErrorOutput());
    $this->assertStringContainsString('Downloaded from', $output, 'The install writes after the download output.');
    $this->assertStringContainsString('Force Crystal (force_crystal) is ready.', $output);
  }

  /**
   * The GitHub setup runs after the installer has removed its own PHAR.
   */
  public function testInstallDownloadGithubAfterRemoval(): void {
    $url = $this->githubApiStart([
      'GET repos/acme/widgets' => [200, ['private' => FALSE, 'default_branch' => '1.x', 'allow_merge_commit' => TRUE]],
      'GET repos/acme/widgets/branches?per_page=1' => [200, [['name' => '1.x']]],
      'PATCH repos/acme/widgets' => [200, []],
    ]);
    $answers = ['template_archive' => self::$archiveDir . '/eddy.tar.gz', 'github' => 'true', 'github_api_url' => $url, 'github_repository' => 'acme/widgets', 'github_settings' => 'general'];
    $project = $this->createProject('install.php', static function (string $dir): void {});

    $this->processRun('php', ['install.php'], [], self::installEnv(array_replace(self::defaultAnswers(), $answers)) + ['EDDY_GITHUB_TOKEN' => 'secret']);

    $this->assertProcessSuccessful();
    $this->assertProcessOutputContains(['General settings: updated', 'Configured the GitHub repository']);
    $this->assertFileDoesNotExist($project . '/install.php');
    $this->assertFileExists($project . '/force_crystal.info.yml');
  }

  /**
   * @param array<string, string> $answers
   * @param array<int, string> $expected_present
   * @param array<int, string> $expected_absent
   */
  #[DataProvider('dataProviderInstallDownloadDefaults')]
  public function testInstallDownloadDefaults(array $answers, string $expected_output, array $expected_present, array $expected_absent): void {
    $archive = self::$archiveDir . '/eddy.tar.gz';
    $project = $this->createProject('install.php', static function (string $dir): void {});

    // Only the given variables are set, and the process reads no terminal.
    $this->processRun('php', ['install.php'], [], self::installEnv([...$answers, 'template_archive' => $archive]));

    $this->assertProcessSuccessful();
    $this->assertProcessOutputContains([$expected_output]);
    $this->assertProcessOutputNotContains(['(cancelled)', 'Cancelled.']);

    foreach ($expected_present as $path) {
      $this->assertFileExists($project . '/' . $path);
    }

    foreach ($expected_absent as $path) {
      $this->assertFileDoesNotExist($project . '/' . $path);
    }
  }

  public static function dataProviderInstallDownloadDefaults(): \Iterator {
    // Neither command wrapper, no example scripts, no dev container and every
    // tool but TwigStan and SDC Devel for a module.
    $absent = ['install.php', 'your_extension.info.yml', '.ahoy.yml', 'Makefile', '.devcontainer', 'scripts/assemble-example.sh', '.eddy', 'composer.dev.json', 'phpstan.neon', 'package.json'];

    yield 'some variables' => [
      ['name' => 'Release Test', 'machine_name' => 'release_test', 'type' => 'module', 'drupal_version' => '11', 'command_wrapper' => 'makefile', 'remove_self' => 'true', 'proceed' => 'true'],
      'Release Test (release_test) is ready.',
      ['release_test.info.yml', 'Makefile', 'scripts/eddy-tooling'],
      ['install.php', 'your_extension.info.yml', '.ahoy.yml', '.devcontainer', 'scripts/assemble-example.sh', 'composer.dev.json', 'phpstan.neon', 'package.json'],
    ];

    yield 'name only' => [['name' => 'Force Crystal'], 'Force Crystal (force_crystal) is ready.', ['force_crystal.info.yml', 'scripts/eddy-tooling'], $absent];

    yield 'no variables' => [[], 'My Extension (my_extension) is ready.', ['my_extension.info.yml', 'scripts/eddy-tooling'], $absent];
  }

  /**
   * @param array<int, string> $expected_output
   * @param array<int, string> $expected_present
   * @param array<int, string> $expected_absent
   */
  #[DataProvider('dataProviderInstallDownloadFailure')]
  public function testInstallDownloadFailure(callable $setup, array $answers, bool $missing_archive, array $expected_output, array $expected_present, array $expected_absent): void {
    $archive = $missing_archive ? self::$tmp . '/missing.tar.gz' : self::$archiveDir . '/eddy.tar.gz';
    $project = $this->createProject('install.php', $setup);
    $installer = File::read($project . '/install.php');

    $this->processRun('php', ['install.php'], [], self::installEnv(array_replace(self::defaultAnswers(), $answers, ['template_archive' => $archive])));

    $this->assertProcessFailed();
    $this->assertProcessOutputContains($expected_output);
    $this->assertSame($installer, File::read($project . '/install.php'), 'A failed installation keeps the installer it ran.');

    foreach ($expected_present as $path) {
      $this->assertFileExists($project . '/' . $path);
    }

    foreach ($expected_absent as $path) {
      $this->assertFileDoesNotExist($project . '/' . $path);
    }
  }

  public static function dataProviderInstallDownloadFailure(): \Iterator {
    $none = static function (string $dir): void {};
    // A failed installation in an empty directory leaves it empty, so the next
    // run downloads the template again.
    $template = ['your_extension.info.yml', 'README.md', 'scripts/eddy-tooling', '.github', '.eddy'];

    yield 'directory with other files' => [
      static function (string $dir): void {
        File::dump($dir . '/README.md', 'A project.');
      },
      [],
      FALSE,
      ['The current directory holds no copy of the template and is not empty: README.md.'],
      ['install.php', 'README.md'],
      ['your_extension.info.yml'],
    ];

    yield 'missing archive' => [$none, [], TRUE, ['Unable to download the template from', 'Failed.'], ['install.php'], $template];

    yield 'cancelled' => [$none, ['proceed' => 'false'], FALSE, ['Cancelled.'], ['install.php'], $template];

    yield 'invalid answer' => [$none, ['type' => 'plugin'], FALSE, ['Extension type'], ['install.php'], $template];

    yield 'invalid machine name' => [$none, ['machine_name' => 'Force Crystal'], FALSE, ['Machine name must start with a lowercase letter'], ['install.php'], $template];
  }

  /**
   * Build the template archive the way a release does, and extract it.
   *
   * 'git stash create' records the tracked changes of the working tree in a
   * commit and prints nothing for a clean tree. So the archive holds the
   * tracked files as they are now, and a new file once it is added.
   *
   * @param string $parent
   *   The directory to create the archive directory in.
   *
   * @return string
   *   The directory that holds 'eddy.tar.gz' and its extraction in 'eddy'.
   */
  protected static function archiveTemplate(string $parent): string {
    $dir = self::locationsMkdir($parent . '/template-' . microtime(TRUE) . '-' . getmypid());
    $root = self::rootDir();

    // A stash commit needs an identity, which a CI checkout has none of.
    $stash = new Process(['git', '-c', 'user.name=Tests', '-c', 'user.email=tests@example.com', 'stash', 'create'], $root);
    $stash->mustRun();
    self::$archiveCommit = trim($stash->getOutput()) ?: 'HEAD';

    (new Process(['git', 'archive', '--format=tar.gz', '--prefix=eddy/', '--output=' . $dir . '/eddy.tar.gz', self::$archiveCommit], $root))->mustRun();
    // GNU tar reads a drive letter in the archive path as a remote host, so
    // the archive is named relative to the directory it is extracted in.
    (new Process(['tar', '-xzf', 'eddy.tar.gz'], $dir))->mustRun();

    return $dir;
  }

  /**
   * List a path and the directories above it.
   *
   * @param string $path
   *   A path relative to the repository root, separated with '/'.
   *
   * @return array<int, string>
   *   The path first, then each parent up to the top-level directory.
   */
  protected static function pathAncestors(string $path): array {
    $paths = [];

    for (; $path !== '.'; $path = dirname($path)) {
      $paths[] = $path;
    }

    return $paths;
  }

  /**
   * Create a project directory that holds a copy of the installer.
   *
   * @param string $installer
   *   The file name of the copy.
   * @param callable $setup
   *   Adds other entries to the directory.
   *
   * @return string
   *   The directory, which the processes run in.
   */
  protected function createProject(string $installer, callable $setup): string {
    $project = self::$tmp . '/project';
    File::copy(self::builtInstallerPath(), $project . '/' . $installer);
    $setup($project);
    $this->processCwd = $project;

    return $project;
  }

  /**
   * Build the variables that answer the prompts of 'install.php'.
   *
   * @param array<string, string> $answers
   *   The answers, keyed by the name of the prompt or the variable.
   *
   * @return array<string, string>
   *   The variables, such as 'INSTALL_NAME'.
   */
  protected static function installEnv(array $answers): array {
    $env = [];

    foreach ($answers as $key => $value) {
      $env['INSTALL_' . strtoupper($key)] = $value;
    }

    return $env;
  }

  protected static function defaultAnswers(): array {
    return [
      'name' => 'Force Crystal',
      'machine_name' => 'force_crystal',
      'type' => 'module',
      'drupal_version' => '11,12',
      'command_wrapper' => 'ahoy',
      'tools' => 'phpcs,phpstan,rector,twigcs,twigstan,sdc_devel,composer_normalize,eslint,stylelint,cspell,jest,phpunit,functional_javascript,renovate,audit,release_drafter,assign_author,pr_template',
      'renovate_automerge' => 'true',
      'renovate_minimum_release_age' => '12 hours',
      'examples' => 'false',
      'devcontainer' => 'false',
      'agents' => 'true',
      'security_email' => '',
      'remove_self' => 'true',
      'proceed' => 'true',
    ];
  }

  protected function snapshotUpdateBefore(string $actual): void {
    self::replaceVersions($actual);
  }

}
