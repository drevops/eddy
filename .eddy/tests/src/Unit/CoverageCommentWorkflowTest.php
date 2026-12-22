<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests the coverage comment job of the test workflow.
 *
 * The job holds a `pull-requests: write` token, runs third-party actions from
 * the pull request's merge ref and reads coverage reports that pull request
 * code wrote.
 */
#[Group('p0')]
final class CoverageCommentWorkflowTest extends UnitTestCase {

  #[DataProvider('dataProviderJobIsGated')]
  public function testJobIsGated(string $condition, string $message): void {
    $this->assertStringContainsString($condition, self::jobCondition(), $message);
  }

  public static function dataProviderJobIsGated(): \Iterator {
    yield 'pull request' => [
      'condition' => "github.event_name == 'pull_request'",
      'message' => 'Only a pull request has a conversation to comment on.',
    ];

    yield 'opt-out' => [
      'condition' => "vars.CI_CODE_COVERAGE_PR_COMMENT_SKIP != '1'",
      'message' => 'A project must be able to turn the comment off with a repository variable.',
    ];

    yield 'own repository' => [
      'condition' => 'github.event.pull_request.head.repo.full_name == github.repository',
      'message' => 'A fork pull request gets a read-only token, so the job must skip it.',
    ];

    yield 'not Renovate' => [
      'condition' => "github.event.pull_request.user.login != 'renovate[bot]'",
      'message' => 'A Renovate pull request can move the action digests, so the job must skip it, otherwise unreviewed code runs with the write token.',
    ];
  }

  public function testConditionHasNoDisjunction(): void {
    $this->assertStringNotContainsString('||', self::jobCondition(), 'Every gate of the coverage comment condition must hold on its own, so the condition cannot contain a disjunction.');
  }

  public function testJobPermissions(): void {
    $this->assertSame(['pull-requests' => 'write'], self::job('comment-coverage')['permissions'] ?? NULL);
  }

  public function testJobRunsNoRepositoryCode(): void {
    $steps = self::job('comment-coverage')['steps'] ?? NULL;
    $this->assertIsArray($steps);

    foreach ($steps as $step) {
      $this->assertIsArray($step);
      $uses = is_string($step['uses'] ?? NULL) ? $step['uses'] : '';

      $this->assertStringStartsNotWith('actions/checkout@', $uses, 'The job holds a write token, so it must not check out the pull request.');
      $this->assertStringStartsNotWith('./', $uses, 'The job holds a write token, so it must not run a local action of the pull request.');
    }
  }

  public function testTestJobHasNoPullRequestWrite(): void {
    $permissions = self::job('test')['permissions'] ?? NULL;
    $this->assertIsArray($permissions);

    $this->assertArrayNotHasKey('pull-requests', $permissions, 'The test job runs pull request code, so the comment job must hold the pull request token instead.');
  }

  /**
   * Read the condition guarding the coverage comment job.
   *
   * @return string
   *   The condition, with its whitespace collapsed.
   */
  protected static function jobCondition(): string {
    $condition = self::job('comment-coverage')['if'] ?? NULL;

    if (!is_string($condition)) {
      self::fail('The comment-coverage job of test.yml declares no condition.');
    }

    return trim((string) preg_replace('/\s+/', ' ', $condition));
  }

  /**
   * Read a job of the test workflow.
   *
   * @param string $name
   *   The job ID.
   *
   * @return array<mixed>
   *   The job.
   */
  protected static function job(string $name): array {
    $workflow = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/test.yml'));
    $job = is_array($workflow) && is_array($workflow['jobs'] ?? NULL) ? ($workflow['jobs'][$name] ?? NULL) : NULL;

    if (!is_array($job)) {
      self::fail(sprintf('test.yml has no %s job.', $name));
    }

    return $job;
  }

}
