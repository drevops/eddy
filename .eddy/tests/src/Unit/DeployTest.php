<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Process\Process;

#[RunTestsInSeparateProcesses]
#[Group('p0')]
final class DeployTest extends UnitTestCase {

  /**
   * The SSH remote that the tests deploy to.
   */
  protected const string REMOTE = 'git@git.drupal.org:project/test.git';

  /**
   * The commit that the run deploys.
   */
  protected const string COMMIT = '1111111111111111111111111111111111111111';

  /**
   * The fetch of the branches of 'origin' that every run starts with.
   */
  protected const string FETCH = "git fetch --prune --no-tags origin '+refs/heads/*:refs/remotes/origin/*'";

  protected function setUp(): void {
    parent::setUp();

    // The script writes the pinned host keys under the home directory.
    self::envSet('HOME', self::home());
    self::envUnset('GIT_SSH_COMMAND');

    // A run counts as a run by hand unless a test passes the CI values.
    foreach (['DEPLOY_REF', 'DEPLOY_COMMIT', 'DEPLOY_DEFAULT_BRANCH', 'DEPLOY_BRANCH', 'DEPLOY_TAG', 'GITHUB_TOKEN', 'GITHUB_ACTIONS', 'DEBUG'] as $variable) {
      self::envUnset($variable);
    }
  }

  #[DataProvider('dataProviderDeploySkipsWhenProceedIsNotOne')]
  public function testDeploySkipsWhenProceedIsNotOne(?string $deploy_proceed): void {
    self::envSet('DEPLOY_USER_NAME', 'Test User');
    self::envSet('DEPLOY_USER_EMAIL', 'test@example.com');
    self::envSet('DEPLOY_REMOTE', 'git@git.drupal.org:project/test.git');

    if ($deploy_proceed !== NULL) {
      self::envSet('DEPLOY_PROCEED', $deploy_proceed);
    }

    $this->mockLocalBranch();
    $this->mockQuit(0);

    $output = $this->runCommand('eddy-deploy', 0);

    $this->assertStringContainsString('DEPLOY', $output);
    $this->assertStringContainsString('Skip deployment because DEPLOY_PROCEED is not set to 1', $output);
  }

  public static function dataProviderDeploySkipsWhenProceedIsNotOne(): \Iterator {
    yield 'unset' => [NULL];
    yield 'zero' => ['0'];
  }

  #[DataProvider('dataProviderDeployProceed')]
  public function testDeployProceed(string $deploy_branch, string $git_user_name, string $git_user_email): void {
    $deploy_remote = 'git@git.drupal.org:project/test.git';

    self::envSet('DEPLOY_USER_NAME', 'Deploy Bot');
    self::envSet('DEPLOY_USER_EMAIL', 'deploy@example.com');
    self::envSet('DEPLOY_REMOTE', $deploy_remote);
    self::envSet('DEPLOY_PROCEED', '1');

    if ($deploy_branch !== '') {
      self::envSet('DEPLOY_BRANCH', $deploy_branch);
    }

    $this->mockShellExecOutputs(['git config --global user.name' => $git_user_name, 'git config --global user.email' => $git_user_email]);
    $this->mockLocalBranch('main', $deploy_branch);

    $passthru_responses = [];

    if (trim($git_user_name) === '') {
      $passthru_responses[] = ['cmd' => sprintf('git config --global user.name %s', escapeshellarg('Deploy Bot'))];
    }

    if (trim($git_user_email) === '') {
      $passthru_responses[] = ['cmd' => sprintf('git config --global user.email %s', escapeshellarg('deploy@example.com'))];
    }

    $passthru_responses[] = ['cmd' => 'git config --global push.default matching'];

    $passthru_responses[] = ['cmd' => sprintf('git remote add deployremote %s', escapeshellarg($deploy_remote))];

    $effective_branch = $deploy_branch !== '' ? $deploy_branch : 'main';
    $passthru_responses[] = ['cmd' => sprintf('git push --force deployremote %s', escapeshellarg(self::COMMIT . ':refs/heads/' . $effective_branch))];

    // A push of tags would be an unexpected call.
    $this->mockPassthruMultiple($passthru_responses);

    $output = $this->runCommand('eddy-deploy');

    $this->assertStringContainsString('DEPLOY', $output);
    $this->assertStringContainsString('Pushing code to branch ' . $effective_branch, $output);
    $this->assertStringContainsString('Code pushed to ' . $deploy_remote . ':' . $effective_branch, $output);
    $this->assertStringContainsString('DEPLOY COMPLETE', $output);
    $this->assertStringContainsString('Remote URL    : ' . $deploy_remote, $output);
    $this->assertStringContainsString('Remote branch : ' . $effective_branch, $output);
  }

  public static function dataProviderDeployProceed(): \Iterator {
    yield 'custom branch, no existing git config' => [
      'deploy_branch' => '1.x',
      'git_user_name' => '',
      'git_user_email' => '',
    ];
    yield 'auto-detect branch, existing git config' => [
      'deploy_branch' => '',
      'git_user_name' => 'Existing User',
      'git_user_email' => 'existing@example.com',
    ];
    yield 'custom branch, existing user name only' => [
      'deploy_branch' => '2.x',
      'git_user_name' => 'Existing User',
      'git_user_email' => '',
    ];
    yield 'auto-detect branch, existing email only' => [
      'deploy_branch' => '',
      'git_user_name' => '',
      'git_user_email' => 'existing@example.com',
    ];
  }

