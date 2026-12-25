<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Installer\Github\BranchRename;
use DrevOps\Eddy\Installer\Github\Client;
use DrevOps\Eddy\Installer\Github\DefaultBranchPrompt;
use DrevOps\Eddy\Installer\Github\GithubSetup;
use DrevOps\Eddy\Installer\Tests\Traits\GitTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests the detection and the rename of an unversioned default branch.
 */
final class DefaultBranchTest extends UnitTestCase {

  use GitTrait;

  protected const string REPOSITORY = 'acme/widgets';

  /**
   * The requests other than GET that the fake client received.
   *
   * @var list<array{string, array<mixed>|null}>
   */
  protected array $writes = [];

  protected function setUp(): void {
    parent::setUp();
    chdir(self::$sut);
    self::envUnsetPrefix('INSTALL_');
    self::envSetMultiple(['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_SYSTEM' => '/dev/null']);
  }

  /**
   * @param array<string, array{int, mixed}> $responses
   * @param array<int, string> $branches
   */
  #[DataProvider('dataProviderCurrent')]
  public function testCurrent(?string $local, ?string $origin, array $responses, array $branches, ?string $workflow, ?string $expected): void {
    if ($local !== NULL) {
      $this->createRepository($local, $workflow ?? "#; Template.\non:\n  push:\n    branches:\n      - main\n");
    }

    if ($origin !== NULL) {
      self::gitRun(self::$sut, ['update-ref', 'refs/remotes/origin/' . $origin, 'HEAD']);
      self::gitRun(self::$sut, ['symbolic-ref', 'refs/remotes/origin/HEAD', 'refs/remotes/origin/' . $origin]);
    }

    $prompt = new DefaultBranchPrompt($this->github($responses), $branches);

    $this->assertSame($expected, $prompt->current(['github_repository' => $responses === [] ? NULL : self::REPOSITORY]));
  }

  public static function dataProviderCurrent(): \Iterator {
    $project = "on:\n  push:\n    branches:\n      - main\n";

    yield 'no repository' => [NULL, NULL, [], [], NULL, NULL];
    yield 'current branch main' => ['main', NULL, [], [], NULL, 'main'];
    yield 'current branch master' => ['master', NULL, [], [], NULL, 'master'];
    yield 'versioned current branch' => ['2.x', NULL, [], [], NULL, NULL];
    yield 'versioned current branch with 2 digits' => ['10.x', NULL, [], [], NULL, NULL];
    yield 'legacy Drupal branch' => ['7.x-1.x', NULL, [], [], NULL, '7.x-1.x'];
    yield 'origin before the current branch' => ['feature', 'main', [], [], NULL, 'main'];
    yield 'versioned origin before the current branch' => ['feature', '1.x', [], [], NULL, NULL];
    yield 'GitHub before origin' => ['feature', 'main', self::repositoryResponses('develop'), [], NULL, 'develop'];
    yield 'versioned GitHub before origin' => ['main', 'main', self::repositoryResponses('1.x'), [], NULL, NULL];
    yield 'GitHub without a clone' => [NULL, NULL, self::repositoryResponses('main'), [], NULL, 'main'];
    yield 'empty GitHub repository' => ['1.x', NULL, ['GET repos/acme/widgets/branches?per_page=1' => [200, []]] + self::repositoryResponses('main'), [], NULL, NULL];
    yield 'missing GitHub repository' => ['main', NULL, ['GET repos/acme/widgets' => [404, NULL]], [], NULL, 'main'];
    yield 'unreadable GitHub repository' => ['main', NULL, ['GET repos/acme/widgets' => [500, NULL]], [], NULL, 'main'];
    yield 'existing project' => ['main', NULL, [], [], $project, NULL];
    yield 'branch listed in INSTALL_BRANCHES' => ['main', NULL, [], ['main', '[0-9]+.x'], NULL, NULL];
    yield 'branch missing from INSTALL_BRANCHES' => ['main', NULL, [], ['2.x'], NULL, 'main'];
  }

  public function testCurrentOfExistingProjectInGithubCommand(): void {
    $this->createRepository('main', "on:\n  push:\n    branches:\n      - main\n");

    $this->assertSame('main', (new DefaultBranchPrompt($this->github([]), isOptional: TRUE))->current([]));
  }

