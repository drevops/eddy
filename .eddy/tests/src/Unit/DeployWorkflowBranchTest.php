<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Tests\Traits\DeployWorkflowTrait;
use DrevOps\Eddy\Tests\Traits\GitTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;

/**
 * Tests what the deploy step of the workflow pushes to the destination.
 *
 * A tag push reports the tag name as the head branch, so the workflow deploys
 * that tag instead of a branch. A tag can share a branch's name, so the run
 * counts as a tag push only when that tag points at the triggering commit.
 * A tag that is not a version, or that is on neither the default branch nor a
 * major branch such as '2.x', fails the run.
 *
 * A branch push deploys only while its commit is the branch tip on 'origin'.
 * Runs finish out of order and can be re-run, and deploying an older commit
 * would rewind the remote branch.
 *
 * DEPLOY_BRANCH renames the destination of the default branch only. When it
 * names another branch on 'origin', the runs of the default branch and of
 * that branch fail, since both would push to the same destination branch.
 *
 * The branch can also move after the checkout, so the step fetches it again
 * before the comparison. The checkout keeps no credentials, so the fetch sends
 * the token itself.
 *
 * The step's shell is read out of the workflow and executed in a clone of a
 * purpose-built repository, where it runs the tooling's 'eddy-deploy'. The
 * push goes to a local bare repository, so these assertions cover the refs
 * that reach the destination. The same repositories also take runs by hand,
 * which pass no CI values, so 'eddy-deploy' reads them from the clone and
 * fails on a commit that isn't the tip of its branch on 'origin'.
 *
 * The tooling comes from the tested commit, so an earlier step fails the job
 * when the installed 'eddy-deploy' doesn't read DEPLOY_REF.
 */
#[Group('p0')]
final class DeployWorkflowBranchTest extends UnitTestCase {

  use DeployWorkflowTrait;
  use GitTrait;

  protected const string STEP = 'Deploy to Remote';

  protected const string TOOLING_STEP = 'Check the tooling';

  protected const string DEFAULT_BRANCH = 'main';

  protected const string FEATURE_BRANCH = 'feature/x';

  protected const string LIGHTWEIGHT_TAG = '1.0.0';

  protected const string ANNOTATED_TAG = '2.0.0';

  protected const string PRERELEASE_TAG = '1.1.0-rc.1';

  protected const string NON_VERSION_TAG = 'v1.2.0';

  protected const string OFF_BRANCH_TAG = '3.0.0';

  protected const string MAJOR_BRANCH = '10.x';

  protected const string MAJOR_BRANCH_TAG = '10.1.0';

  protected const string OTHER_BRANCH = 'develop';

  protected const string OTHER_BRANCH_TAG = '4.0.0';

  protected const string NESTED_MAJOR_BRANCH = 'release/5.x';

  protected const string NESTED_MAJOR_BRANCH_TAG = '5.0.0';

  /**
   * @param array<string, string>|null $expected
   */
  #[DataProvider('dataProviderDeployment')]
  public function testDeployment(string $deploy_branch, string $head_branch, string $head_commit, string $after_checkout, ?array $expected): void {
    $repository = self::createRepository();
    $head_sha = self::resolveCommit($repository, $head_commit);

    self::changeOrigin($head_branch, $after_checkout);

    self::runStep($repository, [
      'DEPLOY_BRANCH' => $deploy_branch,
      'DEPLOY_REF' => $head_branch,
      'DEPLOY_COMMIT' => $head_sha,
    ]);

    $this->assertSame($expected, self::readDeployment());

    if ($expected !== NULL) {
      $ref = $expected['DEPLOY_TAG'] === '' ? 'refs/heads/' . $expected['DEPLOY_BRANCH'] : 'refs/tags/' . $expected['DEPLOY_TAG'];
      $this->assertSame($head_sha, self::gitRun(self::destinationDir(), ['rev-parse', $ref . '^{commit}']), 'The destination must receive the tested commit.');
    }
  }