  public function testDeployDetachedHeadWithoutBranch(): void {
    self::envSet('DEPLOY_USER_NAME', 'Deploy Bot');
    self::envSet('DEPLOY_USER_EMAIL', 'deploy@example.com');
    self::envSet('DEPLOY_REMOTE', 'git@git.drupal.org:project/test.git');
    self::envSet('DEPLOY_PROCEED', '1');
    // A destination branch no longer stands in for the branch being deployed.
    self::envSet('DEPLOY_BRANCH', '1.x');

    $this->mockProcOpenOutputs([self::gitKey('symbolic-ref', '--quiet', 'HEAD') => [[], 128]]);
    $this->mockPassthruNever();
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-deploy', 1);

    $this->assertStringContainsString('[FAIL] Unable to determine the branch to deploy because HEAD is detached. Check out a branch, or set DEPLOY_REF and DEPLOY_COMMIT.', $output);
  }

  /**
   * @param array<string, array{0: list<string>, 1: int}> $git
   */
  #[DataProvider('dataProviderDeployLocalBranchNotPushed')]
  public function testDeployLocalBranchNotPushed(array $git, string $expected_error): void {
    self::envSet('DEPLOY_USER_NAME', 'Deploy Bot');
    self::envSet('DEPLOY_USER_EMAIL', 'deploy@example.com');
    self::envSet('DEPLOY_REMOTE', 'git@git.drupal.org:project/test.git');
    self::envSet('DEPLOY_PROCEED', '1');

    $this->mockProcOpenOutputs($git + self::localGit() + [
      self::gitKey('symbolic-ref', '--quiet', 'HEAD') => [['refs/heads/main'], 0],
      self::gitKey('rev-parse', 'HEAD') => [[self::COMMIT], 0],
      self::gitKey('tag', '--points-at', self::COMMIT) => [[], 0],
    ]);
    $this->mockPassthruMultiple([['cmd' => self::FETCH]]);
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-deploy', 1);

    $this->assertStringContainsString('[FAIL] ' . $expected_error, $output);
    $this->assertStringNotContainsString('Pushing', $output);
  }

  public static function dataProviderDeployLocalBranchNotPushed(): \Iterator {
    $tip = self::gitKey('rev-parse', '--verify', '--quiet', 'refs/remotes/origin/main');
    $ancestor = self::gitKey('merge-base', '--is-ancestor', self::COMMIT, 'refs/remotes/origin/main');

    yield 'commits not pushed' => [[$tip => [['2222222222222222222222222222222222222222'], 0], $ancestor => [[], 1]], "Branch 'main' has commits that are not on origin. Push them, then deploy again."];
    yield 'behind origin' => [[$tip => [['2222222222222222222222222222222222222222'], 0], $ancestor => [[], 0]], "Branch 'main' is behind origin. Pull it, then deploy again."];
    yield 'branch not on origin' => [[$tip => [[], 1]], "Branch 'main' is not on origin. Push it, then deploy again."];
  }

  public function testDeployLocalTagMissing(): void {
    self::envSet('DEPLOY_USER_NAME', 'Deploy Bot');
    self::envSet('DEPLOY_USER_EMAIL', 'deploy@example.com');
    self::envSet('DEPLOY_REMOTE', 'git@git.drupal.org:project/test.git');
    self::envSet('DEPLOY_TAG', '1.2.0');

    $this->mockProcOpenOutputs([self::gitKey('rev-parse', '--verify', '--quiet', 'refs/tags/1.2.0^{commit}') => [[], 1]]);
    $this->mockPassthruNever();
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-deploy', 1);

    $this->assertStringContainsString("[FAIL] Tag '1.2.0' does not exist.", $output);
  }

  /**
   * @param array<string, array{0: list<string>, 1: int}> $origin_head
   */
  #[DataProvider('dataProviderDeployLocalDefaultBranch')]
  public function testDeployLocalDefaultBranch(?string $default_branch, array $origin_head, ?string $expected_error): void {
    self::envSet('DEPLOY_USER_NAME', 'Deploy Bot');
    self::envSet('DEPLOY_USER_EMAIL', 'deploy@example.com');
    self::envSet('DEPLOY_REMOTE', 'git@git.drupal.org:project/test.git');
    // 'develop' deploys to '1.x' only when it's the default branch.
    self::envSet('DEPLOY_BRANCH', '1.x');

    if ($default_branch !== NULL) {
      self::envSet('DEPLOY_DEFAULT_BRANCH', $default_branch);
    }

    $this->mockProcOpenOutputs($origin_head + [
      self::gitKey('remote', 'set-head', 'origin', '--auto') => [[], 0],
      self::gitKey('symbolic-ref', '--quiet', 'HEAD') => [['refs/heads/develop'], 0],
      self::gitKey('rev-parse', 'HEAD') => [[self::COMMIT], 0],
      self::gitKey('tag', '--points-at', self::COMMIT) => [[], 0],
      self::gitKey('rev-parse', '--verify', '--quiet', 'refs/remotes/origin/develop') => [[self::COMMIT], 0],
      self::gitKey('show-ref', '--verify', '--quiet', 'refs/remotes/origin/1.x') => [[], 1],
    ]);

    // The default branch is read after the fetch, which refreshes 'origin'.
    $this->mockPassthruMultiple([['cmd' => self::FETCH]]);

    if ($expected_error !== NULL) {
      $this->mockQuit(1);

      $output = $this->runCommand('eddy-deploy', 1);

      $this->assertStringContainsString('[FAIL] ' . $expected_error, $output);

      return;
    }

    $this->mockQuit(0);

    $output = $this->runCommand('eddy-deploy', 0);

    $this->assertStringContainsString(sprintf('Commit %s is the tip of develop, which deploys to branch 1.x.', self::COMMIT), $output);
  }

