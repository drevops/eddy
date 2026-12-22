<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use function DrevOps\Eddy\Tooling\fail_annotated;
use function DrevOps\Eddy\Tooling\fetch_origin_branches;
use function DrevOps\Eddy\Tooling\local_deploy_ref;
use function DrevOps\Eddy\Tooling\origin_default_branch;
use function DrevOps\Eddy\Tooling\resolve_deploy_ref;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what a run of a branch or tag deploys, from the answers of git.
 *
 * Every git query and command is mocked, so each rule runs in isolation.
 * DeployWorkflowBranchTest runs the same rules against real repositories.
 */
#[CoversFunction('DrevOps\Eddy\Tooling\resolve_deploy_ref')]
#[CoversFunction('DrevOps\Eddy\Tooling\resolve_deploy_tag')]
#[CoversFunction('DrevOps\Eddy\Tooling\check_deploy_tip')]
#[CoversFunction('DrevOps\Eddy\Tooling\local_deploy_ref')]
#[CoversFunction('DrevOps\Eddy\Tooling\origin_default_branch')]
#[CoversFunction('DrevOps\Eddy\Tooling\fetch_origin_branches')]
#[CoversFunction('DrevOps\Eddy\Tooling\origin_on_github')]
#[CoversFunction('DrevOps\Eddy\Tooling\github_server_url')]
#[CoversFunction('DrevOps\Eddy\Tooling\fail_annotated')]
#[RunTestsInSeparateProcesses]
#[Group('p0')]
final class HelpersResolveDeployRefTest extends UnitTestCase {

  protected const string COMMIT = '1111111111111111111111111111111111111111';

  protected const string OTHER_COMMIT = '2222222222222222222222222222222222222222';

  protected const string FETCH = "git fetch --prune --no-tags origin '+refs/heads/*:refs/remotes/origin/*'";

  /**
   * The variables that the fetch authenticates with.
   */
  protected const array AUTH_VARIABLES = ['GIT_CONFIG_COUNT', 'GIT_CONFIG_KEY_0', 'GIT_CONFIG_VALUE_0', 'GIT_CONFIG_KEY_3', 'GIT_CONFIG_VALUE_3'];

  protected function setUp(): void {
    parent::setUp();

    self::envSet('GITHUB_ACTIONS', 'true');
    self::envUnset('DEBUG');

    foreach (self::AUTH_VARIABLES as $variable) {
      self::envUnset($variable);
    }
  }