  /**
   * @param array<int, string> $branches
   */
  #[DataProvider('dataProviderError')]
  public function testError(string $branch, array $branches, bool $is_optional, ?string $expected): void {
    $this->createRepository('main');
    self::gitRun(self::$sut, ['branch', '4.x']);
    self::gitRun(self::$sut, ['update-ref', 'refs/remotes/origin/5.x', 'HEAD']);

    $prompt = new DefaultBranchPrompt($this->github([
      'GET repos/acme/widgets/branches/6.x' => [200, ['name' => '6.x']],
      'GET repos/acme/widgets/branches/7.x' => [200, ['name' => '8.x']],
      'GET repos/acme/widgets/branches/9.x' => [500, ['message' => 'Server Error']],
    ] + self::repositoryResponses('main')), $branches, $is_optional);

    $this->assertSame($expected, self::callProtectedMethod($prompt, 'error', [$branch, ['github_repository' => self::REPOSITORY]]));
  }

  public static function dataProviderError(): \Iterator {
    $invalid = 'Default branch must be a number followed by .x, such as 1.x.';
    $taken = static fn(string $branch): string => sprintf('Branch %s already exists. Pick another name, or change the default branch by hand.', $branch);

    yield 'versioned' => ['1.x', [], FALSE, NULL];
    yield '2 digits' => ['10.x', [], FALSE, NULL];
    yield 'unversioned' => ['develop', [], FALSE, $invalid];
    yield 'version' => ['1.0.x', [], FALSE, $invalid];
    yield 'legacy' => ['7.x-1.x', [], FALSE, $invalid];
    yield 'empty' => ['', [], FALSE, $invalid];
    yield 'unchanged' => ['main', [], FALSE, $invalid];
    yield 'unchanged in the github command' => ['main', [], TRUE, NULL];
    yield 'other unversioned in the github command' => ['develop', [], TRUE, $invalid];
    yield 'outside INSTALL_BRANCHES' => ['1.x', ['2.x'], FALSE, 'INSTALL_BRANCHES does not include 1.x, so the workflows would not run on it.'];
    yield 'local branch' => ['4.x', [], FALSE, $taken('4.x')];
    yield 'branch of origin' => ['5.x', [], FALSE, $taken('5.x')];
    yield 'branch on GitHub' => ['6.x', [], FALSE, $taken('6.x')];
    yield 'old name of a renamed branch on GitHub' => ['7.x', [], FALSE, NULL];
    yield 'unreadable on GitHub' => ['9.x', [], FALSE, NULL];
  }

  public function testLocalUnborn(): void {
    self::gitInit(self::$sut, ['--initial-branch=main']);
    $rename = new BranchRename('main', '1.x');

    $this->assertTrue($rename->local());
    $this->assertTrue($rename->isDone());
    $this->assertSame('refs/heads/1.x', self::gitRun(self::$sut, ['symbolic-ref', 'HEAD']));
  }

  public function testLocalKeepsCommits(): void {
    $this->createRepository('main');
    $commit = self::gitRun(self::$sut, ['rev-parse', 'HEAD']);

    $this->assertTrue((new BranchRename('main', '1.x'))->local());
    $this->assertSame('1.x', self::gitRun(self::$sut, ['branch', '--format=%(refname:short)']));
    $this->assertSame($commit, self::gitRun(self::$sut, ['rev-parse', '1.x']));
  }

  public function testLocalKeepsExistingTarget(): void {
    $this->createRepository('main');
    self::gitRun(self::$sut, ['branch', '1.x']);
    $rename = new BranchRename('main', '1.x');

    try {
      $rename->local();
      $this->fail('An existing branch must stop the rename.');
    }
    catch (\Exception $exception) {
      $this->assertSame('The local branch 1.x already exists.', $exception->getMessage());
    }

    $this->assertFalse($rename->isDone());
    $this->assertSame('main', self::gitRun(self::$sut, ['symbolic-ref', '--short', 'HEAD']));
  }

  public function testLocalOutsideRepository(): void {
    $rename = new BranchRename('main', '1.x');

    $this->assertFalse($rename->local());
    $this->assertFalse($rename->isDone());
    $this->assertFalse($rename->isTaken());
    $this->assertFalse($rename->isOnOrigin());
  }

