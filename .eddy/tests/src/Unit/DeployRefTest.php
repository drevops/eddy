<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what 'eddy-deploy-ref' decides from the answers of git.
 *
 * Every git query and command is mocked, so each rule runs in isolation.
 * DeployWorkflowBranchTest runs the same rules against real repositories.
 */
#[RunTestsInSeparateProcesses]
#[Group('p0')]
final class DeployRefTest extends UnitTestCase {

  protected const string COMMIT = '1111111111111111111111111111111111111111';

  protected const string OTHER_COMMIT = '2222222222222222222222222222222222222222';

  protected const string FETCH = "git fetch --prune --no-tags origin '+refs/heads/*:refs/remotes/origin/*'";

  /**
   * The variables that the fetch authenticates with.
   */
  protected const array AUTH_VARIABLES = ['GIT_CONFIG_COUNT', 'GIT_CONFIG_KEY_0', 'GIT_CONFIG_VALUE_0'];

  /**
   * The passthru() calls of the run, each with the variables it saw.
   *
   * @var list<array{command: string, env: array<string, string|false>}>
   */
  protected array $passthruCalls = [];

  protected function setUp(): void {
    parent::setUp();

    self::envSet('DEPLOY_COMMIT', self::COMMIT);
    self::envSet('DEPLOY_DEFAULT_BRANCH', 'main');
    self::envSet('GITHUB_ACTIONS', 'true');
    self::envUnset('DEPLOY_BRANCH');
    self::envUnset('DEPLOY_TAG');
    self::envUnset('GITHUB_TOKEN');
    self::envUnset('DEBUG');

    foreach (self::AUTH_VARIABLES as $variable) {
      self::envUnset($variable);
    }
  }

  /**
   * @param array<string, array{0: list<string>, 1: int}> $git
   */
  #[DataProvider('dataProviderBranchDeploys')]
  public function testBranchDeploys(string $ref, string $deploy_branch, array $git, string $expected_branch): void {
    self::envSet('DEPLOY_REF', $ref);
    self::envSet('DEPLOY_BRANCH', $deploy_branch);
    $this->mockExecOutputs($git + self::gitTagsAt([]) + self::gitTip($ref, self::COMMIT));
    $this->mockPassthruCalls([0, 0]);

    $output = $this->runCommand('eddy-deploy-ref');

    $this->assertDeployed($expected_branch, '');
    $this->assertStringContainsString(sprintf('[ OK ] Commit %s is the tip of %s, which deploys to branch %s.', self::COMMIT, $ref, $expected_branch), $output);
    $this->assertStringNotContainsString('::', $output);
  }

  public static function dataProviderBranchDeploys(): \Iterator {
    yield 'feature branch' => ['feature/x', '', [], 'feature/x'];
    yield 'default branch' => ['main', '', [], 'main'];
    yield 'major branch' => ['2.x', '', [], '2.x'];
    yield 'default branch renamed' => ['main', '1.x', self::gitBranchExists('1.x', FALSE), '1.x'];
    yield 'default branch renamed to itself' => ['main', 'main', [], 'main'];
    yield 'major branch with a rename of the default branch' => ['2.x', '1.x', [], '2.x'];
    yield 'branch named like an unrelated tag' => ['1.0.0', '', [], '1.0.0'];
  }

  /**
   * @param list<string> $refs
   * @param array<string, int> $ancestors
   */
  #[DataProvider('dataProviderTagDeploys')]
  public function testTagDeploys(string $tag, string $deploy_branch, array $refs, array $ancestors, string $expected_branch): void {
    self::envSet('DEPLOY_REF', $tag);
    self::envSet('DEPLOY_BRANCH', $deploy_branch);
    $this->mockExecOutputs(self::gitTagsAt(['0.9.0', $tag]) + self::gitRefs($refs) + self::gitAncestors($ancestors));
    $this->mockPassthruCalls([0, 0]);

    $output = $this->runCommand('eddy-deploy-ref');

    $this->assertDeployed('', $tag);
    $this->assertStringContainsString(sprintf('[ OK ] Tag %s is a version on branch %s.', $tag, $expected_branch), $output);
  }

  public static function dataProviderTagDeploys(): \Iterator {
    yield 'on the default branch' => ['1.2.3', '', ['main'], ['main' => 0], 'main'];
    yield 'pre-release' => ['1.2.3-rc.1', '', ['main'], ['main' => 0], 'main'];
    yield 'on a major branch' => ['2.1.0', '', ['2.x', 'main'], ['2.x' => 0], '2.x'];
    yield 'on a major branch after the default branch' => ['2.1.0', '', ['main', '2.x'], ['main' => 1, '2.x' => 0], '2.x'];
    yield 'other branches are not checked' => ['1.2.3', '', ['HEAD', 'develop', 'release/5.x', '1.2.x', 'main'], ['main' => 0], 'main'];
    yield 'rename of the default branch leaves a tag alone' => ['1.2.3', '1.x', ['main'], ['main' => 0], 'main'];
  }