  public static function dataProviderDeployment(): \Iterator {
    yield 'branch push' => [
      'deploy_branch' => '',
      'head_branch' => self::FEATURE_BRANCH,
      'head_commit' => 'tip',
      'after_checkout' => 'none',
      'expected' => ['DEPLOY_BRANCH' => self::FEATURE_BRANCH, 'DEPLOY_TAG' => ''],
    ];

    yield 'lightweight tag push' => [
      'deploy_branch' => '',
      'head_branch' => self::LIGHTWEIGHT_TAG,
      'head_commit' => 'tagged',
      'after_checkout' => 'none',
      'expected' => ['DEPLOY_BRANCH' => '', 'DEPLOY_TAG' => self::LIGHTWEIGHT_TAG],
    ];

    yield 'annotated tag push' => [
      'deploy_branch' => '',
      'head_branch' => self::ANNOTATED_TAG,
      'head_commit' => 'tagged',
      'after_checkout' => 'none',
      'expected' => ['DEPLOY_BRANCH' => '', 'DEPLOY_TAG' => self::ANNOTATED_TAG],
    ];

    yield 'pre-release tag push' => [
      'deploy_branch' => '',
      'head_branch' => self::PRERELEASE_TAG,
      'head_commit' => 'tagged',
      'after_checkout' => 'none',
      'expected' => ['DEPLOY_BRANCH' => '', 'DEPLOY_TAG' => self::PRERELEASE_TAG],
    ];

    yield 'version tag on a major branch' => [
      'deploy_branch' => '',
      'head_branch' => self::MAJOR_BRANCH_TAG,
      'head_commit' => 'major',
      'after_checkout' => 'none',
      'expected' => ['DEPLOY_BRANCH' => '', 'DEPLOY_TAG' => self::MAJOR_BRANCH_TAG],
    ];

    yield 'major branch push' => [
      'deploy_branch' => '',
      'head_branch' => self::MAJOR_BRANCH,
      'head_commit' => 'major',
      'after_checkout' => 'none',
      'expected' => ['DEPLOY_BRANCH' => self::MAJOR_BRANCH, 'DEPLOY_TAG' => ''],
    ];

    yield 'branch sharing a name with a tag on another commit' => [
      'deploy_branch' => '',
      'head_branch' => self::LIGHTWEIGHT_TAG,
      'head_commit' => 'tip',
      'after_checkout' => 'none',
      'expected' => ['DEPLOY_BRANCH' => self::LIGHTWEIGHT_TAG, 'DEPLOY_TAG' => ''],
    ];

    yield 'repository variable redirects a default branch push' => [
      'deploy_branch' => 'custom',
      'head_branch' => self::DEFAULT_BRANCH,
      'head_commit' => 'tip',
      'after_checkout' => 'none',
      'expected' => ['DEPLOY_BRANCH' => 'custom', 'DEPLOY_TAG' => ''],
    ];

    yield 'repository variable leaves a major branch push alone' => [
      'deploy_branch' => 'custom',
      'head_branch' => self::MAJOR_BRANCH,
      'head_commit' => 'major',
      'after_checkout' => 'none',
      'expected' => ['DEPLOY_BRANCH' => self::MAJOR_BRANCH, 'DEPLOY_TAG' => ''],
    ];

    yield 'repository variable leaves another branch push alone' => [
      'deploy_branch' => 'custom',
      'head_branch' => self::FEATURE_BRANCH,
      'head_commit' => 'tip',
      'after_checkout' => 'none',
      'expected' => ['DEPLOY_BRANCH' => self::FEATURE_BRANCH, 'DEPLOY_TAG' => ''],
    ];

    yield 'repository variable leaves a tag push alone' => [
      'deploy_branch' => 'custom',
      'head_branch' => self::LIGHTWEIGHT_TAG,
      'head_commit' => 'tagged',
      'after_checkout' => 'none',
      'expected' => ['DEPLOY_BRANCH' => '', 'DEPLOY_TAG' => self::LIGHTWEIGHT_TAG],
    ];

    yield 'repository variable naming the default branch' => [
      'deploy_branch' => self::DEFAULT_BRANCH,
      'head_branch' => self::DEFAULT_BRANCH,
      'head_commit' => 'tip',
      'after_checkout' => 'none',
      'expected' => ['DEPLOY_BRANCH' => self::DEFAULT_BRANCH, 'DEPLOY_TAG' => ''],
    ];

    yield 'repository variable naming the default branch leaves a major branch push alone' => [
      'deploy_branch' => self::DEFAULT_BRANCH,
      'head_branch' => self::MAJOR_BRANCH,
      'head_commit' => 'major',
      'after_checkout' => 'none',
      'expected' => ['DEPLOY_BRANCH' => self::MAJOR_BRANCH, 'DEPLOY_TAG' => ''],
    ];

    yield 'repository variable naming a major branch leaves another branch push alone' => [
      'deploy_branch' => self::MAJOR_BRANCH,
      'head_branch' => self::FEATURE_BRANCH,
      'head_commit' => 'tip',
      'after_checkout' => 'none',
      'expected' => ['DEPLOY_BRANCH' => self::FEATURE_BRANCH, 'DEPLOY_TAG' => ''],
    ];

    yield 'repository variable naming a major branch leaves a tag push alone' => [
      'deploy_branch' => self::MAJOR_BRANCH,
      'head_branch' => self::MAJOR_BRANCH_TAG,
      'head_commit' => 'major',
      'after_checkout' => 'none',
      'expected' => ['DEPLOY_BRANCH' => '', 'DEPLOY_TAG' => self::MAJOR_BRANCH_TAG],
    ];

    yield 'repository variable naming a major branch skips a default branch that moved' => [
      'deploy_branch' => self::MAJOR_BRANCH,
      'head_branch' => self::DEFAULT_BRANCH,
      'head_commit' => 'tagged',
      'after_checkout' => 'none',
      'expected' => NULL,
    ];

    yield 'repository variable naming a major branch deleted after the checkout' => [
      'deploy_branch' => self::MAJOR_BRANCH,
      'head_branch' => self::DEFAULT_BRANCH,
      'head_commit' => 'tip',
      'after_checkout' => 'delete-major',
      'expected' => ['DEPLOY_BRANCH' => self::MAJOR_BRANCH, 'DEPLOY_TAG' => ''],
    ];

    yield 'branch moved past the commit' => [
      'deploy_branch' => '',
      'head_branch' => self::FEATURE_BRANCH,
      'head_commit' => 'tagged',
      'after_checkout' => 'none',
      'expected' => NULL,
    ];

    yield 'repository variable does not override a branch that moved' => [
      'deploy_branch' => 'custom',
      'head_branch' => self::FEATURE_BRANCH,
      'head_commit' => 'tagged',
      'after_checkout' => 'none',
      'expected' => NULL,
    ];

    yield 'branch moved past the commit after the checkout' => [
      'deploy_branch' => '',
      'head_branch' => self::FEATURE_BRANCH,
      'head_commit' => 'tip',
      'after_checkout' => 'advance',
      'expected' => NULL,
    ];

    yield 'branch deleted after the checkout' => [
      'deploy_branch' => '',
      'head_branch' => self::FEATURE_BRANCH,
      'head_commit' => 'tip',
      'after_checkout' => 'delete',
      'expected' => NULL,
    ];

    yield 'branch reset to the commit after the checkout' => [
      'deploy_branch' => '',
      'head_branch' => self::FEATURE_BRANCH,
      'head_commit' => 'tagged',
      'after_checkout' => 'rewind',
      'expected' => ['DEPLOY_BRANCH' => self::FEATURE_BRANCH, 'DEPLOY_TAG' => ''],
    ];

    yield 'deleted branch' => [
      'deploy_branch' => '',
      'head_branch' => 'deleted',
      'head_commit' => 'tip',
      'after_checkout' => 'none',
      'expected' => NULL,
    ];

    yield 'head commit absent from the clone' => [
      'deploy_branch' => '',
      'head_branch' => self::LIGHTWEIGHT_TAG,
      'head_commit' => 'unknown',
      'after_checkout' => 'none',
      'expected' => NULL,
    ];
  }