  public function testLocalAfterRemote(): void {
    $this->createRepository('main');
    self::gitCreateOrigin(self::$sut, self::$tmp . '/origin.git');
    self::gitRun(self::$sut, ['branch', '--set-upstream-to=origin/main', 'main']);
    $rename = new BranchRename('main', '1.x');
    $this->assertTrue($rename->isOnOrigin());

    $this->assertTrue($rename->local(TRUE));

    $this->assertSame('refs/remotes/origin/1.x', self::gitRun(self::$sut, ['symbolic-ref', 'refs/remotes/origin/HEAD']));
    $this->assertSame('origin/1.x', self::gitRun(self::$sut, ['rev-parse', '--abbrev-ref', '1.x@{upstream}']));
    $this->assertFalse($rename->isOnOrigin(), 'The old ref of origin is gone.');
  }

  #[DataProvider('dataProviderMayBeOnOrigin')]
  public function testMayBeOnOrigin(?string $origin_branch, bool $has_origin, bool $expected): void {
    $this->createRepository('main');
    $origin = self::$tmp . '/unfetched.git';

    if ($origin_branch !== NULL) {
      File::mkdir($origin);
      self::gitRun($origin, ['init', '--quiet', '--bare']);
      self::gitRun(self::$sut, ['push', '--quiet', $origin, 'main:refs/heads/' . $origin_branch]);
    }

    if ($has_origin) {
      self::gitRun(self::$sut, ['remote', 'add', 'origin', $origin]);
    }

    $rename = new BranchRename('main', '1.x');

    $this->assertFalse($rename->isOnOrigin(), 'The clone has no ref of origin.');
    $this->assertSame($expected, $rename->mayBeOnOrigin());
  }

  public static function dataProviderMayBeOnOrigin(): \Iterator {
    yield 'no origin' => [NULL, FALSE, FALSE];
    yield 'branch on an unfetched origin' => ['main', TRUE, TRUE];
    yield 'other branch on an unfetched origin' => ['develop', TRUE, FALSE];
    yield 'unreadable origin' => [NULL, TRUE, TRUE];
  }

  public function testSingleBranchClone(): void {
    $this->createRepository('main');
    self::gitCreateOrigin(self::$sut, self::$tmp . '/origin.git');
    self::gitRun(self::$sut, ['remote', 'set-branches', 'origin', 'main']);
    self::gitRun(self::$sut, ['remote', 'set-branches', '--add', 'origin', 'feature']);
    $rename = new BranchRename('main', '1.x');

    $command = sprintf('Run: git config --fixed-value --replace-all remote.origin.fetch %s %s', escapeshellarg('+refs/heads/1.x:refs/remotes/origin/1.x'), escapeshellarg('+refs/heads/main:refs/remotes/origin/main'));
    $this->assertSame($command, $rename->steps(TRUE, NULL)[2]);

    $rename->local(TRUE);

    $this->assertSame("+refs/heads/1.x:refs/remotes/origin/1.x\n+refs/heads/feature:refs/remotes/origin/feature", self::gitRun(self::$sut, ['config', '--get-all', 'remote.origin.fetch']));
  }

  #[DataProvider('dataProviderFollowUpsWorkflows')]
  public function testFollowUpsWorkflows(string $audit_branch, string $expected): void {
    $this->createRepository('main', "on:\n  push:\n    branches:\n      - '[0-9]+.x'\n");
    File::dump(self::$sut . '/.github/workflows/audit.yml', "on:\n  push:\n    branches:\n" . $audit_branch);

    $lines = (new BranchRename('main', '1.x'))->followUps(new Client(static fn(): array => ['status' => 404, 'body' => NULL, 'message' => '']), self::REPOSITORY);

    $this->assertSame($expected, $lines[0]);
  }

  public static function dataProviderFollowUpsWorkflows(): \Iterator {
    yield 'only the old branch' => ["      - main\n", 'Add 1.x to the branch filters in .github/workflows, or CI does not run on it'];
    yield 'both branches' => ["      - main\n      - 1.x\n", 'Remove main from the branch filters in .github/workflows'];
  }

