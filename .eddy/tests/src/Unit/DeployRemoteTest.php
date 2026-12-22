<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Tests\Traits\GitTrait;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;

/**
 * Tests what the deploy script pushes to a remote repository.
 *
 * The script runs in a clone with HEAD detached at the deployed commit, as the
 * workflow's checkout leaves it, and gets the ref and the commit as the
 * workflow passes them. It pushes to a local bare repository, and the
 * assertions read the refs that repository received.
 */
#[Group('p0')]
final class DeployRemoteTest extends UnitTestCase {

  use GitTrait;

  protected const string BRANCH = '1.x';

  protected const string RELEASE_TAG = '1.0.0';

  protected const string LATER_TAG = '1.1.0';

  public function testBranchDeployment(): void {
    $clone = self::createClone();
    $remote = self::createRemote();
    self::gitRun($clone, ['checkout', '--quiet', '--detach', 'main']);

    $output = self::runDeploy($clone, $remote, ['DEPLOY_BRANCH' => self::BRANCH, 'DEPLOY_REF' => 'main', 'DEPLOY_COMMIT' => self::commit($clone, 'tip')]);

    $this->assertSame(self::commit($clone, 'tip'), self::remoteCommit($remote, 'refs/heads/' . self::BRANCH));
    $this->assertSame(['refs/heads/' . self::BRANCH], self::remoteRefs($remote), 'A branch deployment must push only its branch, and none of the tags of the clone.');
    $this->assertStringContainsString('Code pushed to', $output);
  }

  public function testBranchDeploymentPushesCheckedCommit(): void {
    $clone = self::createClone();
    $remote = self::createRemote();
    // HEAD names an older commit than the one the run checks and deploys.
    self::gitRun($clone, ['checkout', '--quiet', '--detach', 'refs/tags/' . self::RELEASE_TAG . '^{commit}']);

    self::runDeploy($clone, $remote, ['DEPLOY_REF' => 'main', 'DEPLOY_COMMIT' => self::commit($clone, 'tip')]);

    $this->assertSame(self::commit($clone, 'tip'), self::remoteCommit($remote, 'refs/heads/main'), 'The deployment must push the commit it checked, not HEAD.');
  }

  public function testTagDeployment(): void {
    $clone = self::createClone();
    $remote = self::createRemote();

    // The remote branch is ahead of the release, as after a later deployment.
    self::gitRun($clone, ['push', '--quiet', $remote, 'main:refs/heads/' . self::BRANCH]);

    self::gitRun($clone, ['branch', self::RELEASE_TAG, 'main']);

    self::gitRun($clone, ['checkout', '--quiet', '--detach', 'refs/tags/' . self::RELEASE_TAG . '^{commit}']);

    $output = self::runDeploy($clone, $remote, ['DEPLOY_REF' => self::RELEASE_TAG, 'DEPLOY_COMMIT' => self::commit($clone, 'released')]);

    $this->assertSame(self::commit($clone, 'released'), self::remoteCommit($remote, 'refs/tags/' . self::RELEASE_TAG));
    $this->assertSame(self::commit($clone, 'tip'), self::remoteCommit($remote, 'refs/heads/' . self::BRANCH), 'A tag deployment must leave the remote branches untouched.');
    $this->assertNull(self::remoteCommit($remote, 'refs/heads/' . self::RELEASE_TAG), 'A tag deployment must not push a branch that shares the tag name.');
    $this->assertNull(self::remoteCommit($remote, 'refs/tags/' . self::LATER_TAG), 'A tag deployment must push only its own tag.');
    $this->assertStringContainsString('Tag pushed to', $output);
  }