  #[DataProvider('dataProviderRejectedTag')]
  public function testRejectedTag(string $tag, string $head_commit, string $default_branch, string $expected_error): void {
    $repository = self::createRepository();

    $process = self::startStep($repository, [
      'DEPLOY_DEFAULT_BRANCH' => $default_branch,
      'DEPLOY_BRANCH' => '',
      'DEPLOY_REF' => $tag,
      'DEPLOY_COMMIT' => self::resolveCommit($repository, $head_commit),
    ]);
    $process->wait();

    $this->assertFalse($process->isSuccessful(), 'A tag that is not a version on the default branch or a major branch must fail the run.');
    $this->assertStringContainsString('::error::' . $expected_error . "\n", $process->getOutput());
    $this->assertStringContainsString('[FAIL] ' . $expected_error . "\n", $process->getOutput());
    $this->assertNull(self::readDeployment());
  }

  public static function dataProviderRejectedTag(): \Iterator {
    yield 'tag that is not a version' => [
      'tag' => self::NON_VERSION_TAG,
      'head_commit' => 'tagged',
      'default_branch' => self::DEFAULT_BRANCH,
      'expected_error' => sprintf("Tag '%s' is not a version, such as 1.2.3 or 1.2.3-rc.1, so it is not deployed.", self::NON_VERSION_TAG),
    ];

    yield 'version tag off every branch' => [
      'tag' => self::OFF_BRANCH_TAG,
      'head_commit' => 'side',
      'default_branch' => self::DEFAULT_BRANCH,
      'expected_error' => self::offBranchError(self::OFF_BRANCH_TAG, self::DEFAULT_BRANCH),
    ];

    yield 'version tag on a branch that is not a major branch' => [
      'tag' => self::OTHER_BRANCH_TAG,
      'head_commit' => 'other',
      'default_branch' => self::DEFAULT_BRANCH,
      'expected_error' => self::offBranchError(self::OTHER_BRANCH_TAG, self::DEFAULT_BRANCH),
    ];

    yield 'version tag on a major branch below a directory' => [
      'tag' => self::NESTED_MAJOR_BRANCH_TAG,
      'head_commit' => 'nested',
      'default_branch' => self::DEFAULT_BRANCH,
      'expected_error' => self::offBranchError(self::NESTED_MAJOR_BRANCH_TAG, self::DEFAULT_BRANCH),
    ];

    yield 'default branch missing from the clone' => [
      'tag' => self::OTHER_BRANCH_TAG,
      'head_commit' => 'other',
      'default_branch' => 'missing',
      'expected_error' => self::offBranchError(self::OTHER_BRANCH_TAG, 'missing'),
    ];
  }

  /**
   * Build the error for a version tag on no branch that deploys.
   */
  protected static function offBranchError(string $tag, string $default_branch): string {
    return sprintf("Tag '%s' is not on the default branch '%s' or a major branch, such as 1.x, so it is not deployed.", $tag, $default_branch);
  }

  #[DataProvider('dataProviderDeployBranchCollision')]
  public function testDeployBranchCollision(string $deploy_branch, string $head_branch, string $head_commit): void {
    $repository = self::createRepository();

    $process = self::startStep($repository, [
      'DEPLOY_BRANCH' => $deploy_branch,
      'DEPLOY_REF' => $head_branch,
      'DEPLOY_COMMIT' => self::resolveCommit($repository, $head_commit),
    ]);
    $process->wait();

    $error = sprintf("DEPLOY_BRANCH sends the default branch '%s' to '%s', which is also a branch of this repository that deploys to its own name, so the 2 branches would replace each other's code there.", self::DEFAULT_BRANCH, $deploy_branch);

    $this->assertFalse($process->isSuccessful(), 'A DEPLOY_BRANCH that names a branch of the repository must fail the runs that would push to it.');
    $this->assertStringContainsString('::error::' . $error . "\n", $process->getOutput());
    $this->assertStringContainsString('[FAIL] ' . $error . "\n" . '       Set DEPLOY_BRANCH to a name that no other branch of this repository has, or remove it.' . "\n", $process->getOutput());
    $this->assertNull(self::readDeployment());
  }