  /**
   * @param array<string, array{int, mixed}> $responses
   * @param list<string> $expected
   */
  #[DataProvider('dataProviderConfigure')]
  public function testConfigure(array $responses, string $workflow, array $expected, ?string $expected_error, bool $expected_done): void {
    $this->createRepository('main', $workflow);
    $rename = new BranchRename('main', '1.x');
    $github = $this->github($responses + self::repositoryResponses('main'));

    try {
      $lines = $github->configure(self::settings($rename));
      $this->assertNull($expected_error);
    }
    catch (\Exception $exception) {
      $this->assertNotNull($expected_error, $exception->getMessage());
      $lines = explode("\n", $exception->getMessage());
    }

    $this->assertSame($expected_error === NULL ? $expected : [$expected_error], $lines);
    $this->assertSame($expected_done, $rename->isDone());
    $this->assertSame($expected_done ? '1.x' : 'main', self::gitRun(self::$sut, ['symbolic-ref', '--short', 'HEAD']));
  }

  public static function dataProviderConfigure(): \Iterator {
    $pattern = "on:\n  push:\n    branches:\n      - '[0-9]+.x'\n";
    $rename = ['POST repos/acme/widgets/branches/main/rename' => [201, ['name' => '1.x']]];
    $renamed = 'Default branch: renamed main to 1.x on GitHub and in this clone';
    $checks = [
      'Default branch: In every other clone, run: git branch -m main 1.x && git fetch origin && git branch -u origin/1.x 1.x && git remote set-head origin -a',
      'Default branch: Check the rulesets, the deployment environments and the external services that name main',
    ];

    yield 'renamed' => [$rename, $pattern, [$renamed, ...$checks], NULL, TRUE];
    yield 'DEPLOY_BRANCH set' => [
      $rename + ['GET repos/acme/widgets/actions/variables/DEPLOY_BRANCH' => [200, ['value' => '1.x']]],
      $pattern,
      [$renamed, 'Default branch: Review the DEPLOY_BRANCH repository variable: it deploys the default branch as 1.x. Delete it to deploy 1.x under its own name', ...$checks],
      NULL,
      TRUE,
    ];
    yield 'DEPLOY_BRANCH unreadable' => [
      $rename + ['GET repos/acme/widgets/actions/variables/DEPLOY_BRANCH' => [403, NULL]],
      $pattern,
      [$renamed, 'Default branch: Review the DEPLOY_BRANCH repository variable, if you set it: it renames the default branch when it deploys', ...$checks],
      NULL,
      TRUE,
    ];
    yield 'workflows without the new branch' => [$rename, "on:\n  push:\n    branches:\n      - main\n", [$renamed, 'Default branch: Add 1.x to the branch filters in .github/workflows, or CI does not run on it', ...$checks], NULL, TRUE];
    yield 'workflows with both branches' => [$rename, "on:\n  push:\n    branches:\n      - main\n      - '[0-9]+.x'\n", [$renamed, 'Default branch: Remove main from the branch filters in .github/workflows', ...$checks], NULL, TRUE];
    yield 'not enough permission' => [['POST repos/acme/widgets/branches/main/rename' => [403, NULL]], $pattern, ['Default branch: skipped (token lacks Administration: write and Contents: write)'], NULL, FALSE];
    yield 'existing target' => [$rename + ['GET repos/acme/widgets/branches/1.x' => [200, ['name' => '1.x']]], $pattern, [], 'Default branch: failed (branch 1.x already exists, so pick another name or change the default branch by hand)', FALSE];
    yield 'refused' => [['POST repos/acme/widgets/branches/main/rename' => [422, ['message' => 'Validation Failed']]], $pattern, [], 'Default branch: failed (HTTP 422 Validation Failed)', FALSE];
    yield 'other default branch' => [$rename + self::repositoryResponses('develop'), $pattern, [], 'Default branch: failed (the default branch on GitHub is develop, not main)', FALSE];
  }