  public static function dataProviderDeployLocalDefaultBranch(): \Iterator {
    $origin_head = self::gitKey('symbolic-ref', '--quiet', 'refs/remotes/origin/HEAD');
    $unknown = 'Unable to determine the default branch of origin. Set DEPLOY_DEFAULT_BRANCH, or run "git remote set-head origin --auto".';

    yield 'set by the variable' => ['develop', [], NULL];
    yield 'read from origin' => [NULL, [$origin_head => [['refs/remotes/origin/develop'], 0]], NULL];
    yield 'origin has no HEAD' => [NULL, [$origin_head => [[], 1]], $unknown];
    yield 'origin HEAD outside origin' => [NULL, [$origin_head => [['refs/remotes/upstream/develop'], 0]], $unknown];
  }

  #[DataProvider('dataProviderDeployTag')]
  public function testDeployTag(string $deploy_branch): void {
    $deploy_remote = 'git@git.drupal.org:project/test.git';

    self::envSet('DEPLOY_USER_NAME', 'Deploy Bot');
    self::envSet('DEPLOY_USER_EMAIL', 'deploy@example.com');
    self::envSet('DEPLOY_REMOTE', $deploy_remote);
    self::envSet('DEPLOY_PROCEED', '1');
    self::envSet('DEPLOY_TAG', '1.2.0');

    if ($deploy_branch !== '') {
      self::envSet('DEPLOY_BRANCH', $deploy_branch);
    }

    $this->mockShellExecOutputs(['git config --global user.name' => 'Existing', 'git config --global user.email' => 'existing@example.com']);
    // The checked out branch is never read, so a tag deploys from any branch.
    $this->mockLocalTag('1.2.0');

    // A branch push or a push of every tag would be an unexpected call.
    $this->mockPassthruMultiple([
      ['cmd' => 'git config --global push.default matching'],
      ['cmd' => sprintf('git remote add deployremote %s', escapeshellarg($deploy_remote))],
      ['cmd' => sprintf('git push --force deployremote %s', escapeshellarg('refs/tags/1.2.0'))],
    ]);

    $output = $this->runCommand('eddy-deploy');

    $this->assertStringContainsString('Pushing tag 1.2.0', $output);
    $this->assertStringContainsString('Tag pushed to ' . $deploy_remote . ':1.2.0', $output);
    $this->assertStringContainsString('DEPLOY COMPLETE', $output);
    $this->assertStringContainsString('Remote tag    : 1.2.0', $output);
    $this->assertStringNotContainsString('Remote branch', $output);
  }

  public static function dataProviderDeployTag(): \Iterator {
    yield 'tag' => [
      'deploy_branch' => '',
    ];
    yield 'tag with a branch set' => [
      'deploy_branch' => '1.x',
    ];
  }

  /**
   * @param array<string, array{0: list<string>, 1: int}> $git
   */
  #[DataProvider('dataProviderDeployRef')]
  public function testDeployRef(string $ref, string $deploy_branch, array $git, string $expected_push, string $expected_output): void {
    $deploy_remote = 'https://example.com/project.git';
    $this->setRefEnvironment($deploy_remote, $ref);
    self::envSet('DEPLOY_BRANCH', $deploy_branch);
    // A run of a ref decides the tag itself.
    self::envSet('DEPLOY_TAG', '9.9.9');

    $this->mockProcOpenOutputs($git);
    $this->mockShellExecOutputs(['git config --global user.name' => 'Existing', 'git config --global user.email' => 'existing@example.com']);
    $this->mockPassthruMultiple([
      ['cmd' => self::FETCH],
      ['cmd' => 'git config --global push.default matching'],
      ['cmd' => sprintf('git remote add deployremote %s', escapeshellarg($deploy_remote))],
      ['cmd' => sprintf('git push --force deployremote %s', escapeshellarg($expected_push))],
    ]);

    $output = $this->runCommand('eddy-deploy');

    $this->assertStringContainsString('[ OK ] Fetched the branches of origin.', $output);
    $this->assertStringContainsString($expected_output, $output);
    $this->assertStringContainsString('DEPLOY COMPLETE', $output);
  }

  public static function dataProviderDeployRef(): \Iterator {
    yield 'version tag' => [
      'ref' => '1.2.3',
      'deploy_branch' => '',
      'git' => [self::gitKey('tag', '--points-at', self::COMMIT) => [['1.2.3'], 0], self::gitKey('for-each-ref', '--format=%(refname:strip=3)', 'refs/remotes/origin/') => [['main'], 0], self::gitKey('merge-base', '--is-ancestor', self::COMMIT, 'refs/remotes/origin/main') => [[], 0]],
      'expected_push' => 'refs/tags/1.2.3',
      'expected_output' => 'Remote tag    : 1.2.3',
    ];
    yield 'default branch renamed' => [
      'ref' => 'main',
      'deploy_branch' => '1.x',
      'git' => [self::gitKey('tag', '--points-at', self::COMMIT) => [[], 0], self::gitKey('rev-parse', '--verify', '--quiet', 'refs/remotes/origin/main') => [[self::COMMIT], 0], self::gitKey('show-ref', '--verify', '--quiet', 'refs/remotes/origin/1.x') => [[], 1]],
      'expected_push' => self::COMMIT . ':refs/heads/1.x',
      'expected_output' => 'Remote branch : 1.x',
    ];
    yield 'other branch keeps its name' => [
      'ref' => 'feature/x',
      'deploy_branch' => '1.x',
      'git' => [self::gitKey('tag', '--points-at', self::COMMIT) => [[], 0], self::gitKey('rev-parse', '--verify', '--quiet', 'refs/remotes/origin/feature/x') => [[self::COMMIT], 0]],
      'expected_push' => self::COMMIT . ':refs/heads/feature/x',
      'expected_output' => 'Remote branch : feature/x',
    ];
  }