  public static function dataProviderDeployBranchCollision(): \Iterator {
    yield 'default branch push to a major branch' => [
      'deploy_branch' => self::MAJOR_BRANCH,
      'head_branch' => self::DEFAULT_BRANCH,
      'head_commit' => 'tip',
    ];

    yield 'push of the major branch that the variable names' => [
      'deploy_branch' => self::MAJOR_BRANCH,
      'head_branch' => self::MAJOR_BRANCH,
      'head_commit' => 'major',
    ];

    yield 'default branch push to another branch' => [
      'deploy_branch' => self::OTHER_BRANCH,
      'head_branch' => self::DEFAULT_BRANCH,
      'head_commit' => 'tip',
    ];

    yield 'push of another branch that the variable names' => [
      'deploy_branch' => self::OTHER_BRANCH,
      'head_branch' => self::OTHER_BRANCH,
      'head_commit' => 'other',
    ];
  }

  public function testSkippedRunReportsNotice(): void {
    $repository = self::createRepository();
    $head_sha = self::resolveCommit($repository, 'tagged');

    $output = self::runStep($repository, [
      'DEPLOY_BRANCH' => '',
      'DEPLOY_REF' => self::FEATURE_BRANCH,
      'DEPLOY_COMMIT' => $head_sha,
    ]);

    $this->assertStringContainsString(sprintf("::notice::Skip deployment because %s is no longer the tip of %s.\n", $head_sha, self::FEATURE_BRANCH), $output);
    $this->assertNull(self::readDeployment());
  }

  public function testFailedFetchFailsStep(): void {
    $repository = self::createRepository();
    self::gitRun($repository, ['remote', 'set-url', 'origin', self::$tmp . '/missing']);

    $process = self::startStep($repository, [
      'DEPLOY_BRANCH' => '',
      'DEPLOY_REF' => self::FEATURE_BRANCH,
      'DEPLOY_COMMIT' => self::resolveCommit($repository, 'tip'),
    ]);
    $process->wait();

    $this->assertFalse($process->isSuccessful(), 'A failed fetch must fail the step rather than compare the commit with the tip the checkout saw.');
    $this->assertNull(self::readDeployment());
  }

  #[DataProvider('dataProviderFetchSendsToken')]
  public function testFetchSendsToken(bool $origin_on_server): void {
    $repository = self::createRepository();
    // The token is long enough for 'base64' to wrap the encoded credentials.
    $token = 'ghs_' . str_repeat('0123456789', 10);

    $server = stream_socket_server('tcp://127.0.0.1:0');

    if ($server === FALSE) {
      $this->fail('Unable to listen on a local port.');
    }

    $address = stream_socket_get_name($server, FALSE);

    if ($address === FALSE) {
      $this->fail('Unable to read the address of the local port.');
    }

    self::gitRun($repository, ['remote', 'set-url', 'origin', sprintf('http://%s/repository.git', $address)]);

    $process = self::startStep($repository, [
      'DEPLOY_BRANCH' => '',
      'DEPLOY_REF' => self::FEATURE_BRANCH,
      'DEPLOY_COMMIT' => self::resolveCommit($repository, 'tip'),
      'GITHUB_TOKEN' => $token,
      // The local server stands in for the GitHub server of the runner.
      'GITHUB_SERVER_URL' => $origin_on_server ? 'http://' . $address : 'https://github.com',
      // A proxy set on the host would otherwise receive the request.
      'NO_PROXY' => '*',
      'no_proxy' => '*',
    ]);

    $headers = self::readRequestHeaders($server);
    $process->wait();

    if ($origin_on_server) {
      $this->assertSame('basic ' . base64_encode('x-access-token:' . $token), $headers['authorization'] ?? NULL, 'The fetch must authenticate with the token, otherwise it fails on a private repository.');

      return;
    }

    $this->assertArrayNotHasKey('authorization', $headers, 'The token must not reach an origin that is not on the GitHub server.');
    $this->assertStringContainsString('GITHUB_TOKEN is not sent, since origin is not a repository on GitHub.', $process->getOutput());
  }

  public static function dataProviderFetchSendsToken(): \Iterator {
    yield 'origin on the GitHub server' => [TRUE];
    yield 'origin on another host' => [FALSE];
  }