  public function testConfigurePassesNewNameToSettings(): void {
    $path = 'repos/acme/widgets/environments/canary';
    $github = $this->github([
      'POST repos/acme/widgets/branches/main/rename' => [201, ['name' => '1.x']],
      'GET user' => [200, ['id' => 42]],
      'PUT repos/acme/widgets/environments/release' => [200, []],
      'POST repos/acme/widgets/environments/release/deployment-branch-policies' => [200, []],
      'PUT ' . $path => [200, []],
      'POST ' . $path . '/deployment-branch-policies' => [200, []],
      'GET repos/acme/widgets/environments?per_page=100&page=1' => [200, ['environments' => []]],
      'GET repos/acme/widgets/actions/secrets?per_page=100&page=1' => [200, ['secrets' => []]],
    ] + self::repositoryResponses('main'));

    $github->configure(['settings' => ['release_environment']] + self::settings(new BranchRename('main', '1.x')));

    $this->assertSame(['POST repos/acme/widgets/branches/main/rename', ['new_name' => '1.x']], $this->writes[0], 'The rename goes first.');
    $this->assertNotContains(['POST ' . $path . '/deployment-branch-policies', ['name' => 'main', 'type' => 'branch']], $this->writes);
  }

  public function testConfigureReportsFailedLocalRename(): void {
    $this->createRepository('main');
    self::gitRun(self::$sut, ['branch', '1.x']);
    $github = $this->github(['POST repos/acme/widgets/branches/main/rename' => [201, []]] + self::repositoryResponses('main'));

    $lines = $github->configure(self::settings(new BranchRename('main', '1.x')));

    $this->assertSame('Default branch: renamed main to 1.x on GitHub only, so rename it in this clone by hand. The local branch 1.x already exists.', $lines[0]);
  }

  public function testConfigureRenamesBeforeFirstPush(): void {
    $remote = self::$tmp . '/remote';
    File::mkdir($remote . '/acme');
    self::gitRun($remote, ['init', '--bare', '--quiet', 'acme/widgets.git']);
    self::envSet('INSTALL_GITHUB_URL', 'file://' . (str_starts_with($remote, '/') ? '' : '/') . str_replace('\\', '/', $remote));
    self::gitInit(self::$sut, ['--initial-branch=main']);
    File::dump(self::$sut . '/README.md', 'Widgets');
    $rename = new BranchRename('main', '1.x');

    $lines = $this->github(['GET repos/acme/widgets/branches?per_page=1' => [200, []]] + self::repositoryResponses('main'))->configure(['create' => TRUE] + self::settings($rename));

    $this->assertSame(['Default branch: renamed main to 1.x before the first push', 'Push: pushed 1.x, committed the project'], $lines);
    $this->assertSame([], $this->writes, 'A repository with no commits has no branch to rename.');
    $this->assertSame('1.x', self::gitRun($remote . '/acme/widgets.git', ['branch', '--format=%(refname:short)']));
  }

  /**
   * @param array<string, array{int, mixed}> $responses
   * @param list<string> $expected
   */
  #[DataProvider('dataProviderPlan')]
  public function testPlan(string $default_branch, ?BranchRename $rename, array $responses, array $expected): void {
    $this->createRepository($default_branch);

    $this->assertSame($expected, $this->github($responses + self::repositoryResponses($default_branch))->plan(self::settings($rename)));
    $this->assertSame([], $this->writes, 'A dry run sends no write.');
    $this->assertSame($default_branch, self::gitRun(self::$sut, ['symbolic-ref', '--short', 'HEAD']));
  }

  public static function dataProviderPlan(): \Iterator {
    yield 'versioned' => ['1.x', NULL, [], []];
    yield 'unversioned' => ['main', NULL, [], ['SETTING default_branch KEEP main']];
    yield 'rename' => ['main', new BranchRename('main', '1.x'), [], ['SETTING default_branch SET main -> 1.x']];
    yield 'existing target' => ['main', new BranchRename('main', '1.x'), ['GET repos/acme/widgets/branches/1.x' => [200, ['name' => '1.x']]], ['UNREADABLE default_branch (branch 1.x already exists, so pick another name or change the default branch by hand)']];
  }