  public function testDeployRefSkipsMovedBranch(): void {
    $this->setRefEnvironment('https://example.com/project.git', 'feature/x');
    $this->mockProcOpenOutputs([self::gitKey('tag', '--points-at', self::COMMIT) => [[], 0], self::gitKey('rev-parse', '--verify', '--quiet', 'refs/remotes/origin/feature/x') => [['2222222222222222222222222222222222222222'], 0]]);
    $this->mockPassthruMultiple([['cmd' => self::FETCH]]);
    $this->mockQuit(0);

    $output = $this->runCommand('eddy-deploy', 0);

    $this->assertStringContainsString(sprintf('Skip deployment because %s is no longer the tip of feature/x.', self::COMMIT), $output);
  }

  /**
   * @param array<string, array{0: list<string>, 1: int}> $git
   */
  #[DataProvider('dataProviderDeployRefMissingValue')]
  public function testDeployRefMissingValue(string $variable, array $git, string $expected_error, bool $fetches = FALSE): void {
    $this->setRefEnvironment('https://example.com/project.git', 'main');
    self::envUnset($variable);
    $this->mockProcOpenOutputs($git);
    $this->mockPassthruMultiple($fetches ? [['cmd' => self::FETCH]] : []);
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-deploy', 1);

    $this->assertStringContainsString($expected_error, $output);
    $this->assertStringNotContainsString('Pushing', $output);
  }

  public static function dataProviderDeployRefMissingValue(): \Iterator {
    // A CI run that passes an empty ref must not deploy as a run by hand.
    yield 'ref' => ['DEPLOY_REF', [], 'Missing required value for DEPLOY_REF.'];
    yield 'commit' => ['DEPLOY_COMMIT', [], 'Missing required value for DEPLOY_COMMIT.'];
    yield 'default branch, with no origin HEAD to read it from' => ['DEPLOY_DEFAULT_BRANCH', [self::gitKey('remote', 'set-head', 'origin', '--auto') => [[], 1], self::gitKey('symbolic-ref', '--quiet', 'refs/remotes/origin/HEAD') => [[], 1]], 'Unable to determine the default branch of origin.', TRUE];
  }

  /**
   * Set the variables that the CI workflow passes for a run of a ref.
   */
  protected function setRefEnvironment(string $deploy_remote, string $ref): void {
    self::envSet('DEPLOY_USER_NAME', 'Deploy Bot');
    self::envSet('DEPLOY_USER_EMAIL', 'deploy@example.com');
    self::envSet('DEPLOY_REMOTE', $deploy_remote);
    self::envSet('DEPLOY_PROCEED', '1');
    self::envSet('DEPLOY_REF', $ref);
    self::envSet('DEPLOY_COMMIT', self::COMMIT);
    self::envSet('DEPLOY_DEFAULT_BRANCH', 'main');
    self::envUnset('GITHUB_TOKEN');
    self::envUnset('GITHUB_ACTIONS');
    self::envUnset('DEBUG');
  }

  /**
   * Build the key of a git command for mockProcOpenOutputs().
   */
  protected static function gitKey(string ...$arguments): string {
    return implode(' ', ['git', ...$arguments]);
  }

  /**
   * Mock git for a run by hand on a branch whose commits are all pushed.
   *
   * @param string $branch
   *   The checked out branch.
   * @param string $deploy_branch
   *   The value of DEPLOY_BRANCH, which renames the destination of 'main'.
   */
  protected function mockLocalBranch(string $branch = 'main', string $deploy_branch = ''): void {
    $git = self::localGit() + [
      self::gitKey('symbolic-ref', '--quiet', 'HEAD') => [['refs/heads/' . $branch], 0],
      self::gitKey('rev-parse', 'HEAD') => [[self::COMMIT], 0],
      self::gitKey('tag', '--points-at', self::COMMIT) => [[], 0],
      self::gitKey('rev-parse', '--verify', '--quiet', 'refs/remotes/origin/' . $branch) => [[self::COMMIT], 0],
    ];

    if ($branch === 'main' && $deploy_branch !== '' && $deploy_branch !== 'main') {
      $git[self::gitKey('show-ref', '--verify', '--quiet', 'refs/remotes/origin/' . $deploy_branch)] = [[], 1];
    }

    $this->mockProcOpenOutputs($git);
    $this->mockPassthruMultiple([['cmd' => self::FETCH]]);
  }

  /**
   * Mock git for a run by hand of a version tag on 'main'.
   */
  protected function mockLocalTag(string $tag): void {
    $this->mockProcOpenOutputs(self::localGit() + [
      self::gitKey('rev-parse', '--verify', '--quiet', 'refs/tags/' . $tag . '^{commit}') => [[self::COMMIT], 0],
      self::gitKey('tag', '--points-at', self::COMMIT) => [[$tag], 0],
      self::gitKey('for-each-ref', '--format=%(refname:strip=3)', 'refs/remotes/origin/') => [['main'], 0],
      self::gitKey('merge-base', '--is-ancestor', self::COMMIT, 'refs/remotes/origin/main') => [[], 0],
    ]);
    $this->mockPassthruMultiple([['cmd' => self::FETCH]]);
  }

  /**
   * The git answers that every run by hand reads.
   *
   * @return array<string, array{0: list<string>, 1: int}>
   *   The git results.
   */
  protected static function localGit(): array {
    return [
      self::gitKey('remote', 'set-head', 'origin', '--auto') => [[], 0],
      self::gitKey('symbolic-ref', '--quiet', 'refs/remotes/origin/HEAD') => [['refs/remotes/origin/main'], 0],
    ];
  }