  public function testFetchKeepsUrlRewrites(): void {
    $repository = self::createRepository();
    $token = 'ghs_token';

    $server = stream_socket_server('tcp://127.0.0.1:0');

    if ($server === FALSE) {
      $this->fail('Unable to listen on a local port.');
    }

    $address = stream_socket_get_name($server, FALSE);

    if ($address === FALSE) {
      $this->fail('Unable to read the address of the local port.');
    }

    // 'origin' names a host that doesn't resolve, and a rewrite of the
    // environment sends it to the local server, which stands in for GitHub.
    self::gitRun($repository, ['remote', 'set-url', 'origin', 'http://mirror.invalid/repository.git']);

    $process = self::startStep($repository, [
      'DEPLOY_BRANCH' => '',
      'DEPLOY_REF' => self::FEATURE_BRANCH,
      'DEPLOY_COMMIT' => self::resolveCommit($repository, 'tip'),
      'GITHUB_TOKEN' => $token,
      'GITHUB_SERVER_URL' => 'http://' . $address,
      'GIT_CONFIG_COUNT' => '1',
      'GIT_CONFIG_KEY_0' => sprintf('url.http://%s/.insteadOf', $address),
      'GIT_CONFIG_VALUE_0' => 'http://mirror.invalid/',
      'NO_PROXY' => '*',
      'no_proxy' => '*',
    ]);

    $headers = self::readRequestHeaders($server);
    $process->wait();

    $this->assertSame('basic ' . base64_encode('x-access-token:' . $token), $headers['authorization'] ?? NULL, 'The fetch must keep the rewrite that the origin check saw, and send the token to the server it leads to.');
  }

  public function testRunByHandFollowsDefaultBranchOfOrigin(): void {
    $repository = self::createRepository();

    // The clone recorded 'main' as the default branch, which 'origin' changes.
    self::gitRun(self::originDir(), ['symbolic-ref', 'HEAD', 'refs/heads/' . self::OTHER_BRANCH]);
    self::gitRun($repository, ['checkout', '--quiet', '-b', self::OTHER_BRANCH, 'origin/' . self::OTHER_BRANCH]);

    $process = self::startStep($repository, ['DEPLOY_BRANCH' => 'custom', 'DEPLOY_REF' => '', 'DEPLOY_COMMIT' => '', 'DEPLOY_DEFAULT_BRANCH' => '']);
    $process->wait();

    $this->assertTrue($process->isSuccessful(), sprintf("The run by hand failed:\n%s", $process->getOutput()));
    $this->assertSame(['DEPLOY_BRANCH' => 'custom', 'DEPLOY_TAG' => ''], self::readDeployment(), 'DEPLOY_BRANCH must rename the destination of the default branch that origin has now.');
  }

  #[DataProvider('dataProviderStepPassesValue')]
  public function testStepPassesValue(string $variable, string $expected, string $reason): void {
    $value = self::deployChild(self::deployChild(self::deployStep(self::STEP), 'env'), $variable);

    $this->assertSame($expected, $value, sprintf('The "%s" step must pass %s, %s.', self::STEP, $variable, $reason));
  }

  public static function dataProviderStepPassesValue(): \Iterator {
    yield 'tested ref' => ['DEPLOY_REF', '${{ github.event.workflow_run.head_branch }}', 'the branch or tag that the run tested'];
    yield 'tested commit' => ['DEPLOY_COMMIT', '${{ env.HEAD_SHA }}', 'the commit that the job checks out'];
    yield 'default branch' => ['DEPLOY_DEFAULT_BRANCH', '${{ github.event.repository.default_branch }}', 'which a deployed tag can be on'];
    yield 'destination of the default branch' => ['DEPLOY_BRANCH', '${{ vars.DEPLOY_BRANCH }}', 'the repository variable that renames it'];
    yield 'token' => ['GITHUB_TOKEN', '${{ secrets.GITHUB_TOKEN }}', 'since its fetch needs credentials on a private repository'];
  }

  /**
   * @param array<string, string>|null $expected
   */
  #[DataProvider('dataProviderRunByHand')]
  public function testRunByHand(string $change, string $deploy_tag, ?array $expected, ?string $expected_error): void {
    $repository = self::createRepository();

    match ($change) {
      'none' => NULL,
      'commit' => self::gitRun($repository, ['-c', 'user.name=Test User', '-c', 'user.email=test@example.com', 'commit', '--allow-empty', '--quiet', '--message', 'Local commit']),
      'advance' => self::changeOrigin(self::DEFAULT_BRANCH, 'advance'),
      'local-branch' => self::gitRun($repository, ['checkout', '--quiet', '-b', 'local-only']),
      'tags-named-like-branches' => self::tagLikeBranches($repository),
      default => $this->fail(sprintf('Unknown change "%s".', $change)),
    };

    // A run by hand passes none of the values of a CI run, so 'eddy-deploy'
    // reads the branch, the commit and the default branch from the clone.
    $process = self::startStep($repository, ['DEPLOY_BRANCH' => '', 'DEPLOY_REF' => '', 'DEPLOY_COMMIT' => '', 'DEPLOY_DEFAULT_BRANCH' => '', 'DEPLOY_TAG' => $deploy_tag]);
    $process->wait();

    if ($expected_error !== NULL) {
      $this->assertFalse($process->isSuccessful(), 'A run by hand must fail on a commit that may not deploy.');
      $this->assertStringContainsString('[FAIL] ' . $expected_error . "\n", $process->getOutput());
      $this->assertNull(self::readDeployment());

      return;
    }

    $this->assertTrue($process->isSuccessful(), sprintf("The run by hand failed:\n%s", $process->getOutput()));
    $this->assertSame($expected, self::readDeployment());
  }