  /**
   * @param array<string, array{0: list<string>, 1: int}> $git
   */
  #[DataProvider('dataProviderBranchDeploys')]
  public function testBranchDeploys(string $ref, string $default_destination, array $git, string $expected_branch): void {
    $this->mockProcOpenOutputs($git + self::gitTagsAt([]) + self::gitTip($ref, self::COMMIT));

    $target = NULL;
    $output = $this->capture(function () use ($ref, $default_destination, &$target): void {
      $target = resolve_deploy_ref($ref, self::COMMIT, 'main', $default_destination, TRUE);
    });

    $this->assertSame(['branch' => $expected_branch, 'tag' => ''], $target);
    // A rename that skips this branch is reported before the result.
    $note = $default_destination !== '' && $ref !== 'main' ? sprintf("       DEPLOY_BRANCH renames the destination of the default branch only, so %s deploys to its own name.\n", $ref) : '';
    $this->assertSame($note . sprintf("[ OK ] Commit %s is the tip of %s, which deploys to branch %s.\n", self::COMMIT, $ref, $expected_branch), $output);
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
   * @param list<string> $branches
   * @param array<string, int> $ancestors
   */
  #[DataProvider('dataProviderTagDeploys')]
  public function testTagDeploys(string $tag, string $default_destination, array $branches, array $ancestors, string $expected_branch): void {
    $this->mockProcOpenOutputs(self::gitTagsAt(['0.9.0', $tag]) + self::gitBranches($branches) + self::gitAncestors($ancestors));

    $target = NULL;
    $output = $this->capture(function () use ($tag, $default_destination, &$target): void {
      $target = resolve_deploy_ref($tag, self::COMMIT, 'main', $default_destination, TRUE);
    });

    $this->assertSame(['branch' => '', 'tag' => $tag], $target);
    $this->assertSame(sprintf("[ OK ] Tag %s is a version on branch %s.\n", $tag, $expected_branch), $output);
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
    $this->mockProcOpenOutputs(self::gitTagsAt([$tag]) + $git);
    $this->mockQuit(1);

    $output = $this->capture(static fn(): array => resolve_deploy_ref($tag, self::COMMIT, 'main', '', TRUE), 1);

    $this->assertSame('::error::' . $expected_error . "\n[FAIL] " . $expected_error . "\n", $output);
  }

  public static function dataProviderTagFails(): \Iterator {
    $off_branch = "Tag '1.2.3' is not on the default branch 'main' or a major branch, such as 1.x, so it is not deployed.";

    yield 'not a version' => ['v1.2.3', [], "Tag 'v1.2.3' is not a version, such as 1.2.3 or 1.2.3-rc.1, so it is not deployed."];
    yield 'nightly' => ['nightly', [], "Tag 'nightly' is not a version, such as 1.2.3 or 1.2.3-rc.1, so it is not deployed."];
    yield 'on no branch' => ['1.2.3', self::gitBranches(['main', '2.x']) + self::gitAncestors(['main' => 1, '2.x' => 1]), $off_branch];
    yield 'on another branch only' => ['1.2.3', self::gitBranches(['develop', 'release/5.x']), $off_branch];
    yield 'no branches' => ['1.2.3', self::gitBranches([]), $off_branch];
    yield 'branches unreadable' => ['1.2.3', [self::git('for-each-ref', '--format=%(refname:strip=3)', 'refs/remotes/origin/') => [[], 128]], 'Unable to list the branches of origin.'];
  }

  /**
   * @param array<string, array{0: list<string>, 1: int}> $git
   */
  #[DataProvider('dataProviderBranchSkips')]
  public function testBranchSkips(string $ref, array $git): void {
    $this->mockProcOpenOutputs($git);
    $this->mockQuit(0);

    $output = $this->capture(static fn(): array => resolve_deploy_ref($ref, self::COMMIT, 'main', '', TRUE), 0);

    $message = sprintf('Skip deployment because %s is no longer the tip of %s.', self::COMMIT, $ref);
    $this->assertSame('::notice::' . $message . "\n[ OK ] " . $message . "\n", $output);
  }

  public static function dataProviderBranchSkips(): \Iterator {
    yield 'branch moved' => ['feature/x', self::gitTagsAt([]) + self::gitTip('feature/x', self::OTHER_COMMIT)];
    yield 'branch deleted' => ['feature/x', self::gitTagsAt([]) + self::gitTip('feature/x', NULL)];
    yield 'commit unknown' => ['1.2.3', [self::git('tag', '--points-at', self::COMMIT) => [[], 129]] + self::gitTip('1.2.3', NULL)];
    yield 'tag of the same name on another commit' => ['1.2.3', self::gitTagsAt(['1.2.2']) + self::gitTip('1.2.3', self::OTHER_COMMIT)];
  }

  #[DataProvider('dataProviderBranchCollides')]
  public function testBranchCollides(string $ref): void {
    $this->mockProcOpenOutputs(self::gitTagsAt([]) + self::gitTip($ref, self::COMMIT) + self::gitBranchExists('1.x', TRUE));
    $this->mockQuit(1);

    $output = $this->capture(static fn(): array => resolve_deploy_ref($ref, self::COMMIT, 'main', '1.x', TRUE), 1);

    $error = "DEPLOY_BRANCH sends the default branch 'main' to '1.x', which is also a branch of this repository that deploys to its own name, so the 2 branches would replace each other's code there.";
    $this->assertSame('::error::' . $error . "\n[FAIL] " . $error . "\n       Set DEPLOY_BRANCH to a name that no other branch of this repository has, or remove it.\n", $output);
  }

  public static function dataProviderBranchCollides(): \Iterator {
    yield 'default branch' => ['main'];
    yield 'branch that DEPLOY_BRANCH names' => ['1.x'];
  }

  /**
   * @param array<string, array{0: list<string>, 1: int}> $git
   */
  #[DataProvider('dataProviderLocalTip')]
  public function testLocalTip(array $git, ?string $expected_error): void {
    $this->mockProcOpenOutputs(self::gitTagsAt([]) + $git);

    if ($expected_error === NULL) {
      $target = NULL;
      $this->capture(function () use (&$target): void {
        $target = resolve_deploy_ref('main', self::COMMIT, 'main', '', FALSE);
      });

      $this->assertSame(['branch' => 'main', 'tag' => ''], $target);

      return;
    }

    $this->mockQuit(1);

    $output = $this->capture(static fn(): array => resolve_deploy_ref('main', self::COMMIT, 'main', '', FALSE), 1);

    $this->assertSame('::error::' . $expected_error . "\n[FAIL] " . $expected_error . "\n", $output);
  }

  public static function dataProviderLocalTip(): \Iterator {
    $ancestor = self::git('merge-base', '--is-ancestor', self::COMMIT, 'refs/remotes/origin/main');

    yield 'pushed' => [self::gitTip('main', self::COMMIT), NULL];
    yield 'commits not pushed' => [self::gitTip('main', self::OTHER_COMMIT) + [$ancestor => [[], 1]], "Branch 'main' has commits that are not on origin. Push them, then deploy again."];
    yield 'behind origin' => [self::gitTip('main', self::OTHER_COMMIT) + [$ancestor => [[], 0]], "Branch 'main' is behind origin. Pull it, then deploy again."];
    yield 'not on origin' => [self::gitTip('main', NULL), "Branch 'main' is not on origin. Push it, then deploy again."];
  }

  /**
   * @param array<string, array{0: list<string>, 1: int}> $git
   * @param array{ref: string, commit: string}|null $expected
   */
  #[DataProvider('dataProviderLocalDeployRef')]
  public function testLocalDeployRef(string $tag, array $git, ?array $expected, ?string $expected_error): void {
    $this->mockProcOpenOutputs($git);

    if ($expected_error !== NULL) {
      $this->mockQuit(1);

      $output = $this->capture(static fn(): array => local_deploy_ref($tag), 1);

      $this->assertStringContainsString('[FAIL] ' . $expected_error, $output);

      return;
    }

    $this->assertSame($expected, local_deploy_ref($tag));
  }

  public static function dataProviderLocalDeployRef(): \Iterator {
    $head = self::git('symbolic-ref', '--quiet', 'HEAD');
    $commit = self::git('rev-parse', 'HEAD');
    $tag = self::git('rev-parse', '--verify', '--quiet', 'refs/tags/1.2.3^{commit}');
    $detached = 'Unable to determine the branch to deploy because HEAD is detached. Check out a branch, or set DEPLOY_REF and DEPLOY_COMMIT.';

    yield 'branch' => ['', [$head => [['refs/heads/feature/x'], 0], $commit => [[self::COMMIT], 0]], ['ref' => 'feature/x', 'commit' => self::COMMIT], NULL];
    yield 'branch named like a tag' => ['', [$head => [['refs/heads/main'], 0], $commit => [[self::COMMIT], 0]], ['ref' => 'main', 'commit' => self::COMMIT], NULL];
    yield 'detached HEAD' => ['', [$head => [[], 128]], NULL, $detached];
    yield 'empty branch name' => ['', [$head => [['refs/heads/'], 0]], NULL, $detached];
    yield 'ref outside the branches' => ['', [$head => [['refs/remotes/origin/main'], 0]], NULL, $detached];
    yield 'tag' => ['1.2.3', [$tag => [[self::COMMIT], 0]], ['ref' => '1.2.3', 'commit' => self::COMMIT], NULL];
    yield 'missing tag' => ['1.2.3', [$tag => [[], 1]], NULL, "Tag '1.2.3' does not exist."];
  }

  /**
   * @param array{0: list<string>, 1: int} $result
   */
  #[DataProvider('dataProviderOriginDefaultBranch')]
  public function testOriginDefaultBranch(array $result, ?string $expected, int $refresh_exit_code = 0): void {
    $this->mockProcOpenOutputs([
      self::git('remote', 'set-head', 'origin', '--auto') => [[], $refresh_exit_code],
      self::git('symbolic-ref', '--quiet', 'refs/remotes/origin/HEAD') => $result,
    ]);

    if ($expected !== NULL) {
      $this->assertSame($expected, origin_default_branch());

      return;
    }

    $this->mockQuit(1);

    $output = $this->capture(static fn(): string => origin_default_branch(), 1);

    $this->assertStringContainsString('[FAIL] Unable to determine the default branch of origin. Set DEPLOY_DEFAULT_BRANCH, or run "git remote set-head origin --auto".', $output);
  }

  public static function dataProviderOriginDefaultBranch(): \Iterator {
    yield 'main' => [[['refs/remotes/origin/main'], 0], 'main'];
    yield 'branch below a directory' => [[['refs/remotes/origin/release/5.x'], 0], 'release/5.x'];
    yield 'no origin HEAD' => [[[], 1], NULL];
    yield 'another remote' => [[['refs/remotes/upstream/main'], 0], NULL];
    yield 'empty branch' => [[['refs/remotes/origin/'], 0], NULL];
    // An unreachable origin keeps the 'origin/HEAD' of the clone.
    yield 'refresh fails' => [[['refs/remotes/origin/main'], 0], 'main', 128];
  }

  public function testFailAnnotatedOutsideGithubActions(): void {
    self::envUnset('GITHUB_ACTIONS');
    $this->mockQuit(1);

    $output = $this->capture(static fn() => fail_annotated('Failed.', 'Fix it.'), 1);

    $this->assertSame("[FAIL] Failed.\n       Fix it.\n", $output);
  }

  /**
   * @param array<string, string|false> $expected_fetch_env
   */
  #[DataProvider('dataProviderFetchAuthenticates')]
  public function testFetchAuthenticates(string $token, ?string $existing_count, array $expected_fetch_env, string|false $expected_count_after): void {
    if ($existing_count !== NULL) {
      self::envSet('GIT_CONFIG_COUNT', $existing_count);
    }

    self::envUnset('GITHUB_SERVER_URL');
    $this->mockProcOpenOutputs(self::gitOriginUrls(['https://github.com/acme/project.git'], ['https://github.com/acme/project.git']));

    $seen = [];
    $this->mockFunction('passthru', function (string $command, ?int &$result_code = NULL) use (&$seen): ?bool {
      $this->assertSame('{ ' . self::FETCH . '; } 2>&1', $command);

      foreach (self::AUTH_VARIABLES as $variable) {
        $seen[$variable] = getenv($variable);
      }

      $result_code = 0;

      return NULL;
    });

    $this->capture(static fn() => fetch_origin_branches($token));

    $this->assertSame($expected_fetch_env, $seen, 'The fetch must authenticate with the token alone.');
    $this->assertSame($expected_count_after, getenv('GIT_CONFIG_COUNT'), 'The token must be gone after the fetch.');
    $this->assertFalse(getenv('GIT_CONFIG_VALUE_0'), 'The token must be gone after the fetch.');
    $this->assertFalse(getenv('GIT_CONFIG_VALUE_3'), 'The token must be gone after the fetch.');
  }

  public static function dataProviderFetchAuthenticates(): \Iterator {
    $header = 'AUTHORIZATION: basic ' . base64_encode('x-access-token:ghs_token');
    $key = 'http.https://github.com/.extraheader';
    $unset = ['GIT_CONFIG_COUNT' => FALSE, 'GIT_CONFIG_KEY_0' => FALSE, 'GIT_CONFIG_VALUE_0' => FALSE, 'GIT_CONFIG_KEY_3' => FALSE, 'GIT_CONFIG_VALUE_3' => FALSE];

    yield 'token' => ['ghs_token', NULL, array_merge($unset, ['GIT_CONFIG_COUNT' => '1', 'GIT_CONFIG_KEY_0' => $key, 'GIT_CONFIG_VALUE_0' => $header]), FALSE];
    // The entries of the environment stay, and the header follows them.
    yield 'token after existing configuration' => ['ghs_token', '3', array_merge($unset, ['GIT_CONFIG_COUNT' => '4', 'GIT_CONFIG_KEY_3' => $key, 'GIT_CONFIG_VALUE_3' => $header]), '3'];
    yield 'token after a count that is not a number' => ['ghs_token', 'x', array_merge($unset, ['GIT_CONFIG_COUNT' => '1', 'GIT_CONFIG_KEY_0' => $key, 'GIT_CONFIG_VALUE_0' => $header]), 'x'];
    yield 'no token' => ['', NULL, $unset, FALSE];
    yield 'no token keeps existing configuration' => ['', '3', ['GIT_CONFIG_COUNT' => '3'] + $unset, '3'];
  }

  /**
   * @param list<string>|null $fetch_urls
   * @param list<string>|null $push_urls
   */
  #[DataProvider('dataProviderFetchSendsTokenToGithubOnly')]
  public function testFetchSendsTokenToGithubOnly(?string $server, ?array $fetch_urls, ?array $push_urls, bool $expected_sent): void {
    if ($server === NULL) {
      self::envUnset('GITHUB_SERVER_URL');
    }
    else {
      self::envSet('GITHUB_SERVER_URL', $server);
    }

    $this->mockProcOpenOutputs(self::gitOriginUrls($fetch_urls, $push_urls));

    $sent = NULL;
    $this->mockFunction('passthru', function (string $command, ?int &$result_code = NULL) use (&$sent): ?bool {
      $sent = getenv('GIT_CONFIG_VALUE_0') !== FALSE;
      $result_code = 0;

      return NULL;
    });

    $output = $this->capture(static fn() => fetch_origin_branches('ghs_token'));

    $this->assertSame($expected_sent, $sent, 'The token must reach only a repository on the GitHub server.');
    $this->assertSame($expected_sent ? '' : "       GITHUB_TOKEN is not sent, since origin is not a repository on GitHub.\n", $output);
  }

  public static function dataProviderFetchSendsTokenToGithubOnly(): \Iterator {
    $github = ['https://github.com/acme/project.git'];

    yield 'GitHub' => [NULL, $github, $github, TRUE];
    yield 'GitHub server of the runner' => ['https://git.example.com/', ['https://git.example.com/acme/project.git'], ['https://git.example.com/acme/project.git'], TRUE];
    yield 'GitHub with several URLs' => [NULL, ['https://github.com/acme/project.git', 'https://github.com/acme/mirror.git'], $github, TRUE];
    yield 'another host' => [NULL, ['https://gitlab.com/acme/project.git'], ['https://gitlab.com/acme/project.git'], FALSE];
    yield 'host that starts like GitHub' => [NULL, ['https://github.com.example.com/acme/project.git'], ['https://github.com.example.com/acme/project.git'], FALSE];
    yield 'plain HTTP' => [NULL, ['http://github.com/acme/project.git'], ['http://github.com/acme/project.git'], FALSE];
    yield 'SSH' => [NULL, ['git@github.com:acme/project.git'], ['git@github.com:acme/project.git'], FALSE];
    yield 'push URL elsewhere' => [NULL, $github, ['https://gitlab.com/acme/project.git'], FALSE];
    yield 'second fetch URL elsewhere' => [NULL, ['https://github.com/acme/project.git', 'https://gitlab.com/acme/project.git'], $github, FALSE];
    yield 'server of the runner, origin on github.com' => ['https://git.example.com', $github, $github, FALSE];
    yield 'no origin' => [NULL, NULL, NULL, FALSE];
    yield 'no push URL' => [NULL, $github, NULL, FALSE];
  }

  public function testFetchFailureFails(): void {
    $this->mockPassthru(['cmd' => self::FETCH, 'output' => 'fatal: unable to access', 'result_code' => 128]);
    $this->mockQuit(128);

    $output = $this->capture(static fn() => fetch_origin_branches(''), 128);

    $this->assertSame("fatal: unable to access[FAIL] Unable to fetch the branches of origin.\n", $output);
  }

  /**
   * Build the key of a git command for mockProcOpenOutputs().
   */
  protected static function git(string ...$arguments): string {
    return implode(' ', ['git', ...$arguments]);
  }

  /**
   * Answer the queries for the fetch and push URLs of 'origin'.
   *
   * @param list<string>|null $fetch
   *   The fetch URLs, or NULL when 'origin' is missing.
   * @param list<string>|null $push
   *   The push URLs, or NULL when git fails to list them.
   *
   * @return array<string, array{0: list<string>, 1: int}>
   *   The git results.
   */
  protected static function gitOriginUrls(?array $fetch, ?array $push): array {
    return [
      self::git('remote', 'get-url', '--all', 'origin') => $fetch === NULL ? [[], 2] : [$fetch, 0],
      self::git('remote', 'get-url', '--push', '--all', 'origin') => $push === NULL ? [[], 2] : [$push, 0],
    ];
  }

  /**
   * Answer the query for the tags on the tested commit.
   *
   * @param list<string> $tags
   *   The tags.
   *
   * @return array<string, array{0: list<string>, 1: int}>
   *   The git result.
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
   *   The git result.
   */
  protected static function gitTip(string $branch, ?string $tip): array {
    return [self::git('rev-parse', '--verify', '--quiet', 'refs/remotes/origin/' . $branch) => $tip === NULL ? [[], 1] : [[$tip], 0]];
  }

  /**
   * Answer the query for whether a branch of 'origin' exists.
   *
   * @return array<string, array{0: list<string>, 1: int}>
   *   The git result.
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
   *   The git result.
   */
  protected static function gitBranches(array $branches): array {
    return [self::git('for-each-ref', '--format=%(refname:strip=3)', 'refs/remotes/origin/') => [$branches, 0]];
  }

  /**
   * Answer whether the tested commit is on each branch of 'origin'.
   *
   * @param array<string, int> $branches
   *   The exit code of 'git merge-base --is-ancestor', keyed by branch.
   *
   * @return array<string, array{0: list<string>, 1: int}>
   *   The git results.
   */
  protected static function gitAncestors(array $branches): array {
    $results = [];

    foreach ($branches as $branch => $exit_code) {
      $results[self::git('merge-base', '--is-ancestor', self::COMMIT, 'refs/remotes/origin/' . $branch)] = [[], $exit_code];
    }

    return $results;
  }

}