  #[DataProvider('dataProviderDeployPushFailure')]
  public function testDeployPushFailure(string $deploy_remote, string $deploy_tag, bool $expect_hint): void {
    self::envSet('DEPLOY_USER_NAME', 'Deploy Bot');
    self::envSet('DEPLOY_USER_EMAIL', 'deploy@example.com');
    self::envSet('DEPLOY_REMOTE', $deploy_remote);
    self::envSet('DEPLOY_PROCEED', '1');
    self::envSet('DEPLOY_BRANCH', '1.x');

    if ($deploy_tag !== '') {
      self::envSet('DEPLOY_TAG', $deploy_tag);
    }

    $this->mockFunction('shell_exec', fn(): string => 'Existing');

    if ($deploy_tag !== '') {
      $this->mockLocalTag($deploy_tag);
    }
    else {
      $this->mockLocalBranch('main', '1.x');
    }

    $refspec = $deploy_tag !== '' ? 'refs/tags/' . $deploy_tag : self::COMMIT . ':refs/heads/1.x';

    $this->mockPassthruMultiple([
      ['cmd' => 'git config --global push.default matching'],
      ['cmd' => sprintf('git remote add deployremote %s', escapeshellarg($deploy_remote))],
      [
        'cmd' => sprintf('git push --force deployremote %s', escapeshellarg($refspec)),
        'output' => ' ! [remote rejected] (pre-receive hook declined)' . "\n",
        'result_code' => 1,
      ],
    ]);

    $this->mockQuit(1);

    $output = $this->runCommand('eddy-deploy', 1);

    $this->assertStringContainsString('[remote rejected]', $output);
    $this->assertStringNotContainsString('pushed to', $output);

    $hint = sprintf('Unable to push to %s. When the output reports "Host key verification failed", add the host keys of the remote to DEPLOY_SSH_KNOWN_HOSTS.', $deploy_remote);

    if ($expect_hint) {
      $this->assertStringContainsString($hint, $output);
    }
    else {
      $this->assertStringNotContainsString('DEPLOY_SSH_KNOWN_HOSTS', $output);
    }
  }

  public static function dataProviderDeployPushFailure(): \Iterator {
    yield 'tag to an SSH remote' => [self::REMOTE, '1.2.0', TRUE];
    yield 'branch to an SSH remote' => ['ssh://git@example.com:2222/project.git', '', TRUE];
    yield 'branch to a local remote' => ['/srv/git/project.git', '', FALSE];
    yield 'tag to an HTTPS remote' => ['https://example.com/project.git', '1.2.0', FALSE];
  }

  public function testDeployMissingRequiredVars(): void {
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-deploy', 1);

    $this->assertStringContainsString('Missing required value for DEPLOY_USER_NAME', $output);
  }

  /**
   * @param array<string>|null $glob
   *   The key files that 'glob()' finds, or NULL to leave it unmocked.
   */
  #[DataProvider('dataProviderDeploySshKeyFingerprint')]
  public function testDeploySshKeyFingerprint(string $fingerprint, ?array $glob, string $key_file): void {
    self::envSet('DEPLOY_USER_NAME', 'Test User');
    self::envSet('DEPLOY_USER_EMAIL', 'test@example.com');
    self::envSet('DEPLOY_REMOTE', 'git@git.drupal.org:project/test.git');
    self::envSet('DEPLOY_SSH_KEY_FINGERPRINT', $fingerprint);
    self::envSet('HOME', '/home/testuser');

    $this->mockFunction('mkdir', fn(): true => TRUE);

    $written = [];
    $this->mockFunction('file_put_contents', function (string $file) use (&$written): int {
      $written[] = $file;

      return 100;
    });

    if ($glob !== NULL) {
      $this->mockFunction('glob', fn(): array => $glob);
      $this->mockFunction('exec', function (string $command, ?array &$output = NULL): int {
        $output ??= [];

        if (str_contains($command, '-E sha256')) {
          $output[] = '2048 SHA256:abcdef123456 testuser@host (RSA)';
        }
        elseif (str_contains($command, '-E md5')) {
          $output[] = '2048 MD5:aa:bb:cc:dd testuser@host (RSA)';
        }

        return 0;
      });
    }

    $this->mockFunction('is_file', fn(string $file): bool => $file === $key_file);

    $this->mockLocalBranch();
    // The running agent is reused, so 'ssh-agent' never runs.
    self::envSet('SSH_AGENT_PID', '12345');
    $this->mockShellExecOutputs([]);

    $this->mockPassthruMultiple([
      ['cmd' => 'ssh-add -D'],
      ['cmd' => sprintf('ssh-add %s', escapeshellarg($key_file))],
      ['cmd' => 'ssh-add -l'],
    ]);

    // DEPLOY_PROCEED is not 1, so it skips.
    $this->mockQuit(0);

    $output = $this->runCommand('eddy-deploy', 0);

    $this->assertStringContainsString('Setting up SSH.', $output);
    $this->assertStringContainsString('SSH key ' . $key_file . ' added.', $output);
    $this->assertStringContainsString('Skip deployment', $output);

    $banner = strpos($output, '🚚 DEPLOY');
    $ssh = strpos($output, 'Setting up SSH.');
    $skip = strpos($output, 'Skip deployment');
    $this->assertIsInt($banner);
    $this->assertIsInt($ssh);
    $this->assertIsInt($skip);
    $this->assertLessThan($ssh, $banner, 'The banner must open the output, before the SSH setup.');
    $this->assertLessThan($skip, $ssh, 'SSH must be set up before the proceed check.');

    $this->assertSame(['/home/testuser/.ssh/known_hosts_deploy'], $written, 'Loading the key must not write an SSH config that turns off host key checking.');
  }

  public static function dataProviderDeploySshKeyFingerprint(): \Iterator {
    // The fingerprint is cleaned to 'aabbccddeeff'.
    yield 'MD5' => ['aa:bb:cc:dd:ee:ff', NULL, '/home/testuser/.ssh/id_rsa_aabbccddeeff'];
    // The MD5 fingerprint is extracted and cleaned to 'aabbccdd'.
    yield 'SHA256 converted to MD5' => ['SHA256:abcdef123456', ['/home/testuser/.ssh/id_rsa_test'], '/home/testuser/.ssh/id_rsa_aabbccdd'];
  }