  /**
   * @param array<string, array{0: list<string>, 1: int}> $git
   */
  #[DataProvider('dataProviderTagFails')]
  public function testTagFails(string $tag, array $git, string $expected_error): void {
    self::envSet('DEPLOY_REF', $tag);
    $this->mockExecOutputs(self::gitTagsAt([$tag]) + $git);
    $this->mockPassthruCalls([0]);
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-deploy-ref', 1);

    $this->assertStringContainsString('::error::' . $expected_error . "\n", $output);
    $this->assertStringContainsString('[FAIL] ' . $expected_error . "\n", $output);
    $this->assertNotDeployed();
  }

  public static function dataProviderTagFails(): \Iterator {
    yield 'not a version' => ['v1.2.3', [], "Tag 'v1.2.3' is not a version, such as 1.2.3 or 1.2.3-rc.1, so it is not deployed."];
    yield 'nightly' => ['nightly', [], "Tag 'nightly' is not a version, such as 1.2.3 or 1.2.3-rc.1, so it is not deployed."];
    yield 'on no branch' => ['1.2.3', self::gitRefs(['main', '2.x']) + self::gitAncestors(['main' => 1, '2.x' => 1]), "Tag '1.2.3' is not on the default branch 'main' or a major branch, such as 1.x, so it is not deployed."];
    yield 'on another branch only' => ['1.2.3', self::gitRefs(['develop', 'release/5.x']), "Tag '1.2.3' is not on the default branch 'main' or a major branch, such as 1.x, so it is not deployed."];
    yield 'no branches' => ['1.2.3', self::gitRefs([]), "Tag '1.2.3' is not on the default branch 'main' or a major branch, such as 1.x, so it is not deployed."];
    yield 'branches unreadable' => ['1.2.3', [self::git('for-each-ref', 'refs/remotes/origin/') => [[], 128]], 'Unable to list the branches of origin.'];
  }

  /**
   * @param array<string, array{0: list<string>, 1: int}> $git
   */
  #[DataProvider('dataProviderBranchSkips')]
  public function testBranchSkips(string $ref, array $git): void {
    self::envSet('DEPLOY_REF', $ref);
    $this->mockExecOutputs($git);
    $this->mockPassthruCalls([0]);
    $this->mockQuit(0);

    $output = $this->runCommand('eddy-deploy-ref', 0);

    $message = sprintf('Skip deployment because %s is no longer the tip of %s.', self::COMMIT, $ref);
    $this->assertStringContainsString('::notice::' . $message . "\n", $output);
    $this->assertStringContainsString('[ OK ] ' . $message . "\n", $output);
    $this->assertNotDeployed();
  }

  public static function dataProviderBranchSkips(): \Iterator {
    yield 'branch moved' => ['feature/x', self::gitTagsAt([]) + self::gitTip('feature/x', self::OTHER_COMMIT)];
    yield 'branch deleted' => ['feature/x', self::gitTagsAt([]) + self::gitTip('feature/x', NULL)];
    yield 'commit unknown' => ['1.2.3', [self::git('tag', '--points-at', self::COMMIT) => [[], 129]] + self::gitTip('1.2.3', NULL)];
    yield 'tag of the same name on another commit' => ['1.2.3', self::gitTagsAt(['1.2.2']) + self::gitTip('1.2.3', self::OTHER_COMMIT)];
  }

  #[DataProvider('dataProviderBranchCollides')]
  public function testBranchCollides(string $ref): void {
    self::envSet('DEPLOY_REF', $ref);
    self::envSet('DEPLOY_BRANCH', '1.x');
    $this->mockExecOutputs(self::gitTagsAt([]) + self::gitTip($ref, self::COMMIT) + self::gitBranchExists('1.x', TRUE));
    $this->mockPassthruCalls([0]);
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-deploy-ref', 1);

    $error = "DEPLOY_BRANCH sends the default branch 'main' to '1.x', which is also a branch of this repository that deploys to its own name, so the 2 branches would replace each other's code there.";
    $this->assertStringContainsString('::error::' . $error . "\n", $output);
    $this->assertStringContainsString('[FAIL] ' . $error . "\n       Set DEPLOY_BRANCH to a name that no other branch of this repository has, or remove it.\n", $output);
    $this->assertNotDeployed();
  }

  public static function dataProviderBranchCollides(): \Iterator {
    yield 'default branch' => ['main'];
    yield 'branch that DEPLOY_BRANCH names' => ['1.x'];
  }

