<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests the condition of the assign author job.
 *
 * The job holds a `pull-requests: write` token and runs a third-party action
 * from the pull request's merge ref.
 */
#[Group('p0')]
final class AssignAuthorWorkflowTest extends UnitTestCase {

  #[DataProvider('dataProviderJobIsGated')]
  public function testJobIsGated(string $condition, string $message): void {
    $this->assertStringContainsString($condition, self::jobCondition(), $message);
  }

  public static function dataProviderJobIsGated(): \Iterator {
    yield 'own repository' => [
      'condition' => 'github.event.pull_request.head.repo.full_name == github.repository',
      'message' => 'A fork pull request gets a read-only token, so the job must skip it.',
    ];

    yield 'not Renovate' => [
      'condition' => "github.event.pull_request.user.login != 'renovate[bot]'",
      'message' => 'A Renovate pull request can move the action digest, so the job must skip it, otherwise unreviewed code runs with the write token.',
    ];
  }

  public function testConditionHasNoDisjunction(): void {
    $this->assertStringNotContainsString('||', self::jobCondition(), 'Every gate of the assign author condition must hold on its own, so the condition cannot contain a disjunction.');
  }

  /**
   * Read the condition guarding the assign author job.
   *
   * @return string
   *   The condition, with its whitespace collapsed.
   */
  protected static function jobCondition(): string {
    $node = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/assign-author.yml'));

    foreach (['jobs', 'assign-author', 'if'] as $key) {
      $node = is_array($node) && array_key_exists($key, $node) ? $node[$key] : NULL;
    }

    $condition = $node;

    if (!is_string($condition)) {
      self::fail('The assign-author job of assign-author.yml declares no condition.');
    }

    return trim((string) preg_replace('/\s+/', ' ', $condition));
  }

}
