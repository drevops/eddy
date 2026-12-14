<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

use function DrevOps\Eddy\ToolingInstaller\main;

/**
 * Tests for the 'scripts/eddy-tooling' installer.
 *
 * Each test runs in an empty project directory with real files. Only the
 * Composer call is mocked, and the mock writes what a successful install
 * leaves: the package manifest and a proxy for each command.
 */
#[RunTestsInSeparateProcesses]
#[Group('p0')]
final class ToolingInstallerTest extends UnitTestCase {

  protected const string NAMESPACE = 'DrevOps\\Eddy\\ToolingInstaller';

  protected const string COMMAND = "COMPOSER='vendor/eddy-tooling.json' composer update --no-dev --no-interaction --no-audit";

  protected const array BINS = ['src/eddy-assemble', 'src/eddy-info'];

  protected const string INSTALLED = '{"packages": [{"name": "drevops/eddy-tooling", "version": "1.0.2"}]}';

  protected const array SKILLS = [
    'alpha' => ['SKILL.md' => "alpha\n", 'references/template.html' => "<p>template</p>\n"],
    'beta' => ['SKILL.md' => "beta\n"],
  ];

  /**
   * Commands passed to passthru().
   *
   * @var array<int, string>
   */
  protected array $commands = [];

  /**
   * Whether each watched path existed when Composer ran, keyed by path.
   *
   * @var array<string, bool>
   */
  protected array $pathsAtComposerRun = [];

  protected function setUp(): void {
    parent::setUp();

    require_once self::rootDir() . '/scripts/eddy-tooling';

    chdir(self::$sut);
    File::dump('scripts/.eddy-tooling-version', "~1.0.0\n");

    self::envUnset('DEBUG');
    self::envUnset('GITHUB_TOKEN');
    self::envUnset('COMPOSER_AUTH');
    self::envUnset('COMPOSER');
    self::envUnset('TERM');
  }