  public function testFetchFailureFails(): void {
    self::envSet('DEPLOY_REF', 'main');
    $this->mockExecOutputs([]);
    $this->mockPassthruCalls([128]);
    $this->mockQuit(128);

    $output = $this->runCommand('eddy-deploy-ref', 128);

    $this->assertStringContainsString('[FAIL] Unable to fetch the branches of origin.', $output);
    $this->assertNotDeployed();
  }

  public function testDeployFailureFails(): void {
    self::envSet('DEPLOY_REF', 'main');
    $this->mockExecOutputs(self::gitTagsAt([]) + self::gitTip('main', self::COMMIT));
    $this->mockPassthruCalls([0, 1]);
    $this->mockQuit(1);

    $this->runCommand('eddy-deploy-ref', 1);

    $this->assertDeployed('main', '');
  }

  #[DataProvider('dataProviderFetchAuthenticates')]
  public function testFetchAuthenticates(?string $token, ?string $existing_count, array $expected_fetch_env, string|false $expected_count_after): void {
    self::envSet('DEPLOY_REF', 'main');

    if ($token !== NULL) {
      self::envSet('GITHUB_TOKEN', $token);
    }

    if ($existing_count !== NULL) {
      self::envSet('GIT_CONFIG_COUNT', $existing_count);
    }

    $this->mockExecOutputs(self::gitTagsAt([]) + self::gitTip('main', self::COMMIT));
    $this->mockPassthruCalls([0, 0]);

    $this->runCommand('eddy-deploy-ref');

    $this->assertSame($expected_fetch_env, array_intersect_key($this->passthruCalls[0]['env'], array_flip(self::AUTH_VARIABLES)), 'The fetch must authenticate with the token alone.');
    $this->assertSame($expected_count_after, $this->passthruCalls[1]['env']['GIT_CONFIG_COUNT'], 'The token must be gone before the deployment pushes.');
    $this->assertFalse($this->passthruCalls[1]['env']['GIT_CONFIG_VALUE_0'], 'The token must be gone before the deployment pushes.');
  }

  public static function dataProviderFetchAuthenticates(): \Iterator {
    $header = 'AUTHORIZATION: basic ' . base64_encode('x-access-token:ghs_token');

    yield 'token' => ['ghs_token', NULL, ['GIT_CONFIG_COUNT' => '1', 'GIT_CONFIG_KEY_0' => 'http.extraheader', 'GIT_CONFIG_VALUE_0' => $header], FALSE];
    yield 'token over existing configuration' => ['ghs_token', '3', ['GIT_CONFIG_COUNT' => '1', 'GIT_CONFIG_KEY_0' => 'http.extraheader', 'GIT_CONFIG_VALUE_0' => $header], '3'];
    yield 'no token' => [NULL, NULL, ['GIT_CONFIG_COUNT' => FALSE, 'GIT_CONFIG_KEY_0' => FALSE, 'GIT_CONFIG_VALUE_0' => FALSE], FALSE];
    yield 'empty token' => ['', NULL, ['GIT_CONFIG_COUNT' => FALSE, 'GIT_CONFIG_KEY_0' => FALSE, 'GIT_CONFIG_VALUE_0' => FALSE], FALSE];
    yield 'no token keeps existing configuration' => [NULL, '3', ['GIT_CONFIG_COUNT' => '3', 'GIT_CONFIG_KEY_0' => FALSE, 'GIT_CONFIG_VALUE_0' => FALSE], '3'];
  }

  public function testOutsideGithubActionsPrintsNoAnnotations(): void {
    self::envUnset('GITHUB_ACTIONS');
    self::envSet('DEPLOY_REF', 'v1.2.3');
    $this->mockExecOutputs(self::gitTagsAt(['v1.2.3']));
    $this->mockPassthruCalls([0]);
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-deploy-ref', 1);

    $this->assertStringContainsString("[FAIL] Tag 'v1.2.3' is not a version", $output);
    $this->assertStringNotContainsString('::', $output);
  }

  #[DataProvider('dataProviderMissingValueFails')]
  public function testMissingValueFails(string $variable): void {
    self::envSet('DEPLOY_REF', 'main');
    self::envUnset($variable);
    $this->mockPassthruCalls([]);
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-deploy-ref', 1);

    $this->assertStringContainsString(sprintf('[FAIL] Missing required value for %s.', $variable), $output);
  }

  public static function dataProviderMissingValueFails(): \Iterator {
    yield 'ref' => ['DEPLOY_REF'];
    yield 'commit' => ['DEPLOY_COMMIT'];
    yield 'default branch' => ['DEPLOY_DEFAULT_BRANCH'];
  }