  public static function dataProviderRunByHand(): \Iterator {
    yield 'branch with every commit pushed' => ['none', '', ['DEPLOY_BRANCH' => self::DEFAULT_BRANCH, 'DEPLOY_TAG' => ''], NULL];
    yield 'branch and origin HEAD sharing names with tags' => ['tags-named-like-branches', '', ['DEPLOY_BRANCH' => self::DEFAULT_BRANCH, 'DEPLOY_TAG' => ''], NULL];
    yield 'version tag' => ['none', self::LIGHTWEIGHT_TAG, ['DEPLOY_BRANCH' => '', 'DEPLOY_TAG' => self::LIGHTWEIGHT_TAG], NULL];
    yield 'commit not pushed' => ['commit', '', NULL, sprintf("Branch '%s' has commits that are not on origin. Push them, then deploy again.", self::DEFAULT_BRANCH)];
    yield 'branch behind origin' => ['advance', '', NULL, sprintf("Branch '%s' is behind origin. Pull it, then deploy again.", self::DEFAULT_BRANCH)];
    yield 'branch not on origin' => ['local-branch', '', NULL, "Branch 'local-only' is not on origin. Push it, then deploy again."];
    yield 'tag that is not a version' => ['none', self::NON_VERSION_TAG, NULL, sprintf("Tag '%s' is not a version, such as 1.2.3 or 1.2.3-rc.1, so it is not deployed.", self::NON_VERSION_TAG)];
    yield 'missing tag' => ['none', '9.9.9', NULL, "Tag '9.9.9' does not exist."];
  }

  #[DataProvider('dataProviderToolingCheck')]
  public function testToolingCheck(?string $command, bool $expected): void {
    $script = self::deployChild(self::deployStep(self::TOOLING_STEP), 'run');
    $this->assertIsString($script);
    File::dump(self::$tmp . '/check.sh', $script);

    $project = self::$tmp . '/project';
    File::mkdir($project, 0755);

    if ($command !== NULL) {
      File::dump($project . '/vendor/drevops/eddy-tooling/src/eddy-deploy', $command);
    }

    $process = new Process(['bash', '-e', self::$tmp . '/check.sh'], $project);
    $process->run();

    $this->assertSame($expected, $process->isSuccessful(), $process->getOutput() . $process->getErrorOutput());

    if ($expected) {
      $this->assertSame('', $process->getOutput());

      return;
    }

    $this->assertStringContainsString('::error::The tooling of this commit is too old to deploy', $process->getOutput());
    $this->assertStringContainsString('Update the scaffold of the branch, or tag a commit that holds the update.', $process->getOutput());
  }

  public static function dataProviderToolingCheck(): \Iterator {
    yield 'command of the working tree' => [File::read(self::toolingDir() . '/src/eddy-deploy'), TRUE];
    yield 'command that ignores the tested ref' => ["<?php\n\n\$branch = getenv('DEPLOY_BRANCH');\n", FALSE];
    yield 'missing command' => [NULL, FALSE];
  }

  public function testToolingCheckRunsBeforeKeyIsInstalled(): void {
    $names = array_map(static fn(mixed $step): mixed => self::deployChild($step, 'name'), array_values(self::deploySteps()));
    $position = array_search(self::TOOLING_STEP, $names, TRUE);

    $this->assertIsInt($position);
    $this->assertSame(['Install the tooling', self::TOOLING_STEP, 'Install SSH key'], array_slice($names, $position - 1, 3), 'The check must read the installed tooling before DEPLOY_SSH_KEY reaches the runner.');
  }

  public function testToolingCheckLinksToDocumentation(): void {
    $script = self::deployChild(self::deployStep(self::TOOLING_STEP), 'run');
    $this->assertIsString($script);

    $this->assertStringContainsString('https://eddy.drevops.com/deployment#branches-and-tags-on-older-tooling', $script);
    $this->assertStringContainsString("\n### Branches and tags on older tooling\n", File::read(self::rootDir() . '/.eddy/docs/content/deployment/README.mdx'), 'The section that the error links to must exist.');
  }

  public function testStepTakesEveryValueFromEnvironment(): void {
    $this->assertStringNotContainsString('${{', self::stepScript(), sprintf('The "%s" step must read every value through `env:` so that its shell can be executed as it stands.', self::STEP));
  }