  /**
   * Run the deploy script in a clone.
   *
   * @param string $clone
   *   Directory of the clone to deploy from.
   * @param string $remote
   *   Directory of the repository to deploy to.
   * @param array<string, string> $environment
   *   Variables that select what is deployed.
   *
   * @return string
   *   The standard output of the script.
   */
  protected static function runDeploy(string $clone, string $remote, array $environment): string {
    $environment += [
      'DEPLOY_USER_NAME' => 'Deploy Bot',
      'DEPLOY_USER_EMAIL' => 'deploy@example.com',
      'DEPLOY_REMOTE' => $remote,
      'DEPLOY_PROCEED' => '1',
      'DEPLOY_BRANCH' => '',
      'DEPLOY_TAG' => '',
      'DEPLOY_DEFAULT_BRANCH' => 'main',
      'GITHUB_TOKEN' => '',
      // A fingerprint makes the script rewrite ~/.ssh/config, so it is cleared.
      'DEPLOY_SSH_KEY_FINGERPRINT' => '',
      'DEBUG' => '',
      'TERM' => 'dumb',
      // The script writes the git identity to the global configuration.
      'GIT_CONFIG_GLOBAL' => self::$tmp . '/gitconfig',
    ];

    $process = new Process([PHP_BINARY, self::toolingDir() . '/src/eddy-deploy'], $clone, $environment + self::gitEnvironment());
    $process->run();

    if (!$process->isSuccessful()) {
      self::fail(sprintf("The deploy script failed:\n%s%s", $process->getOutput(), $process->getErrorOutput()));
    }

    return $process->getOutput();
  }

  /**
   * Create a clone with 2 commits on 'main', each with a tag.
   *
   * The first commit holds an annotated release tag and the second holds a
   * lightweight tag. An 'origin' holds 'main', which the deployment checks.
   *
   * @return string
   *   Directory of the clone.
   */
  protected static function createClone(): string {
    $clone = self::$tmp . '/clone';
    File::mkdir($clone, 0755);

    self::gitInit($clone, ['--quiet', '--initial-branch=main']);

    File::dump($clone . '/file.txt', 'first');
    self::gitRun($clone, ['add', '--all']);
    self::gitRun($clone, ['commit', '--quiet', '--message', 'First commit']);
    self::gitRun($clone, ['tag', '--annotate', self::RELEASE_TAG, '--message', 'Release']);

    File::dump($clone . '/file.txt', 'second');
    self::gitRun($clone, ['commit', '--quiet', '--all', '--message', 'Second commit']);
    self::gitRun($clone, ['tag', self::LATER_TAG]);

    self::gitCreateOrigin($clone, self::$tmp . '/origin.git');

    return $clone;
  }

  protected static function createRemote(): string {
    $remote = self::$tmp . '/remote.git';
    File::mkdir($remote, 0755);

    self::gitRun($remote, ['init', '--quiet', '--bare']);

    return $remote;
  }

  /**
   * Resolve a commit of the clone built by ::createClone().
   *
   * @param string $clone
   *   Directory of the clone.
   * @param string $name
   *   Either 'released' or 'tip'.
   *
   * @return string
   *   The commit SHA.
   */
  protected static function commit(string $clone, string $name): string {
    return match ($name) {
      'released' => self::gitRun($clone, ['rev-parse', 'refs/tags/' . self::RELEASE_TAG . '^{commit}']),
      'tip' => self::gitRun($clone, ['rev-parse', 'refs/heads/main']),
      default => self::fail(sprintf('Unknown commit "%s".', $name)),
    };
  }

  /**
   * Resolve a ref of the remote to the commit it points at.
   *
   * @param string $remote
   *   Directory of the remote repository.
   * @param string $ref
   *   Full name of the ref.
   *
   * @return string|null
   *   The commit SHA, or NULL when the remote does not hold the ref.
   */
  protected static function remoteCommit(string $remote, string $ref): ?string {
    $process = new Process(['git', 'rev-parse', '--verify', '--quiet', $ref . '^{commit}'], $remote, self::gitEnvironment());
    $process->run();

    return $process->isSuccessful() ? trim($process->getOutput()) : NULL;
  }

  /**
   * List the refs of the remote.
   *
   * @param string $remote
   *   Directory of the remote repository.
   *
   * @return array<int, string>
   *   The full names of the refs, in the order git lists them.
   */
  protected static function remoteRefs(string $remote): array {
    return preg_split('/\R/', self::gitRun($remote, ['for-each-ref', '--format=%(refname)']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
  }

}
