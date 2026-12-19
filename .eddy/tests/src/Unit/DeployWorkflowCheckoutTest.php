<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use DrevOps\Eddy\Tests\Traits\DeployWorkflowTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the commit the deploy workflow publishes.
 *
 * A `workflow_run` event resolves refs against the default branch, so a
 * checkout that names no ref holds default-branch code. The deploy script then
 * pushes that code under the triggering branch's name.
 *
 * Naming the tested commit is safe only while the job is gated on a push from
 * this repository. The deployment key is in scope for whatever is checked out.
 *
 * Scorecard reports a checkout "ref" that names the event context, whatever
 * the job condition, so the checkout reads the commit from the job "env".
 *
 * Neither half can be executed locally, so both are read out of the workflow.
 */
#[Group('p0')]
final class DeployWorkflowCheckoutTest extends UnitTestCase {

  use DeployWorkflowTrait;

  protected const string STEP = 'Checkout code';

  protected const string CHECKOUT_ACTION = 'actions/checkout@';

  #[DataProvider('dataProviderCheckoutInput')]
  public function testCheckoutInput(string $input, string|int $expected, string $message): void {
    $this->assertSame($expected, self::deployChild(self::deployChild(self::deployStep(self::STEP), 'with'), $input), $message);
  }

  public static function dataProviderCheckoutInput(): \Iterator {
    yield 'ref' => [
      'ref',
      '${{ env.HEAD_SHA }}',
      sprintf('The "%s" step must check out the commit that triggered the run, otherwise the deployment publishes default-branch code.', self::STEP),
    ];

    yield 'fetch-depth' => [
      'fetch-depth',
      0,
      sprintf('The "%s" step must fetch every branch and tag: the deploy step compares the commit with its branch tip and detects tag pushes.', self::STEP),
    ];
  }

  public function testEveryCheckoutNamesItsRef(): void {
    $unnamed = [];

    foreach (self::deploySteps() as $step) {
      $uses = self::deployChild($step, 'uses');

      if (!is_string($uses)) {
        continue;
      }

      if (!str_starts_with($uses, self::CHECKOUT_ACTION)) {
        continue;
      }

      if (!is_string(self::deployChild(self::deployChild($step, 'with'), 'ref'))) {
        $name = self::deployChild($step, 'name');
        $unnamed[] = is_string($name) ? $name : $uses;
      }
    }

    $this->assertSame([], $unnamed, sprintf('The deploy job checks out without naming a ref in: %s', implode(', ', $unnamed)));
  }

  public function testJobEnvironmentHoldsTestedCommit(): void {
    $this->assertSame('${{ github.event.workflow_run.head_sha }}', self::deployChild(self::deployChild(self::deployJob(), 'env'), 'HEAD_SHA'), 'The deploy job must set HEAD_SHA to the commit that the "Test" run tested, which the checkout and the deploy step both read.');
  }

  #[DataProvider('dataProviderCheckoutRefAvoidsEventContext')]
  public function testCheckoutRefAvoidsEventContext(string $context): void {
    $refs = [];

    foreach (self::deploySteps() as $step) {
      $uses = self::deployChild($step, 'uses');

      if (!is_string($uses)) {
        continue;
      }

      if (!str_starts_with($uses, self::CHECKOUT_ACTION)) {
        continue;
      }

      $ref = self::deployChild(self::deployChild($step, 'with'), 'ref');

      if (is_string($ref) && str_contains($ref, $context)) {
        $refs[] = $ref;
      }
    }

    $this->assertSame([], $refs, sprintf('A checkout "ref" of the deploy job names "%s", which OpenSSF Scorecard reports as an untrusted code checkout. Read the value through the job "env" instead.', $context));
  }

  public static function dataProviderCheckoutRefAvoidsEventContext(): \Iterator {
    yield 'workflow_run' => ['github.event.workflow_run'];
    yield 'pull_request' => ['github.event.pull_request'];
  }

  #[DataProvider('dataProviderJobIsGated')]
  public function testJobIsGated(string $condition, string $message): void {
    $this->assertStringContainsString($condition, self::deployCondition(), $message);
  }

  public static function dataProviderJobIsGated(): \Iterator {
    yield 'successful run' => [
      'condition' => "github.event.workflow_run.conclusion == 'success'",
      'message' => 'A failed test run must not be deployed.',
    ];

    yield 'push event' => [
      'condition' => "github.event.workflow_run.event == 'push'",
      'message' => 'A pull request must not be deployed, otherwise unmerged code reaches the remote branch.',
    ];

    yield 'own repository' => [
      'condition' => 'github.event.workflow_run.head_repository.full_name == github.repository',
      'message' => 'A run originating from a fork must not be deployed, otherwise fork-controlled code reaches the deployment key.',
    ];
  }

  public function testConditionHasNoDisjunction(): void {
    $this->assertStringNotContainsString('||', self::deployCondition(), 'Every gate of the deploy condition must hold on its own, so the condition cannot contain a disjunction.');
  }

  /**
   * Read the condition guarding the deploy job.
   *
   * @return string
   *   The condition, with its folded whitespace collapsed.
   */
  protected static function deployCondition(): string {
    $condition = self::deployChild(self::deployJob(), 'if');

    if (!is_string($condition)) {
      self::fail(sprintf('The deploy job of %s declares no condition.', basename(self::deployWorkflowPath())));
    }

    return trim((string) preg_replace('/\s+/', ' ', $condition));
  }

}