  /**
   * Start the deploy step in a repository.
   *
   * @param string $repository
   *   Directory of the repository to run in.
   * @param array<string, string> $environment
   *   Environment the workflow defines for the step.
   *
   * @return \Symfony\Component\Process\Process
   *   The started step.
   */
  protected static function startStep(string $repository, array $environment): Process {
    $script = self::$tmp . '/step.sh';
    File::dump($script, self::stepScript());

    // The workflow checks out the tested commit, which 'eddy-deploy' pushes as
    // a branch. A commit missing from the clone leaves the clone as it is, and
    // so does a run by hand, which passes no commit.
    if (($environment['DEPLOY_COMMIT'] ?? '') !== '') {
      (new Process(['git', 'checkout', '--quiet', '--detach', $environment['DEPLOY_COMMIT']], $repository, self::gitEnvironment()))->run();
    }

    // The values that the job and the runner provide, with deployment turned
    // on. Each is set, so a value of the host's environment can't leak in.
    $runner = [
      'DEPLOY_DEFAULT_BRANCH' => self::DEFAULT_BRANCH,
      'DEPLOY_REMOTE' => self::destinationDir(),
      'DEPLOY_USER_NAME' => 'Deploy Bot',
      'DEPLOY_USER_EMAIL' => 'deploy@example.com',
      'DEPLOY_PROCEED' => '1',
      'DEPLOY_TAG' => '',
      'DEPLOY_SSH_KNOWN_HOSTS' => '',
      'GITHUB_TOKEN' => '',
      'GITHUB_ACTIONS' => 'true',
      'DEBUG' => '',
      'HOME' => self::$tmp,
      // 'eddy-deploy' writes the git identity to the global configuration.
      'GIT_CONFIG_GLOBAL' => self::$tmp . '/.gitconfig',
    ];

    // GitHub Actions runs a `run` block as `bash -e {0}`.
    $process = new Process(['bash', '-e', $script], $repository, $environment + $runner + self::gitEnvironment());
    $process->start();

    return $process;
  }

  /**
   * Run the deploy step in a repository.
   *
   * @param string $repository
   *   Directory of the repository to run in.
   * @param array<string, string> $environment
   *   Environment the workflow defines for the step.
   *
   * @return string
   *   The standard output of the step.
   */
  protected static function runStep(string $repository, array $environment): string {
    $process = self::startStep($repository, $environment);
    $process->wait();

    if (!$process->isSuccessful()) {
      self::fail(sprintf("The deploy step failed:\n%s", $process->getErrorOutput()));
    }

    return $process->getOutput();
  }

  /**
   * Read the branches and tags that reached the destination.
   *
   * @return array<string, string>|null
   *   The pushed branches as DEPLOY_BRANCH and the pushed tags as DEPLOY_TAG,
   *   each joined by ',', or NULL when nothing was pushed.
   */
  protected static function readDeployment(): ?array {
    $refs = self::gitRun(self::destinationDir(), ['for-each-ref', '--format=%(refname)']);

    if ($refs === '') {
      return NULL;
    }

    $branches = [];
    $tags = [];

    foreach (explode("\n", $refs) as $ref) {
      if (str_starts_with($ref, 'refs/heads/')) {
        $branches[] = substr($ref, strlen('refs/heads/'));
      }
      elseif (str_starts_with($ref, 'refs/tags/')) {
        $tags[] = substr($ref, strlen('refs/tags/'));
      }
    }

    return ['DEPLOY_BRANCH' => implode(',', $branches), 'DEPLOY_TAG' => implode(',', $tags)];
  }

  /**
   * Create a clone as the workflow's checkout leaves it.
   *
   * The clone holds every branch of 'origin' as a remote-tracking ref, and
   * every tag. A branch and a tag share a name, with the tag on an earlier
   * commit.
   *
   * @return string
   *   Directory of the clone.
   */
  protected static function createRepository(): string {
    $origin = self::originDir();
    File::mkdir($origin, 0755);

    self::gitInit($origin, ['--initial-branch=' . self::DEFAULT_BRANCH]);

    File::dump($origin . '/file.txt', 'first');
    self::gitRun($origin, ['add', '--all']);
    self::gitRun($origin, ['commit', '--message', 'First commit']);

    self::gitRun($origin, ['tag', self::LIGHTWEIGHT_TAG]);
    self::gitRun($origin, ['tag', '--annotate', self::ANNOTATED_TAG, '--message', 'Release']);
    self::gitRun($origin, ['tag', self::PRERELEASE_TAG]);
    self::gitRun($origin, ['tag', self::NON_VERSION_TAG]);

    $side_commit = self::gitRun($origin, ['commit-tree', 'HEAD^{tree}', '-p', 'HEAD', '-m', 'Side commit']);
    self::gitRun($origin, ['tag', self::OFF_BRANCH_TAG, $side_commit]);

    $branch_tags = [self::MAJOR_BRANCH => self::MAJOR_BRANCH_TAG, self::OTHER_BRANCH => self::OTHER_BRANCH_TAG, self::NESTED_MAJOR_BRANCH => self::NESTED_MAJOR_BRANCH_TAG];

    foreach ($branch_tags as $branch => $tag) {
      $commit = self::gitRun($origin, ['commit-tree', 'HEAD^{tree}', '-p', 'HEAD', '-m', 'Commit on ' . $branch]);
      self::gitRun($origin, ['update-ref', 'refs/heads/' . $branch, $commit]);
      self::gitRun($origin, ['tag', $tag, $commit]);
    }

    File::dump($origin . '/file.txt', 'second');
    self::gitRun($origin, ['commit', '--all', '--message', 'Second commit']);

    foreach ([self::FEATURE_BRANCH, self::LIGHTWEIGHT_TAG] as $branch) {
      self::gitRun($origin, ['update-ref', 'refs/heads/' . $branch, 'HEAD']);
    }

    $repository = self::$tmp . '/repository';
    self::gitRun(self::$tmp, ['clone', '--quiet', $origin, $repository]);

    // The proxy stands in for the one Composer installs, and runs the command
    // of the working tree with the PHP that runs the tests.
    $proxy = $repository . '/vendor/bin/eddy-deploy';
    File::dump($proxy, sprintf("#!/usr/bin/env bash\nexec %s %s \"\$@\"\n", self::bashQuote(PHP_BINARY), self::bashQuote(self::toolingDir() . '/src/eddy-deploy')));
    chmod($proxy, 0755);

    self::gitRun(self::$tmp, ['init', '--quiet', '--bare', self::destinationDir()]);

    return $repository;
  }