  /**
   * @param array<string>|false|null $glob
   *   The result of 'glob()', or NULL to leave it unmocked.
   * @param array<string>|null $sha256_output
   *   The SHA256 lines that 'exec()' returns, or NULL to leave it unmocked.
   */
  #[DataProvider('dataProviderDeployFailsWhenSshKeyIsMissing')]
  public function testDeployFailsWhenSshKeyIsMissing(string $fingerprint, array|false|null $glob, ?array $sha256_output): void {
    self::envSet('DEPLOY_USER_NAME', 'Test User');
    self::envSet('DEPLOY_USER_EMAIL', 'test@example.com');
    self::envSet('DEPLOY_REMOTE', 'git@git.drupal.org:project/test.git');
    self::envSet('DEPLOY_SSH_KEY_FINGERPRINT', $fingerprint);
    self::envSet('HOME', '/home/testuser');

    $this->mockFunction('mkdir', fn(): true => TRUE);
    $this->mockFunction('file_put_contents', fn(): int => 100);

    if ($glob !== NULL) {
      $this->mockFunction('glob', fn(): array|false => $glob);
    }

    if ($sha256_output !== NULL) {
      $this->mockFunction('exec', function (string $command, ?array &$output = NULL) use ($sha256_output): int {
        $output ??= [];

        if (str_contains($command, '-E sha256')) {
          $output = array_merge($output, $sha256_output);
        }

        return 0;
      });
    }

    $this->mockFunction('is_file', fn(): false => FALSE);

    $this->mockLocalBranch();
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-deploy', 1);

    $this->assertStringContainsString('Unable to find SSH key file', $output);
  }

  public static function dataProviderDeployFailsWhenSshKeyIsMissing(): \Iterator {
    yield 'MD5 key missing' => ['aa:bb:cc:dd', NULL, NULL];
    // The unconverted fingerprint cleans to 'SHA256nomatch'.
    yield 'SHA256 matches no key' => ['SHA256:nomatch', ['/home/testuser/.ssh/id_rsa_test'], ['2048 SHA256:differenthash testuser@host (RSA)']];
    // The SHA256 fingerprint is not converted, so no key file matches.
    yield 'SHA256 with no key files' => ['SHA256:abcdef', FALSE, NULL];
    yield 'SHA256 with empty ssh-keygen output' => ['SHA256:abcdef', ['/home/testuser/.ssh/id_rsa_test'], []];
  }

  /**
   * @param list<string> $expected_entries
   *   The entries that follow the built-in ones in the pinned file.
   */
  #[DataProvider('dataProviderDeployPinsHostKeys')]
  public function testDeployPinsHostKeys(string $deploy_remote, ?string $known_hosts, ?string $ssh_command, array $expected_entries, string $expected_command): void {
    self::envSet('DEPLOY_USER_NAME', 'Test User');
    self::envSet('DEPLOY_USER_EMAIL', 'test@example.com');
    self::envSet('DEPLOY_REMOTE', $deploy_remote);

    if ($known_hosts !== NULL) {
      self::envSet('DEPLOY_SSH_KNOWN_HOSTS', $known_hosts);
    }

    if ($ssh_command !== NULL) {
      self::envSet('GIT_SSH_COMMAND', $ssh_command);
    }

    // Windows keeps no POSIX modes, so the mode is read from the call.
    $mkdir_calls = [];
    $this->mockFunction('mkdir', function (string $dir, int $mode = 0777, bool $recursive = FALSE) use (&$mkdir_calls): bool {
      $mkdir_calls[$dir] = $mode;

      return \mkdir($dir, $mode, $recursive);
    });

    $this->mockLocalBranch();
    $this->mockQuit(0);

    $output = $this->runCommand('eddy-deploy', 0);

    $file = self::home() . '/.ssh/known_hosts_deploy';
    $lines = explode("\n", rtrim(File::read($file), "\n"));
    $hosts = array_map(static fn(string $line): string => explode(' ', $line)[0], array_slice($lines, 0, 6));

    $this->assertSame(['git.drupal.org', 'git.drupal.org', 'git.drupal.org', 'github.com', 'github.com', 'github.com'], $hosts, 'The built-in host keys must open the file.');
    $this->assertSame($expected_entries, array_slice($lines, 6));
    $this->assertSame([self::home() . '/.ssh' => 0700], $mkdir_calls, 'Only the owner may read the SSH directory.');
    $this->assertSame(sprintf('%s -o StrictHostKeyChecking=yes -o %s', $expected_command, escapeshellarg('UserKnownHostsFile="' . $file . '"')), self::envGet('GIT_SSH_COMMAND'));
    $this->assertStringContainsString(sprintf('Pinned %d SSH host keys in %s.', count($lines), $file), $output);

    $pinned = strpos($output, 'Pinning SSH host keys.');
    $skip = strpos($output, 'Skip deployment');
    $this->assertIsInt($pinned);
    $this->assertIsInt($skip);
    $this->assertLessThan($skip, $pinned, 'Host keys must be pinned before the proceed check.');
  }