  /**
   * Assert that the run fetched, then ran 'eddy-deploy' with the destination.
   */
  protected function assertDeployed(string $branch, string $tag): void {
    $commands = array_column($this->passthruCalls, 'command');
    $deploy = sprintf('%s %s', self::shellQuote(PHP_BINARY), self::shellQuote(self::locationsRealpath(self::toolingDir() . '/src') . '/eddy-deploy'));

    $this->assertSame(['{ ' . self::FETCH . '; } 2>&1', $deploy], $commands);
    $this->assertSame($branch, $this->passthruCalls[1]['env']['DEPLOY_BRANCH'], 'eddy-deploy must receive the destination branch.');
    $this->assertSame($tag, $this->passthruCalls[1]['env']['DEPLOY_TAG'], 'eddy-deploy must receive the tag.');
  }

  /**
   * Assert that the run did not reach 'eddy-deploy'.
   */
  protected function assertNotDeployed(): void {
    $this->assertLessThanOrEqual(1, count($this->passthruCalls), 'eddy-deploy must not run.');
  }

  /**
   * Mock passthru() with the exit code of each call in turn.
   *
   * Each call records its command and the deployment and authentication
   * variables it sees.
   *
   * @param list<int> $exit_codes
   *   The exit codes. A call beyond the list fails the test.
   */
  protected function mockPassthruCalls(array $exit_codes): void {
    $this->mockFunction('passthru', function (string $command, ?int &$result_code = NULL) use ($exit_codes): ?bool {
      $index = count($this->passthruCalls);
      $this->assertArrayHasKey($index, $exit_codes, sprintf('passthru() called with unexpected command "%s".', $command));

      $env = [];

      foreach (['DEPLOY_BRANCH', 'DEPLOY_TAG', ...self::AUTH_VARIABLES] as $variable) {
        $env[$variable] = getenv($variable);
      }

      $this->passthruCalls[] = ['command' => $command, 'env' => $env];
      $result_code = $exit_codes[$index];

      return NULL;
    });
  }

  /**
   * Build the command line that git_output() runs.
   */
  protected static function git(string ...$arguments): string {
    return 'git ' . implode(' ', array_map(self::shellQuote(...), $arguments)) . ' 2>/dev/null';
  }

  /**
   * Answer the query for the tags on the tested commit.
   *
   * @param list<string> $tags
   *   The tags.
   *
   * @return array<string, array{0: list<string>, 1: int}>
   *   The exec() result.
   */
  protected static function gitTagsAt(array $tags): array {
    return [self::git('tag', '--points-at', self::COMMIT) => [$tags, 0]];
  }

  /**
   * Answer the query for the tip of a branch of 'origin'.
   *
   * @param string $branch
   *   The branch.
   * @param string|null $tip
   *   The tip, or NULL for a missing branch.
   *
   * @return array<string, array{0: list<string>, 1: int}>
   *   The exec() result.
   */
  protected static function gitTip(string $branch, ?string $tip): array {
    return [self::git('rev-parse', '--verify', '--quiet', 'refs/remotes/origin/' . $branch) => $tip === NULL ? [[], 1] : [[$tip], 0]];
  }

  /**
   * Answer the query for whether a branch of 'origin' exists.
   *
   * @return array<string, array{0: list<string>, 1: int}>
   *   The exec() result.
   */
  protected static function gitBranchExists(string $branch, bool $exists): array {
    return [self::git('show-ref', '--verify', '--quiet', 'refs/remotes/origin/' . $branch) => [[], $exists ? 0 : 1]];
  }

  /**
   * Answer the listing of the branches of 'origin'.
   *
   * @param list<string> $branches
   *   The branches, in the order git lists them.
   *
   * @return array<string, array{0: list<string>, 1: int}>
   *   The exec() result.
   */
  protected static function gitRefs(array $branches): array {
    $lines = array_map(static fn(string $branch): string => self::OTHER_COMMIT . " commit\trefs/remotes/origin/" . $branch, $branches);

    return [self::git('for-each-ref', 'refs/remotes/origin/') => [$lines, 0]];
  }

  /**
   * Answer whether the tested commit is on each branch of 'origin'.
   *
   * @param array<string, int> $branches
   *   The exit code of 'git merge-base --is-ancestor', keyed by branch.
   *
   * @return array<string, array{0: list<string>, 1: int}>
   *   The exec() results.
   */
  protected static function gitAncestors(array $branches): array {
    $results = [];

    foreach ($branches as $branch => $exit_code) {
      $results[self::git('merge-base', '--is-ancestor', self::COMMIT, 'refs/remotes/origin/' . $branch)] = [[], $exit_code];
    }

    return $results;
  }

}