  /**
   * Tag an older commit with the names of the default branch and 'origin/HEAD'.
   *
   * @param string $repository
   *   The clone to tag.
   */
  protected static function tagLikeBranches(string $repository): void {
    foreach ([self::DEFAULT_BRANCH, 'origin/' . self::DEFAULT_BRANCH] as $tag) {
      self::gitRun($repository, ['tag', $tag, 'HEAD~1']);
    }
  }

  /**
   * Change a branch of 'origin' after the clone was made.
   *
   * @param string $branch
   *   Name of the branch.
   * @param string $change
   *   'none', 'advance' to add a commit, 'delete', 'rewind' to reset the
   *   branch to its parent commit, or 'delete-major' to delete the major
   *   branch instead.
   */
  protected static function changeOrigin(string $branch, string $change): void {
    $origin = self::originDir();
    $ref = 'refs/heads/' . $branch;

    $arguments = match ($change) {
      'none' => NULL,
      'advance' => ['update-ref', $ref, self::gitRun($origin, ['commit-tree', $ref . '^{tree}', '-p', $ref, '-m', 'Third commit'])],
      'delete' => ['update-ref', '-d', $ref],
      'rewind' => ['update-ref', $ref, $ref . '~1'],
      'delete-major' => ['update-ref', '-d', 'refs/heads/' . self::MAJOR_BRANCH],
      default => self::fail(sprintf('Unknown change "%s".', $change)),
    };

    if ($arguments !== NULL) {
      self::gitRun($origin, $arguments);
    }
  }

  /**
   * Resolve the commit that a run was triggered on.
   *
   * @param string $repository
   *   Directory of the repository to resolve in.
   * @param string $name
   *   Name of a commit of the repository built by ::createRepository().
   *
   * @return string
   *   The commit SHA.
   */
  protected static function resolveCommit(string $repository, string $name): string {
    return match ($name) {
      'tagged' => self::gitRun($repository, ['rev-parse', self::DEFAULT_BRANCH . '~1']),
      'tip' => self::gitRun($repository, ['rev-parse', self::DEFAULT_BRANCH]),
      'side' => self::gitRun($repository, ['rev-parse', self::OFF_BRANCH_TAG . '^{commit}']),
      'major' => self::gitRun($repository, ['rev-parse', self::MAJOR_BRANCH_TAG . '^{commit}']),
      'other' => self::gitRun($repository, ['rev-parse', self::OTHER_BRANCH_TAG . '^{commit}']),
      'nested' => self::gitRun($repository, ['rev-parse', self::NESTED_MAJOR_BRANCH_TAG . '^{commit}']),
      'unknown' => str_repeat('0', 40),
      default => self::fail(sprintf('Unknown commit "%s".', $name)),
    };
  }

  /**
   * Answer 1 request on a socket with a 404 and read the request headers.
   *
   * @param resource $server
   *   The listening socket.
   *
   * @return array<string, string>
   *   The request headers, keyed by lowercase name.
   */
  protected static function readRequestHeaders($server): array {
    $connection = stream_socket_accept($server, 10);

    if ($connection === FALSE) {
      self::fail('The deploy step did not fetch from the remote.');
    }

    stream_set_timeout($connection, 10);

    // The request line holds no header.
    fgets($connection);

    $headers = [];

    while (($line = fgets($connection)) !== FALSE && trim($line) !== '') {
      [$name, $value] = explode(':', $line, 2) + [1 => ''];
      $headers[strtolower(trim($name))] = trim($value);
    }

    fwrite($connection, "HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
    fclose($connection);
    fclose($server);

    return $headers;
  }

  /**
   * Path of the repository the clone takes as 'origin'.
   *
   * @return string
   *   The absolute path.
   */
  protected static function originDir(): string {
    return self::$tmp . '/origin';
  }

  /**
   * Path of the bare repository that the deployment pushes to.
   *
   * @return string
   *   The absolute path.
   */
  protected static function destinationDir(): string {
    return self::$tmp . '/destination.git';
  }

  /**
   * Quote a value as 1 word of a bash command.
   *
   * @param string $value
   *   The value to quote.
   *
   * @return string
   *   The value in single quotes.
   */
  protected static function bashQuote(string $value): string {
    return "'" . str_replace("'", "'\\''", $value) . "'";
  }

  /**
   * Read the shell of a step out of the workflow.
   *
   * @param string $name
   *   Name of the step.
   *
   * @return string
   *   The step's `run` script.
   */
  protected static function stepScript(string $name = self::STEP): string {
    $script = self::deployChild(self::deployStep($name), 'run');

    if (!is_string($script)) {
      self::fail(sprintf('The "%s" step of %s runs no script.', $name, basename(self::deployWorkflowPath())));
    }

    return $script;
  }

}
