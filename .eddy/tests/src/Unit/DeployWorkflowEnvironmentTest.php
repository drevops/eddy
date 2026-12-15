<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use DrevOps\Eddy\Tests\Traits\DeployWorkflowTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that a version tag deploys through 'release' and a branch 'canary'.
 *
 * A 'workflow_run' job always has the default branch as its ref, so the
 * environment's deployment rules can't tell a tag from a branch. The job
 * picks the environment from the name of the pushed ref instead.
 *
 * GitHub evaluates the expression, so the test reads it out of the workflow
 * and checks the names it routes against the rule it implements.
 */
#[Group('p0')]
final class DeployWorkflowEnvironmentTest extends UnitTestCase {

  use DeployWorkflowTrait;

  protected const string EXPRESSION = "\${{ github.event.workflow_run.head_branch != github.event.repository.default_branch && !(endsWith(github.event.workflow_run.head_branch, '.x') && !contains(github.event.workflow_run.head_branch, '-')) && 'release' || 'canary' }}";

  public function testExpression(): void {
    $environment = self::deployChild(self::deployJob(), 'environment');

    $this->assertIsString($environment, 'The deploy job must pick its environment with an expression.');
    $this->assertSame(self::EXPRESSION, $environment, 'The environment expression changed. Update the names below to match the new rule.');
  }

  #[DataProvider('dataProviderEnvironment')]
  public function testEnvironment(string $head_branch, string $expected): void {
    $this->assertSame($expected, self::environment($head_branch, '1.x'));
  }

  public static function dataProviderEnvironment(): \Iterator {
    yield 'default branch' => ['1.x', 'canary'];
    yield 'other .x branch' => ['2.x', 'canary'];
    yield 'other default branch name' => ['main', 'release'];
    yield 'version tag' => ['1.2.3', 'release'];
    yield 'pre-release tag' => ['1.2.3-rc.1', 'release'];
    yield 'pre-release tag ending in .x' => ['1.2.3-rc.x', 'release'];
    yield 'other branch' => ['develop', 'release'];
    yield 'branch with a hyphen' => ['feature-1.x', 'release'];
  }

  /**
   * Evaluate the rule that the expression implements.
   *
   * @param string $head_branch
   *   The branch or tag that the 'Test' run tested.
   * @param string $default_branch
   *   The default branch of the repository.
   *
   * @return string
   *   The environment name.
   */
  protected static function environment(string $head_branch, string $default_branch): string {
    $branch_like = str_ends_with($head_branch, '.x') && !str_contains($head_branch, '-');

    return $head_branch !== $default_branch && !$branch_like ? 'release' : 'canary';
  }

}