  public static function dataProviderDeployPinsHostKeys(): \Iterator {
    yield 'built-in keys only' => [self::REMOTE, NULL, NULL, [], 'ssh'];
    yield 'ssh URL' => ['ssh://git@example.com:2222/project.git', NULL, NULL, [], 'ssh'];
    yield 'entries on separate lines' => [
      'git@example.com:project.git',
      "example.com ssh-ed25519 AAAA1\n\n# The RSA key.\n  example.com ssh-rsa AAAA2  \n",
      NULL,
      ['example.com ssh-ed25519 AAAA1', 'example.com ssh-rsa AAAA2'],
      'ssh',
    ];
    yield 'entries joined by \n on 1 line' => [
      'git@example.com:project.git',
      'example.com ssh-ed25519 AAAA1\nexample.com ssh-rsa AAAA2',
      NULL,
      ['example.com ssh-ed25519 AAAA1', 'example.com ssh-rsa AAAA2'],
      'ssh',
    ];
    yield 'entries with Windows line endings' => [
      'git@example.com:project.git',
      "example.com ssh-ed25519 AAAA1\r\n[example.com]:2222 ssh-rsa AAAA2\r\n",
      NULL,
      ['example.com ssh-ed25519 AAAA1', '[example.com]:2222 ssh-rsa AAAA2'],
      'ssh',
    ];
    yield 'entry with a marker' => [
      'git@example.com:project.git',
      '@cert-authority *.example.com ssh-ed25519 AAAA3',
      NULL,
      ['@cert-authority *.example.com ssh-ed25519 AAAA3'],
      'ssh',
    ];
    yield 'existing ssh command' => [self::REMOTE, NULL, 'ssh -i /keys/deploy', [], 'ssh -i /keys/deploy'];
  }

  #[DataProvider('dataProviderDeploySkipsHostKeysForNonSshRemote')]
  public function testDeploySkipsHostKeysForNonSshRemote(string $deploy_remote): void {
    self::envSet('DEPLOY_USER_NAME', 'Test User');
    self::envSet('DEPLOY_USER_EMAIL', 'test@example.com');
    self::envSet('DEPLOY_REMOTE', $deploy_remote);
    self::envSet('DEPLOY_SSH_KNOWN_HOSTS', 'not an entry');

    $this->mockLocalBranch();
    $this->mockQuit(0);

    $output = $this->runCommand('eddy-deploy', 0);

    $this->assertStringNotContainsString('Pinning SSH host keys', $output);
    $this->assertFileDoesNotExist(self::home() . '/.ssh/known_hosts_deploy');
    $this->assertFalse(self::envGet('GIT_SSH_COMMAND'));
  }

  public static function dataProviderDeploySkipsHostKeysForNonSshRemote(): \Iterator {
    yield 'HTTPS' => ['https://example.com/project.git'];
    yield 'local path' => ['/srv/git/project.git'];
  }

  #[DataProvider('dataProviderDeployFailsOnInvalidKnownHosts')]
  public function testDeployFailsOnInvalidKnownHosts(string $known_hosts, string $line): void {
    self::envSet('DEPLOY_USER_NAME', 'Test User');
    self::envSet('DEPLOY_USER_EMAIL', 'test@example.com');
    self::envSet('DEPLOY_REMOTE', self::REMOTE);
    self::envSet('DEPLOY_SSH_KNOWN_HOSTS', $known_hosts);

    $this->mockLocalBranch();
    $this->mockPassthruNever();
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-deploy', 1);

    $this->assertStringContainsString('DEPLOY_SSH_KNOWN_HOSTS holds a line that is not a known_hosts entry: ' . $line, $output);
    $this->assertFileDoesNotExist(self::home() . '/.ssh/known_hosts_deploy');
  }

  public static function dataProviderDeployFailsOnInvalidKnownHosts(): \Iterator {
    yield 'fingerprint' => ['SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU', 'SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU'];
    yield 'host and key type only' => ["example.com ssh-ed25519 AAAA1\nexample.com ssh-rsa", 'example.com ssh-rsa'];
  }

  public function testDeployFailsWithoutHome(): void {
    self::envSet('DEPLOY_USER_NAME', 'Test User');
    self::envSet('DEPLOY_USER_EMAIL', 'test@example.com');
    self::envSet('DEPLOY_REMOTE', self::REMOTE);
    self::envUnset('HOME');

    $this->mockLocalBranch();
    $this->mockPassthruNever();
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-deploy', 1);

    $this->assertStringContainsString('Missing required value for HOME.', $output);
  }

  #[DataProvider('dataProviderDeployFailsWhenSshSetupFails')]
  public function testDeployFailsWhenSshSetupFails(bool $mkdir_succeeds, bool $write_succeeds, string $expected_message): void {
    self::envSet('DEPLOY_USER_NAME', 'Test User');
    self::envSet('DEPLOY_USER_EMAIL', 'test@example.com');
    self::envSet('DEPLOY_REMOTE', self::REMOTE);
    self::envSet('HOME', '/home/testuser');

    $this->mockFunction('mkdir', fn(): bool => $mkdir_succeeds);
    $this->mockFunction('is_dir', fn(): false => FALSE);
    $this->mockFunction('file_put_contents', fn(): int|false => $write_succeeds ? 100 : FALSE);
    $this->mockLocalBranch();
    $this->mockPassthruNever();
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-deploy', 1);

    $this->assertStringContainsString($expected_message, $output);
    $this->assertStringNotContainsString('Pinned', $output);
    $this->assertFalse(self::envGet('GIT_SSH_COMMAND'));
  }

  public static function dataProviderDeployFailsWhenSshSetupFails(): \Iterator {
    yield 'directory' => [FALSE, TRUE, 'Unable to create directory /home/testuser/.ssh.'];
    yield 'known hosts file' => [TRUE, FALSE, 'Unable to write /home/testuser/.ssh/known_hosts_deploy.'];
  }