  /**
   * @param array<string, string> $answers
   * @param list<string> $expected
   */
  #[DataProvider('dataProviderManualSteps')]
  public function testManualSteps(string $branch, bool $has_origin, array $answers, array $expected): void {
    $this->createRepository($branch, "#; Template.\non:\n  push:\n    branches:\n      - '[0-9]+.x'\n");

    if ($has_origin) {
      self::gitCreateOrigin(self::$sut, self::$tmp . '/origin.git', $branch);
    }

    $prompt = new DefaultBranchPrompt($this->github(self::repositoryResponses($branch)));

    $this->assertTrue($prompt->isPending($answers));
    $this->assertSame($expected, array_slice(explode("\n", $prompt->manualSteps($answers)), 1));
  }

  public static function dataProviderManualSteps(): \Iterator {
    $review = 'Review the DEPLOY_BRANCH repository variable, and the rulesets, the deployment environments and the external services that name the old branch';
    $uncovered = static fn(int $number, string $branch = 'main'): string => sprintf('  %d. Until the rename, CI does not run on %s, because the branch filters in .github/workflows leave it out', $number, $branch);
    $remote = static fn(string $to): array => ['  2. Run: git branch -m main ' . $to, '  3. Run: git fetch origin', sprintf('  4. Run: git branch -u origin/%1$s %1$s', $to), '  5. Run: git remote set-head origin -a', '  6. ' . $review];

    yield 'local only' => ['main', FALSE, [], ['  1. Run: git branch -m main 1.x', $uncovered(2)]];
    yield 'branch with shell operators' => ['a;b', FALSE, [], ['  1. Run: git branch -m ' . escapeshellarg('a;b') . ' 1.x', $uncovered(2, 'a;b')]];
    yield 'other git host' => ['main', TRUE, [], ['  1. Rename main to 1.x on your git host', ...$remote('1.x'), $uncovered(7)]];
    yield 'GitHub' => ['main', FALSE, ['github_repository' => self::REPOSITORY, 'default_branch' => '2.x'], ['  1. Rename main to 2.x under Default branch at https://github.com/acme/widgets/settings', ...$remote('2.x'), $uncovered(7)]];
  }

  /**
   * Create a repository with 1 commit that holds a test workflow.
   */
  protected function createRepository(string $branch, string $workflow = "#; Template.\n"): void {
    self::gitCopyFixture($branch . "\n" . $workflow, self::$sut, static function (string $dir) use ($branch, $workflow): void {
      File::dump($dir . '/.github/workflows/test.yml', $workflow);
      self::gitInit($dir, ['--quiet', '--initial-branch=' . $branch]);
      self::gitRun($dir, ['add', '--all']);
      self::gitRun($dir, ['commit', '--quiet', '--message', 'Initial commit.']);
    });
  }

  /**
   * Build a setup whose requests a map of responses answers.
   *
   * @param array<string, array{int, mixed}> $responses
   *   Map of 'METHOD path' to the status and the body. Any other request
   *   answers 404.
   */
  protected function github(array $responses): GithubSetup {
    return new GithubSetup(new Client(function (string $method, string $path, ?array $body = NULL) use ($responses): array {
      if ($method !== 'GET') {
        $this->writes[] = [$method . ' ' . $path, $body];
      }

      [$status, $payload] = $responses[$method . ' ' . $path] ?? [404, NULL];

      return ['status' => $status, 'body' => $payload, 'message' => is_array($payload) && is_string($payload['message'] ?? NULL) ? $payload['message'] : ''];
    }));
  }

  /**
   * @return array<string, array{int, mixed}>
   *   The responses of a repository with commits.
   */
  protected static function repositoryResponses(string $default_branch): array {
    return [
      'GET repos/acme/widgets' => [200, ['private' => FALSE, 'default_branch' => $default_branch]],
      'GET repos/acme/widgets/branches?per_page=1' => [200, [['name' => $default_branch]]],
    ];
  }

  /**
   * @return array{repository: string, create: bool, visibility: null, settings: list<string>, labels_prune: bool, branch_rename: \DrevOps\Eddy\Installer\Github\BranchRename|null}
   *   The settings of a setup that applies nothing but the rename.
   */
  protected static function settings(?BranchRename $rename): array {
    return ['repository' => self::REPOSITORY, 'create' => FALSE, 'visibility' => NULL, 'settings' => [], 'labels_prune' => FALSE, 'branch_rename' => $rename];
  }

}