  /**
   * @param array<string, string> $files
   *   Files to create before the install, keyed by path.
   */
  #[DataProvider('dataProviderInstall')]
  public function testInstall(array $dev_manifest, bool $dev_mode, array $expected_manifest, string $expected_constraint, array $files = []): void {
    self::writeDevManifest($dev_manifest);
    self::writeFiles($files);

    if ($dev_mode) {
      File::mkdir('.eddy/tooling', 0755);
    }

    $this->mockComposer(0, 'Composer progress');

    $output = $this->runMain(0);

    $this->assertStringContainsString('[INFO] Installing drevops/eddy-tooling ' . $expected_constraint . '.', $output);
    $this->assertStringContainsString('[ OK ] Installed drevops/eddy-tooling 1.0.2.', $output);
    $this->assertStringNotContainsString('Composer progress', $output, 'Composer output is shown only on failure.');
    $this->assertSame([self::COMMAND . ' 2>&1'], $this->commands);
    $this->assertSame(json_encode($expected_manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", File::read('vendor/eddy-tooling.json'));
  }

  public static function dataProviderInstall(): \Iterator {
    $constraint = ['require' => ['drevops/eddy-tooling' => '~1.0.0']];
    $patches = ['Fix the build' => 'patches/eddy-tooling-fix.patch'];
    $dev = [
      'require' => ['drevops/eddy-tooling' => '@dev'],
      'repositories' => [['type' => 'path', 'url' => '.eddy/tooling']],
    ];

    yield 'constraint only' => [
      [],
      FALSE,
      $constraint,
      '~1.0.0',
    ];

    yield 'other dependencies and their patches stay out' => [
      [
        'require-dev' => ['drupal/coder' => '^8'],
        'extra' => ['patches' => ['drupal/coder' => $patches]],
      ],
      FALSE,
      $constraint,
      '~1.0.0',
    ];

    yield 'patches for the package' => [
      [
        'extra' => ['patches' => ['drevops/eddy-tooling' => $patches]],
      ],
      FALSE,
      [
        'require' => ['drevops/eddy-tooling' => '~1.0.0', 'cweagans/composer-patches' => '^2'],
        'config' => ['allow-plugins' => ['cweagans/composer-patches' => TRUE]],
        'extra' => ['patches' => ['drevops/eddy-tooling' => $patches]],
      ],
      '~1.0.0',
    ];

    $local_patches = [
      'Fix the build' => 'patches/eddy-tooling-fix.patch',
      'Fix the deploy' => 'https://example.com/eddy-tooling-deploy.patch',
      'Fix the start' => 'patches/eddy-tooling-missing.patch',
    ];

    yield 'checksums of local patch files' => [
      [
        'extra' => ['patches' => ['drevops/eddy-tooling' => $local_patches]],
      ],
      FALSE,
      [
        'require' => ['drevops/eddy-tooling' => '~1.0.0', 'cweagans/composer-patches' => '^2'],
        'config' => ['allow-plugins' => ['cweagans/composer-patches' => TRUE]],
        'extra' => [
          'patches' => ['drevops/eddy-tooling' => $local_patches],
          'eddy-tooling' => ['patch-checksums' => ['patches/eddy-tooling-fix.patch' => hash('sha256', 'fix')]],
        ],
      ],
      '~1.0.0',
      ['patches/eddy-tooling-fix.patch' => 'fix'],
    ];

    $patch_definitions = [
      ['description' => 'Fix the build', 'url' => 'patches/eddy-tooling-fix.patch'],
      ['description' => 'Fix the deploy', 'url' => 'https://example.com/eddy-tooling-deploy.patch'],
      ['description' => 'Fix the start'],
    ];

    yield 'checksums of local patch files in a definition list' => [
      [
        'extra' => ['patches' => ['drevops/eddy-tooling' => $patch_definitions]],
      ],
      FALSE,
      [
        'require' => ['drevops/eddy-tooling' => '~1.0.0', 'cweagans/composer-patches' => '^2'],
        'config' => ['allow-plugins' => ['cweagans/composer-patches' => TRUE]],
        'extra' => [
          'patches' => ['drevops/eddy-tooling' => $patch_definitions],
          'eddy-tooling' => ['patch-checksums' => ['patches/eddy-tooling-fix.patch' => hash('sha256', 'fix')]],
        ],
      ],
      '~1.0.0',
      ['patches/eddy-tooling-fix.patch' => 'fix'],
    ];

    yield 'empty patch list for the package' => [
      [
        'extra' => ['patches' => ['drevops/eddy-tooling' => []]],
      ],
      FALSE,
      $constraint,
      '~1.0.0',
    ];

    yield 'patches that are not a map' => [
      [
        'extra' => ['patches' => 'patches.json'],
      ],
      FALSE,
      $constraint,
      '~1.0.0',
    ];

    yield 'scaffold development' => [
      [],
      TRUE,
      $dev,
      '@dev',
    ];

    yield 'scaffold development leaves patches out' => [
      [
        'extra' => ['patches' => ['drevops/eddy-tooling' => $patches]],
      ],
      TRUE,
      $dev,
      '@dev',
    ];
  }

  public function testSkipsCurrentInstall(): void {
    $this->mockComposer();
    $this->runMain(0);

    $output = $this->runMain(0);

    $this->assertSame('', $output, 'A current install prints nothing.');
    $this->assertCount(1, $this->commands, 'A current install does not run Composer.');
  }

  public function testInstallsSkills(): void {
    $output = $this->installWithSkills();

    $this->assertStringContainsString("[ OK ] Installed the alpha skill in .claude/skills/alpha.\n[ OK ] Installed the beta skill in .claude/skills/beta.\n", $output);
    $this->assertSame("alpha\n", File::read('.claude/skills/alpha/SKILL.md'));
    $this->assertSame("<p>template</p>\n", File::read('.claude/skills/alpha/references/template.html'));
    $this->assertSame("beta\n", File::read('.claude/skills/beta/SKILL.md'));

    foreach (['alpha', 'beta'] as $name) {
      $this->assertMatchesRegularExpression("/\\A# drevops\\/eddy-tooling installed this skill and replaces it on every install\\.\n# A copy without this file, or with changed files, is the project's own\\.\n# sha256:[0-9a-f]{64}\n\\*\n\\z/", File::read('.claude/skills/' . $name . '/.gitignore'));
    }

    $this->assertSame('', $this->runMain(0), 'A current install with current skill copies prints nothing.');
  }

  public function testSkipsSkillsWithoutClaudeDirectory(): void {
    $this->mockComposer(skills: self::SKILLS);

    $output = $this->runMain(0);

    $this->assertStringNotContainsString('skill', $output);
    $this->assertDirectoryDoesNotExist('.claude');
  }

  public function testReportsProjectCopies(): void {
    File::dump('.claude/skills/alpha/SKILL.md', "mine\n");

    $output = $this->installWithSkills();

    $this->assertStringContainsString('[INFO] Used the project copy of .claude/skills/alpha.', $output);
    $this->assertStringNotContainsString('Installed the alpha skill', $output);
    $this->assertSame("mine\n", File::read('.claude/skills/alpha/SKILL.md'));
    $this->assertFileDoesNotExist('.claude/skills/alpha/.gitignore');
    $this->assertSame('', $this->runMain(0), 'A current install does not list the project copies.');
  }

  /**
   * @param array<string, string> $write
   *   Files to write after the first install, keyed by path.
   * @param array<int, string> $remove
   *   Paths to remove after the first install.
   * @param array<string, array<string, string>>|null $skills
   *   The skills of a new package release, or NULL to keep the installed ones.
   * @param array<string, string> $expected_files
   *   The expected content of files after the second run, keyed by path.
   * @param array<int, string> $expected_absent
   *   Paths expected to be absent after the second run.
   */
  #[DataProvider('dataProviderSkillCopies')]
  public function testSkillCopies(array $write, array $remove, ?array $skills, string $expected_output, array $expected_files, array $expected_absent = []): void {
    $this->installWithSkills();

    self::writeFiles($write);

    foreach ($remove as $path) {
      File::remove($path);
    }

    if ($skills !== NULL) {
      File::remove('vendor/drevops/eddy-tooling/skills');
      self::writeSkills($skills);
    }

    $this->assertSame($expected_output, $this->runMain(0));
    $this->assertCount(1, $this->commands, 'The skills are copied without a reinstall.');

    foreach ($expected_files as $path => $content) {
      $this->assertSame($content, File::read($path), $path);
    }

    foreach ($expected_absent as $path) {
      $this->assertFileDoesNotExist($path);
    }
  }

  public static function dataProviderSkillCopies(): \Iterator {
    $changed = ['alpha' => ['SKILL.md' => "alpha 2\n"], 'beta' => self::SKILLS['beta']];
    $dropped = ['alpha' => self::SKILLS['alpha']];

    yield 'current copies' => [[], [], NULL, '', ['.claude/skills/alpha/SKILL.md' => "alpha\n"]];
    yield 'removed copy' => [[], ['.claude/skills/alpha'], NULL, "[ OK ] Installed the alpha skill in .claude/skills/alpha.\n", ['.claude/skills/alpha/SKILL.md' => "alpha\n"]];
    yield 'changed skill' => [[], [], $changed, "[ OK ] Installed the alpha skill in .claude/skills/alpha.\n", ['.claude/skills/alpha/SKILL.md' => "alpha 2\n"], ['.claude/skills/alpha/references']];
    yield 'dropped skill' => [[], [], $dropped, "[ OK ] Removed .claude/skills/beta, which drevops/eddy-tooling no longer ships.\n", ['.claude/skills/alpha/SKILL.md' => "alpha\n"], ['.claude/skills/beta']];
    yield 'changed file in copy' => [['.claude/skills/alpha/SKILL.md' => "mine\n"], [], $changed, '', ['.claude/skills/alpha/SKILL.md' => "mine\n"]];
    yield 'added file in copy' => [['.claude/skills/alpha/notes.md' => "notes\n"], [], $changed, '', ['.claude/skills/alpha/SKILL.md' => "alpha\n", '.claude/skills/alpha/notes.md' => "notes\n"]];
    yield 'copy without record' => [[], ['.claude/skills/alpha/.gitignore'], $changed, '', ['.claude/skills/alpha/SKILL.md' => "alpha\n"]];
    yield 'record without checksum' => [['.claude/skills/alpha/.gitignore' => "*\n"], [], $changed, '', ['.claude/skills/alpha/SKILL.md' => "alpha\n"]];
    yield 'dropped changed copy' => [['.claude/skills/beta/SKILL.md' => "mine\n"], [], $dropped, '', ['.claude/skills/beta/SKILL.md' => "mine\n"]];
    yield 'project skill' => [['.claude/skills/own/SKILL.md' => "own\n"], [], $dropped, "[ OK ] Removed .claude/skills/beta, which drevops/eddy-tooling no longer ships.\n", ['.claude/skills/own/SKILL.md' => "own\n"]];
    yield 'package without skills' => [[], [], [], "[ OK ] Removed .claude/skills/alpha, which drevops/eddy-tooling no longer ships.\n[ OK ] Removed .claude/skills/beta, which drevops/eddy-tooling no longer ships.\n", [], ['.claude/skills/alpha', '.claude/skills/beta']];
  }

  #[DataProvider('dataProviderSkillCopyFailure')]
  public function testSkillCopyFailure(string $function): void {
    File::mkdir('.claude', 0755);
    $this->mockComposer(skills: self::SKILLS);

    $real = '\\' . $function;

    if (!is_callable($real)) {
      $this->fail(sprintf('%s is not a function.', $function));
    }

    $this->mockFunction($function, static fn(string $path, mixed ...$args): mixed => str_contains($path, '.claude/skills') ? FALSE : $real($path, ...$args), self::NAMESPACE);

    $output = $this->runMain(1);

    $this->assertStringContainsString('[FAIL] Unable to copy the alpha skill to .claude/skills/alpha.', $output);
  }

  public static function dataProviderSkillCopyFailure(): \Iterator {
    yield 'directory' => ['mkdir'];
    yield 'record' => ['file_put_contents'];
  }

  public function testSkillFileCopyFailure(): void {
    File::mkdir('.claude', 0755);
    $this->mockComposer(skills: self::SKILLS);
    $this->mockFunction('copy', static fn(string $from, string $to): bool => FALSE, self::NAMESPACE);

    $output = $this->runMain(1);

    $this->assertStringContainsString('[FAIL] Unable to copy the alpha skill to .claude/skills/alpha.', $output);
  }

  #[DataProvider('dataProviderSkillRenameFailure')]
  public function testSkillRenameFailure(bool $replace, string $expected_message): void {
    if ($replace) {
      $this->installWithSkills();
      File::remove('vendor/drevops/eddy-tooling/skills');
      self::writeSkills(['alpha' => ['SKILL.md' => "alpha 2\n"], 'beta' => self::SKILLS['beta']]);
    }
    else {
      File::mkdir('.claude', 0755);
      $this->mockComposer(skills: self::SKILLS);
    }

    $this->mockFunction('rename', static fn(string $from, string $to): bool => FALSE, self::NAMESPACE);

    $output = $this->runMain(1);

    $this->assertStringContainsString($expected_message, $output);

    $this->mockRestore('rename', self::NAMESPACE);

    $this->runMain(0);

    $this->assertSame($replace ? "alpha 2\n" : "alpha\n", File::read('.claude/skills/alpha/SKILL.md'), 'The next run installs the skill.');
    $this->assertSame([], glob('.claude/skills/.*eddy-tooling*') ?: [], 'The next run removes what the failed run left.');
  }

  public static function dataProviderSkillRenameFailure(): \Iterator {
    yield 'new copy' => [FALSE, '[FAIL] Unable to copy the alpha skill to .claude/skills/alpha.'];
    yield 'replaced copy' => [TRUE, '[FAIL] Unable to remove .claude/skills/alpha.'];
  }

  public function testSkillCopyFailureLeavesNoPartialCopy(): void {
    File::mkdir('.claude', 0755);
    $this->mockComposer(skills: self::SKILLS);
    $this->mockFunction('file_put_contents', static fn(string $path, mixed ...$args): int|false => str_contains($path, '.claude/skills') ? FALSE : \file_put_contents($path, ...$args), self::NAMESPACE);

    $this->runMain(1);

    $this->assertSame(['.', '..'], scandir('.claude/skills'), 'A failed copy leaves no directory that would count as the project copy.');
  }

  public function testSkillRecoversAfterFailedRemoval(): void {
    $this->installWithSkills();
    File::remove('vendor/drevops/eddy-tooling/skills');
    self::writeSkills(['alpha' => ['SKILL.md' => "alpha 2\n"], 'beta' => self::SKILLS['beta']]);
    $this->mockFunction('rmdir', static fn(string $path): bool => str_contains($path, '.claude/skills') ? FALSE : \rmdir($path), self::NAMESPACE);

    $this->runMain(1);

    $this->assertDirectoryExists('.claude/skills/.alpha.eddy-tooling-old');

    $this->mockRestore('rmdir', self::NAMESPACE);

    $this->assertSame('', $this->runMain(0), 'The next run removes the retired copy without a message.');
    $this->assertDirectoryDoesNotExist('.claude/skills/.alpha.eddy-tooling-old');
    $this->assertSame("alpha 2\n", File::read('.claude/skills/alpha/SKILL.md'));
  }

  public function testSkillLeftoverRemovalFailure(): void {
    $this->installWithSkills();
    File::dump('.claude/skills/.alpha.eddy-tooling-new/SKILL.md', "partial\n");
    $this->mockFunction('rmdir', static fn(string $path): bool => str_contains($path, '.claude/skills') ? FALSE : \rmdir($path), self::NAMESPACE);

    $output = $this->runMain(1);

    $this->assertStringContainsString('[FAIL] Unable to remove .claude/skills/.alpha.eddy-tooling-new.', $output);
  }

  #[DataProvider('dataProviderSkillUnreadableDirectory')]
  public function testSkillUnreadableDirectory(string $path, string $expected_message): void {
    File::mkdir('.claude', 0755);
    $this->mockComposer(skills: self::SKILLS);
    $this->mockFunction('scandir', static fn(string $dir): array|false => $dir === $path ? FALSE : \scandir($dir), self::NAMESPACE);

    $output = $this->runMain(1);

    $this->assertStringContainsString($expected_message, $output);
    $this->assertDirectoryDoesNotExist('.claude/skills/alpha', 'An unreadable package installs no skill.');
  }

  public static function dataProviderSkillUnreadableDirectory(): \Iterator {
    yield 'skills directory' => ['vendor/drevops/eddy-tooling/skills', '[FAIL] Unable to read vendor/drevops/eddy-tooling/skills.'];
    yield 'skill subdirectory' => ['vendor/drevops/eddy-tooling/skills/alpha/references/', '[FAIL] Unable to read vendor/drevops/eddy-tooling/skills/alpha/references/.'];
  }

  #[DataProvider('dataProviderSkillRemovalFailure')]
  public function testSkillRemovalFailure(array $skills, string $expected_path): void {
    $this->installWithSkills();
    File::remove('vendor/drevops/eddy-tooling/skills');
    self::writeSkills($skills);

    $this->mockFunction('rmdir', static fn(string $path): bool => str_contains($path, '.claude/skills') ? FALSE : \rmdir($path), self::NAMESPACE);

    $output = $this->runMain(1);

    $this->assertStringContainsString(sprintf('[FAIL] Unable to remove %s.', $expected_path), $output);
  }

  public static function dataProviderSkillRemovalFailure(): \Iterator {
    yield 'changed skill' => [['alpha' => ['SKILL.md' => "alpha 2\n"], 'beta' => self::SKILLS['beta']], '.claude/skills/alpha'];
    yield 'dropped skill' => [['alpha' => self::SKILLS['alpha']], '.claude/skills/beta'];
  }

  #[DataProvider('dataProviderInstalledVersion')]
  public function testInstalledVersion(?string $installed, string $expected_message): void {
    $this->mockComposer(installed: $installed);

    $output = $this->runMain(0);

    $this->assertStringContainsString('[ OK ] ' . $expected_message . "\n", $output);
  }

  public static function dataProviderInstalledVersion(): \Iterator {
    yield 'release' => ['{"packages": [{"name": "drupal/coder", "version": "9.0.1"}, {"name": "drevops/eddy-tooling", "version": "1.4.0"}]}', 'Installed drevops/eddy-tooling 1.4.0.'];
    yield 'branch' => ['{"packages": [{"name": "drevops/eddy-tooling", "version": "dev-main"}]}', 'Installed drevops/eddy-tooling dev-main.'];
    yield 'no installed.json' => [NULL, 'Installed drevops/eddy-tooling.'];
    yield 'invalid installed.json' => ['not json', 'Installed drevops/eddy-tooling.'];
    yield 'no packages' => ['{}', 'Installed drevops/eddy-tooling.'];
    yield 'package absent' => ['{"packages": [{"name": "drupal/coder", "version": "9.0.1"}]}', 'Installed drevops/eddy-tooling.'];
    yield 'empty version' => ['{"packages": [{"name": "drevops/eddy-tooling", "version": ""}]}', 'Installed drevops/eddy-tooling.'];
    yield 'version not a string' => ['{"packages": [{"name": "drevops/eddy-tooling", "version": 1}]}', 'Installed drevops/eddy-tooling.'];
  }

  /**
   * @param array<string, string> $write
   *   Files to write after the first install, keyed by path.
   * @param array<int, string> $remove
   *   Files to remove after the first install.
   */
  #[DataProvider('dataProviderReinstalls')]
  public function testReinstalls(array $write, array $remove, string $expected_constraint): void {
    $this->mockComposer();
    $this->runMain(0);

    foreach ($write as $path => $content) {
      File::dump($path, $content);
    }

    foreach ($remove as $path) {
      File::remove($path);
    }

    $output = $this->runMain(0);

    $this->assertStringContainsString('[INFO] Installing drevops/eddy-tooling ' . $expected_constraint . '.', $output);
    $this->assertCount(2, $this->commands);
  }

  public static function dataProviderReinstalls(): \Iterator {
    yield 'constraint changed' => [
      ['scripts/.eddy-tooling-version' => "~1.1.0\n"],
      [],
      '~1.1.0',
    ];

    yield 'patches added' => [
      ['composer.dev.json' => '{"extra": {"patches": {"drevops/eddy-tooling": {"Fix": "patches/fix.patch"}}}}'],
      [],
      '~1.0.0',
    ];

    yield 'install manifest removed' => [[], ['vendor/eddy-tooling.json'], '~1.0.0'];
    yield 'command proxy removed' => [[], ['vendor/bin/eddy-info'], '~1.0.0'];
    yield 'package manifest removed' => [[], ['vendor/drevops/eddy-tooling/composer.json'], '~1.0.0'];
    yield 'package declares no commands' => [['vendor/drevops/eddy-tooling/composer.json' => '{"bin": []}'], [], '~1.0.0'];
    yield 'package declares a command that is not a path' => [['vendor/drevops/eddy-tooling/composer.json' => '{"bin": [1]}'], [], '~1.0.0'];
  }

  #[DataProvider('dataProviderLocalPatchChange')]
  public function testLocalPatchChange(?string $content, bool $expected_reinstall): void {
    self::writeFiles(['patches/fix.patch' => 'fix']);
    self::writeDevManifest([
      'extra' => ['patches' => ['drevops/eddy-tooling' => ['Fix' => 'patches/fix.patch']]],
    ]);
    $this->mockComposer();
    $this->runMain(0);

    if ($content === NULL) {
      File::remove('patches/fix.patch');
    }
    else {
      File::dump('patches/fix.patch', $content);
    }

    $output = $this->runMain(0);

    $this->assertSame($expected_reinstall, str_contains($output, '[INFO] Installing drevops/eddy-tooling ~1.0.0.'));
    $this->assertCount($expected_reinstall ? 2 : 1, $this->commands);
  }

  public static function dataProviderLocalPatchChange(): \Iterator {
    yield 'contents changed' => ['fixed again', TRUE];
    yield 'same contents written again' => ['fix', FALSE];
    yield 'file removed' => [NULL, TRUE];
  }

  #[DataProvider('dataProviderRemovesPreviousInstall')]
  public function testRemovesPreviousInstall(bool $symlinked): void {

    // The previous package holds nested files and a symlink to a directory
    // outside of it, which must survive the removal.
    $outside = self::$tmp . '/outside';
    File::dump($outside . '/kept.txt', 'kept');

    $package = $symlinked ? self::$tmp . '/source' : 'vendor/drevops/eddy-tooling';
    File::dump($package . '/src/eddy-old', 'old');
    symlink($outside, $package . '/linked');

    if ($symlinked) {
      File::mkdir('vendor/drevops', 0755);
      symlink($package, 'vendor/drevops/eddy-tooling');
    }

    File::dump('vendor/bin/eddy-old', 'old');
    File::dump('vendor/bin/other-tool', 'other');
    File::dump('vendor/eddy-tooling-patches.lock.json', '{}');

    $this->mockComposer(0, '', self::BINS, ['vendor/drevops/eddy-tooling', 'vendor/bin/eddy-old', 'vendor/bin/other-tool', 'vendor/eddy-tooling-patches.lock.json']);

    $this->runMain(0);

    $this->assertSame([
      'vendor/drevops/eddy-tooling' => FALSE,
      'vendor/bin/eddy-old' => FALSE,
      'vendor/bin/other-tool' => TRUE,
      'vendor/eddy-tooling-patches.lock.json' => FALSE,
    ], $this->pathsAtComposerRun);

    $this->assertFileExists($outside . '/kept.txt', 'A symlink inside the package is removed without following it.');

    if ($symlinked) {
      $this->assertFileExists($package . '/src/eddy-old', 'A symlinked package is removed without following it.');
    }
  }

  public static function dataProviderRemovesPreviousInstall(): \Iterator {
    yield 'directory' => [FALSE];
    yield 'symlink' => [TRUE];
  }

  /**
   * @param callable-string $function
   *   The removal function that fails for the failing path.
   */
  #[DataProvider('dataProviderRemovalFailure')]
  public function testRemovalFailure(string $function, string $failing_path, string $expected_path): void {
    File::dump('vendor/drevops/eddy-tooling/src/eddy-old', 'old');
    File::dump('vendor/bin/eddy-old', 'old');
    File::dump('vendor/eddy-tooling-patches.lock.json', '{}');

    $this->mockFunction($function, fn(string $path): mixed => $path === $failing_path ? FALSE : $function($path), self::NAMESPACE);
    $this->mockPassthruNever(self::NAMESPACE);

    $output = $this->runMain(1);

    $this->assertStringContainsString('[FAIL] Unable to remove ' . $expected_path . '.', $output);
    $this->assertTrue(File::exists($expected_path), 'The path that could not be removed is still there.');
    $this->assertFileDoesNotExist('vendor/eddy-tooling.json', 'A failed removal stops the install before the manifest is written.');
  }

  public static function dataProviderRemovalFailure(): \Iterator {
    yield 'package directory not listed' => ['scandir', 'vendor/drevops/eddy-tooling/src', 'vendor/drevops/eddy-tooling'];
    yield 'package file not removed' => ['unlink', 'vendor/drevops/eddy-tooling/src/eddy-old', 'vendor/drevops/eddy-tooling'];
    yield 'package directory not removed' => ['rmdir', 'vendor/drevops/eddy-tooling', 'vendor/drevops/eddy-tooling'];
    yield 'command proxy not removed' => ['unlink', 'vendor/bin/eddy-old', 'vendor/bin/eddy-old'];
    yield 'patches lock not removed' => ['unlink', 'vendor/eddy-tooling-patches.lock.json', 'vendor/eddy-tooling-patches.lock.json'];
  }

  #[Group('posix')]
  public function testUnreadablePackageDirectory(): void {
    File::dump('vendor/drevops/eddy-tooling/src/eddy-old', 'old');
    chmod('vendor/drevops/eddy-tooling/src', 0000);

    $this->mockPassthruNever(self::NAMESPACE);

    try {
      $output = $this->runMain(1);
    }
    finally {
      chmod('vendor/drevops/eddy-tooling/src', 0755);
    }

    $this->assertStringContainsString('[FAIL] Unable to remove vendor/drevops/eddy-tooling.', $output);
    $this->assertFileExists('vendor/drevops/eddy-tooling/src/eddy-old');
    $this->assertFileDoesNotExist('vendor/eddy-tooling.json', 'A failed removal stops the install before the manifest is written.');
  }

  #[DataProvider('dataProviderUnreadableDevManifest')]
  public function testUnreadableDevManifest(string $dev_manifest): void {
    File::dump('composer.dev.json', $dev_manifest);

    $this->mockPassthruNever(self::NAMESPACE);

    $output = $this->runMain(1);

    $this->assertStringContainsString('[FAIL] Unable to read composer.dev.json.', $output);
    $this->assertFileDoesNotExist('vendor/eddy-tooling.json');
  }

  public static function dataProviderUnreadableDevManifest(): \Iterator {
    yield 'invalid JSON' => ['{'];
    yield 'not an object' => ['"text"'];
  }

  #[DataProvider('dataProviderRecordsNewestRelease')]
  public function testRecordsNewestRelease(?string $version_file, string $installed_version): void {
    File::remove('scripts/.eddy-tooling-version');

    if ($version_file !== NULL) {
      File::dump('scripts/.eddy-tooling-version', $version_file);
    }

    $this->mockComposer(0, '', self::BINS, [], json_encode(['packages' => [['name' => 'drevops/eddy-tooling', 'version' => $installed_version]]], JSON_THROW_ON_ERROR));

    $output = $this->runMain(0);

    $this->assertStringContainsString('[INFO] Installing the newest release of drevops/eddy-tooling.', $output);
    $this->assertStringContainsString('[ OK ] Recorded ~1.4.2 in scripts/.eddy-tooling-version. Commit it to keep this release.', $output);
    $this->assertSame("~1.4.2\n", File::read('scripts/.eddy-tooling-version'));
    $this->assertSame(['require' => ['drevops/eddy-tooling' => '~1.4.2']], json_decode(File::read('vendor/eddy-tooling.json'), TRUE));
    $this->assertStringContainsString("'vendor/eddy-tooling.json'", $this->commands[0]);

    $this->runMain(0);

    $this->assertCount(1, $this->commands, 'The recorded constraint matches the manifest, so the next run installs nothing.');
  }

  public static function dataProviderRecordsNewestRelease(): \Iterator {
    yield 'missing version file' => [NULL, '1.4.2'];
    yield 'empty version file' => ["\n", '1.4.2'];
    yield 'version with a prefix' => [NULL, 'v1.4.2'];
  }

  #[DataProvider('dataProviderRecordFailure')]
  public function testRecordFailure(?string $installed_version, bool $directory): void {
    File::remove('scripts/.eddy-tooling-version');

    // A directory where the file belongs reads as empty and can't be written.
    if ($directory) {
      File::mkdir('scripts/.eddy-tooling-version', 0755);
    }

    $installed = $installed_version === NULL ? NULL : json_encode(['packages' => [['name' => 'drevops/eddy-tooling', 'version' => $installed_version]]], JSON_THROW_ON_ERROR);
    $this->mockComposer(0, '', self::BINS, [], $installed);

    $output = $this->runMain(1);

    $this->assertStringContainsString('[FAIL] Unable to record the installed release of drevops/eddy-tooling in scripts/.eddy-tooling-version.', $output);
    $this->assertFalse(is_file('scripts/.eddy-tooling-version'), 'No constraint is recorded.');
    $this->assertSame(['require' => ['drevops/eddy-tooling' => '*']], json_decode(File::read('vendor/eddy-tooling.json'), TRUE), 'The manifest keeps the unrecorded constraint.');

    if ($directory) {
      File::rmdir('scripts/.eddy-tooling-version');
    }

    $this->mockComposer(0, '', self::BINS, [], json_encode(['packages' => [['name' => 'drevops/eddy-tooling', 'version' => '1.4.2']]], JSON_THROW_ON_ERROR));

    $output = $this->runMain(0);

    $this->assertCount(2, $this->commands, 'A manifest that holds no recorded constraint is never current, so the next run installs again.');
    $this->assertStringContainsString('[ OK ] Recorded ~1.4.2 in scripts/.eddy-tooling-version. Commit it to keep this release.', $output);
    $this->assertSame("~1.4.2\n", File::read('scripts/.eddy-tooling-version'));
  }

  public static function dataProviderRecordFailure(): \Iterator {
    yield 'no installed version' => [NULL, FALSE];
    yield 'development version' => ['dev-main', FALSE];
    yield 'pre-release' => ['1.5.0-rc.1', FALSE];
    yield 'unwritable version file' => ['1.4.2', TRUE];
  }

  public function testIgnoresDevManifestConstraint(): void {
    File::dump('composer.dev.json', '{"require-dev": {"drevops/eddy-tooling": "~9.9.0"}}');
    $this->mockComposer();

    $output = $this->runMain(0);

    $this->assertStringContainsString('[INFO] Installing drevops/eddy-tooling ~1.0.0.', $output);
    $this->assertSame(['require' => ['drevops/eddy-tooling' => '~1.0.0']], json_decode(File::read('vendor/eddy-tooling.json'), TRUE));
  }

  public function testComposerFailure(): void {
    $this->mockComposer(3, 'Composer error output');

    $output = $this->runMain(3);

    $this->assertStringContainsString('Composer error output', $output, 'Composer output is shown on failure.');
    $this->assertStringContainsString('[FAIL] Unable to install drevops/eddy-tooling.', $output);
    $this->assertStringNotContainsString('[ OK ]', $output);
    $this->assertFileDoesNotExist('vendor/eddy-tooling.json', 'A failed install leaves no manifest, so the next run installs again.');
  }

  public function testComposerFailureKeepsManifest(): void {
    $this->mockComposer(3);
    $this->mockFunction('unlink', fn(string $path): bool => $path === 'vendor/eddy-tooling.json' ? FALSE : unlink($path), self::NAMESPACE);

    $output = $this->runMain(3);

    $this->assertStringContainsString('[FAIL] Unable to remove vendor/eddy-tooling.json.', $output);
    $this->assertStringContainsString('[FAIL] Unable to install drevops/eddy-tooling.', $output);
  }

  public function testManifestWriteFailure(): void {

    // A file where the directory belongs makes the manifest unwritable.
    File::dump('vendor', '');

    $this->mockPassthruNever(self::NAMESPACE);

    $output = $this->runMain(1);

    $this->assertStringContainsString('[FAIL] Unable to write vendor/eddy-tooling.json.', $output);
  }

  #[DataProvider('dataProviderDebug')]
  public function testDebug(int $exit_code): void {
    self::envSet('DEBUG', '1');
    $this->mockComposer($exit_code, 'Composer progress');

    $output = $this->runMain($exit_code);

    $this->assertSame([self::COMMAND], $this->commands, 'Debug mode streams the output instead of capturing it.');
    $this->assertSame(1, substr_count($output, 'Composer progress'));
  }

  public static function dataProviderDebug(): \Iterator {
    yield 'success' => [0];
    yield 'failure' => [2];
  }

  #[DataProvider('dataProviderGithubToken')]
  public function testGithubToken(?string $token, ?string $auth, string|false $expected_auth): void {
    if ($token !== NULL) {
      self::envSet('GITHUB_TOKEN', $token);
    }

    if ($auth !== NULL) {
      self::envSet('COMPOSER_AUTH', $auth);
    }

    $this->mockComposer();

    $this->runMain(0);

    $this->assertSame($expected_auth, self::envGet('COMPOSER_AUTH'));
  }

  public static function dataProviderGithubToken(): \Iterator {
    $token_auth = '{"github-oauth":{"github.com":"token123"}}';

    yield 'no token' => [NULL, NULL, FALSE];
    yield 'empty token' => ['', NULL, FALSE];
    yield 'token' => ['token123', NULL, $token_auth];
    yield 'token with empty auth' => ['token123', '', $token_auth];
    yield 'token with existing auth' => ['token123', '{"http-basic":{}}', '{"http-basic":{}}'];
  }

  #[DataProvider('dataProviderOutputColor')]
  public function testOutputColor(?string $term, bool $tty, bool $expected_color): void {
    if ($term !== NULL) {
      self::envSet('TERM', $term);
    }

    // The color check calls stream_isatty() once per printed line, or never
    // when it short-circuits, so the mock returns a fixed answer, not queued
    // responses.
    $this->mockFunction('stream_isatty', fn(): bool => $tty, self::NAMESPACE);
    $this->mockComposer();

    $output = $this->runMain(0);

    $this->assertSame($expected_color, str_contains($output, "\033[36m[INFO] Installing"));
    $this->assertSame($expected_color, str_contains($output, "\033[32m[ OK ] Installed"));
  }

  public static function dataProviderOutputColor(): \Iterator {
    yield 'terminal' => ['xterm', TRUE, TRUE];
    yield 'no terminal' => ['xterm', FALSE, FALSE];
    yield 'dumb terminal' => ['dumb', TRUE, FALSE];
    yield 'no TERM' => [NULL, TRUE, FALSE];
  }

  protected function runMain(int $expected_exit_code): string {
    $exit_code = 0;
    $output = $this->capture(function () use (&$exit_code): void {
      $exit_code = main();
    });

    $this->assertSame($expected_exit_code, $exit_code, 'Unexpected exit code. Output: ' . $output);

    return $output;
  }

  /**
   * Write the 'composer.dev.json' of the project, unless it would be empty.
   *
   * @param array<string, mixed> $content
   *   The manifest.
   */
  protected static function writeDevManifest(array $content): void {
    if ($content !== []) {
      File::dump('composer.dev.json', json_encode($content, JSON_THROW_ON_ERROR));
    }
  }

  /**
   * Write files into the project directory.
   *
   * @param array<string, string> $files
   *   File contents, keyed by path.
   */
  protected static function writeFiles(array $files): void {
    foreach ($files as $path => $content) {
      File::dump($path, $content);
    }
  }

  /**
   * Write the skills that the installed package ships.
   *
   * @param array<string, array<string, string>> $skills
   *   The files of each skill, keyed by the skill name and then by the path in
   *   the skill.
   */
  protected static function writeSkills(array $skills): void {
    foreach ($skills as $name => $files) {
      foreach ($files as $path => $content) {
        File::dump('vendor/drevops/eddy-tooling/skills/' . $name . '/' . $path, $content);
      }
    }
  }

  /**
   * Install the package with skills, into a project with a '.claude/'.
   *
   * @param array<string, array<string, string>> $skills
   *   The files of each skill, keyed by the skill name and then by the path in
   *   the skill.
   *
   * @return string
   *   The output of the install.
   */
  protected function installWithSkills(array $skills = self::SKILLS): string {
    File::mkdir('.claude', 0755);
    $this->mockComposer(skills: $skills);

    return $this->runMain(0);
  }

  /**
   * Mock the Composer run.
   *
   * @param int $exit_code
   *   The exit code Composer returns.
   * @param string $output
   *   The output Composer prints.
   * @param array<int, string> $bins
   *   The commands the installed package declares.
   * @param array<int, string> $watched_paths
   *   Paths whose existence is recorded when Composer runs.
   * @param string|null $installed
   *   The content of 'vendor/composer/installed.json' that Composer writes, or
   *   NULL to write none.
   * @param array<string, array<string, string>> $skills
   *   The files of each skill that the installed package ships, keyed by the
   *   skill name and then by the path in the skill.
   */
  protected function mockComposer(int $exit_code = 0, string $output = '', array $bins = self::BINS, array $watched_paths = [], ?string $installed = self::INSTALLED, array $skills = []): void {
    $this->mockFunction('passthru', function (string $command, mixed &...$args) use ($exit_code, $output, $bins, $watched_paths, $installed, $skills): null {
      // The installer passes the manifest to Composer in the COMPOSER
      // variable, so the command is recorded with it as a prefix.
      $this->commands[] = sprintf('COMPOSER=%s %s', escapeshellarg((string) getenv('COMPOSER')), $command);

      foreach ($watched_paths as $path) {
        $this->pathsAtComposerRun[$path] = File::exists($path) || is_link($path);
      }

      if ($exit_code === 0) {
        File::dump('vendor/drevops/eddy-tooling/composer.json', json_encode(['bin' => $bins], JSON_THROW_ON_ERROR));
        File::mkdir('vendor/bin', 0755);

        foreach ($bins as $bin) {
          File::dump('vendor/bin/' . basename($bin), '<?php');
        }

        if ($installed !== NULL) {
          File::dump('vendor/composer/installed.json', $installed);
        }

        self::writeSkills($skills);
      }

      echo $output;

      if (count($args) > 0) {
        $args[0] = $exit_code;
      }

      return NULL;
    }, self::NAMESPACE);
  }

}
