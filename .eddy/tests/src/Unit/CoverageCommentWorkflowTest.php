<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests the coverage comment step of the test workflow.
 *
 * The step runs a third-party action from the pull request's merge ref with
 * the `pull-requests: write` token of the test job.
 */
#[Group('p0')]
final class CoverageCommentWorkflowTest extends UnitTestCase {

  protected const string STEP = 'Post coverage summary as PR comment';

  #[DataProvider('dataProviderStepIsGated')]
  public function testStepIsGated(string $condition, string $message): void {
    $this->assertStringContainsString($condition, self::stepCondition(), $message);
  }

  public static function dataProviderStepIsGated(): \Iterator {
    yield 'pull request' => [
      'condition' => "github.event_name == 'pull_request'",
      'message' => 'Only a pull request has a conversation to comment on.',
    ];

    yield 'PHPUnit runner' => [
      'condition' => "env.CI_IS_PHPUNIT_RUNNER == 'true'",
      'message' => 'Only a runner that runs PHPUnit has a coverage report.',
    ];

    yield 'first runner' => [
      'condition' => "env.CI_RUNNER_INDEX == '0'",
      'message' => 'Every leg would otherwise overwrite the same comment.',
    ];

    yield 'opt-out' => [
      'condition' => "vars.CI_CODE_COVERAGE_PR_COMMENT_SKIP != '1'",
      'message' => 'A project must be able to turn the comment off with a repository variable.',
    ];

    yield 'own repository' => [
      'condition' => 'github.event.pull_request.head.repo.full_name == github.repository',
      'message' => 'A fork pull request gets a read-only token, so the step must skip it.',
    ];

    yield 'not Renovate' => [
      'condition' => "github.event.pull_request.user.login != 'renovate[bot]'",
      'message' => 'A Renovate pull request can move the action digest, so the step must skip it, otherwise unreviewed code runs with the write token.',
    ];
  }

  public function testConditionHasNoDisjunction(): void {
    $this->assertStringNotContainsString('||', self::stepCondition(), 'Every gate of the coverage comment condition must hold on its own, so the condition cannot contain a disjunction.');
  }

  public function testTestJobPermissions(): void {
    $this->assertSame(['contents' => 'read', 'pull-requests' => 'write'], self::testJob()['permissions'] ?? NULL);
  }

  /**
   * Read the condition guarding the coverage comment step.
   *
   * @return string
   *   The condition, with its whitespace collapsed.
   */
  protected static function stepCondition(): string {
    $steps = self::testJob()['steps'] ?? NULL;

    if (!is_array($steps)) {
      self::fail('The test job of test.yml has no steps.');
    }

    foreach ($steps as $step) {
      if (is_array($step) && ($step['name'] ?? NULL) === self::STEP && is_string($step['if'] ?? NULL)) {
        return trim((string) preg_replace('/\s+/', ' ', $step['if']));
      }
    }

    self::fail(sprintf('The test job of test.yml has no "%s" step with a condition.', self::STEP));
  }

  /**
   * Read the test job of the test workflow.
   *
   * @return array<mixed>
   *   The job.
   */
  protected static function testJob(): array {
    $workflow = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/test.yml'));
    $job = is_array($workflow) && is_array($workflow['jobs'] ?? NULL) ? ($workflow['jobs']['test'] ?? NULL) : NULL;

    if (!is_array($job)) {
      self::fail('test.yml has no test job.');
    }

    return $job;
  }

}