  #[Group('posix')]
  public function testDeployPinnedHostKeyFingerprints(): void {
    self::envSet('DEPLOY_USER_NAME', 'Test User');
    self::envSet('DEPLOY_USER_EMAIL', 'test@example.com');
    self::envSet('DEPLOY_REMOTE', self::REMOTE);

    $this->mockLocalBranch();
    $this->mockQuit(0);

    $this->runCommand('eddy-deploy', 0);

    $process = new Process(['ssh-keygen', '-l', '-E', 'sha256', '-f', self::home() . '/.ssh/known_hosts_deploy']);
    $process->run();
    $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

    $fingerprints = array_map(static fn(string $line): string => implode(' ', array_slice(explode(' ', $line), 1)), explode("\n", trim($process->getOutput())));

    // https://git.drupalcode.org/help/instance_configuration and
    // https://api.github.com/meta publish these fingerprints.
    $this->assertSame([
      'SHA256:dPC6RYiFfvVB/epk5s/lisF4jCbOFJnitbYPy6Dsog8 git.drupal.org (ED25519)',
      'SHA256:FeJiekFTTnXWc1GDUfFVcRckyZkZfdmks1dSqtS6OVg git.drupal.org (ECDSA)',
      'SHA256:Uk7aogRsvRphJsBjM6Q1IQINpOmMyXytdgs9QGqdrCA git.drupal.org (RSA)',
      'SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU github.com (ED25519)',
      'SHA256:p2QAMXNIC1TJYWeIOttrVc98/R1BUFWu3/LiyKgUfQM github.com (ECDSA)',
      'SHA256:uNiVztksCsDhcc0u9e8BujQXVUpKZIDTMczCvj3tD2s github.com (RSA)',
    ], $fingerprints);
  }

  #[DataProvider('dataProviderDeploySshAgentStarted')]
  public function testDeploySshAgentStarted(?string $agent_pid): void {
    self::envSet('DEPLOY_USER_NAME', 'Test User');
    self::envSet('DEPLOY_USER_EMAIL', 'test@example.com');
    self::envSet('DEPLOY_REMOTE', 'git@git.drupal.org:project/test.git');
    self::envSet('DEPLOY_SSH_KEY_FINGERPRINT', 'aa:bb:cc:dd');
    self::envSet('HOME', '/home/testuser');
    // The socket is of an agent the script did not start, such as a forwarded
    // one. 'ssh-add -D' would clear that agent.
    self::envSet('SSH_AUTH_SOCK', '/home/testuser/.ssh/agent/s.other');

    if ($agent_pid === NULL) {
      self::envUnset('SSH_AGENT_PID');
    }
    else {
      self::envSet('SSH_AGENT_PID', $agent_pid);
    }

    $this->mockFunction('mkdir', fn(): true => TRUE);
    $this->mockFunction('file_put_contents', fn(): int => 100);

    $key_file = '/home/testuser/.ssh/id_rsa_aabbccdd';
    $this->mockFunction('is_file', fn(string $file): bool => $file === $key_file);

    $this->mockLocalBranch();
    $this->mockShellExecOutputs(['ssh-agent -s' => "SSH_AUTH_SOCK=/home/testuser/.ssh/agent/s.started; export SSH_AUTH_SOCK;\nSSH_AGENT_PID=4242; export SSH_AGENT_PID;\necho Agent pid 4242;\n"]);

    $this->mockPassthruMultiple([
      ['cmd' => 'ssh-add -D'],
      ['cmd' => sprintf('ssh-add %s', escapeshellarg($key_file))],
      ['cmd' => 'ssh-add -l'],
    ]);

    $this->mockQuit(0);

    $output = $this->runCommand('eddy-deploy', 0);

    $this->assertStringContainsString('Started an SSH agent with PID 4242.', $output);
    $this->assertStringContainsString('SSH key ' . $key_file . ' added.', $output);

    $this->assertSame('/home/testuser/.ssh/agent/s.started', self::envGet('SSH_AUTH_SOCK'));
    $this->assertSame('4242', self::envGet('SSH_AGENT_PID'));
  }

  public static function dataProviderDeploySshAgentStarted(): \Iterator {
    yield 'SSH_AGENT_PID unset' => [NULL];
    yield 'SSH_AGENT_PID empty' => [''];
  }

  #[DataProvider('dataProviderDeploySshAgentStartFailure')]
  public function testDeploySshAgentStartFailure(string $agent_output): void {
    self::envSet('DEPLOY_USER_NAME', 'Test User');
    self::envSet('DEPLOY_USER_EMAIL', 'test@example.com');
    self::envSet('DEPLOY_REMOTE', 'git@git.drupal.org:project/test.git');
    self::envSet('DEPLOY_SSH_KEY_FINGERPRINT', 'aa:bb:cc:dd');
    self::envSet('HOME', '/home/testuser');
    self::envUnset('SSH_AGENT_PID');

    $this->mockFunction('mkdir', fn(): true => TRUE);
    $this->mockFunction('file_put_contents', fn(): int => 100);
    $this->mockFunction('is_file', fn(string $file): bool => $file === '/home/testuser/.ssh/id_rsa_aabbccdd');

    $this->mockLocalBranch();
    $this->mockShellExecOutputs(['ssh-agent -s' => $agent_output]);
    $this->mockPassthruNever();
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-deploy', 1);

    $this->assertStringContainsString('Unable to start the SSH agent.', $output);
  }

  public static function dataProviderDeploySshAgentStartFailure(): \Iterator {
    yield 'no output' => [''];
    yield 'no socket' => ["SSH_AGENT_PID=4242; export SSH_AGENT_PID;\necho Agent pid 4242;\n"];
    yield 'no process ID' => ["SSH_AUTH_SOCK=/home/testuser/.ssh/agent/s.started; export SSH_AUTH_SOCK;\n"];
  }

  /**
   * The home directory of the script, inside the temporary directory.
   */
  protected static function home(): string {
    return self::$tmp . '/home';
  }

}
