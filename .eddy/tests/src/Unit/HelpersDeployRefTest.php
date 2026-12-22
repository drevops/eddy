<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Tests\Traits\GitTrait;
use function DrevOps\Eddy\Tooling\git_output;
use function DrevOps\Eddy\Tooling\github_annotation;
use function DrevOps\Eddy\Tooling\is_major_branch;
use function DrevOps\Eddy\Tooling\is_version_tag;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[CoversFunction('DrevOps\Eddy\Tooling\is_version_tag')]
#[CoversFunction('DrevOps\Eddy\Tooling\is_major_branch')]
#[CoversFunction('DrevOps\Eddy\Tooling\git_output')]
#[CoversFunction('DrevOps\Eddy\Tooling\github_annotation')]
#[Group('p0')]
final class HelpersDeployRefTest extends UnitTestCase {

  use GitTrait;

  #[DataProvider('dataProviderIsVersionTag')]
  public function testIsVersionTag(string $name, bool $expected): void {
    $this->assertSame($expected, is_version_tag($name));
  }

  public static function dataProviderIsVersionTag(): \Iterator {
    yield 'version' => ['1.2.3', TRUE];
    yield 'version with numbers of several digits' => ['10.20.300', TRUE];
    yield 'version with zeros' => ['0.0.0', TRUE];
    yield 'release candidate' => ['1.2.3-rc.1', TRUE];
    yield 'suffix with letters only' => ['1.2.3-beta', TRUE];
    yield 'suffix with hyphens' => ['1.2.3-rc-1', TRUE];
    yield 'suffix that ends in .x' => ['1.2.3-rc.x', TRUE];
    yield 'leading v' => ['v1.2.3', FALSE];
    yield 'build metadata' => ['1.2.3+build.1', FALSE];
    yield '2 numbers' => ['1.2', FALSE];
    yield '4 numbers' => ['1.2.3.4', FALSE];
    yield 'empty suffix' => ['1.2.3-', FALSE];
    yield 'suffix with a slash' => ['1.2.3-rc/1', FALSE];
    yield 'suffix with an underscore' => ['1.2.3-rc_1', FALSE];
    yield 'major branch' => ['1.x', FALSE];
    yield 'name' => ['nightly', FALSE];
    yield 'trailing line break' => ["1.2.3\n", FALSE];
    yield 'empty' => ['', FALSE];
  }

  #[DataProvider('dataProviderIsMajorBranch')]
  public function testIsMajorBranch(string $name, bool $expected): void {
    $this->assertSame($expected, is_major_branch($name));
  }

  public static function dataProviderIsMajorBranch(): \Iterator {
    yield 'single digit' => ['1.x', TRUE];
    yield 'several digits' => ['10.x', TRUE];
    yield 'zero' => ['0.x', TRUE];
    yield 'minor branch' => ['1.2.x', FALSE];
    yield 'below a directory' => ['release/5.x', FALSE];
    yield 'version tag' => ['1.2.3', FALSE];
    yield 'letters' => ['main', FALSE];
    yield 'upper case X' => ['1.X', FALSE];
    yield 'no digits' => ['.x', FALSE];
    yield 'suffix' => ['1.x-dev', FALSE];
    yield 'trailing line break' => ["1.x\n", FALSE];
    yield 'empty' => ['', FALSE];
  }

  /**
   * @param list<string> $arguments
   * @param list<string> $lines
   */
  #[DataProvider('dataProviderGitOutput')]
  public function testGitOutput(array $arguments, array $lines, int $exit_code, ?string $expected): void {
    $this->mockProcOpenOutputs([implode(' ', ['git', ...$arguments]) => [$lines, $exit_code]]);

    $this->assertSame($expected, git_output($arguments));
  }

  public static function dataProviderGitOutput(): \Iterator {
    yield 'single line' => [['rev-parse', 'HEAD'], ['abc123'], 0, 'abc123'];
    yield 'several lines' => [['tag', '--points-at', 'abc123'], ['1.0.0', '2.0.0'], 0, "1.0.0\n2.0.0"];
    yield 'no output' => [['show-ref', '--verify', '--quiet', 'refs/heads/main'], [], 0, ''];
    yield 'failure' => [['rev-parse', '--verify', 'missing'], [], 1, NULL];
    yield 'failure with output' => [['merge-base', '--is-ancestor', 'a', 'b'], ['partial'], 128, NULL];
  }

  public function testGitOutputNotStarted(): void {
    $this->mockFunction('proc_open', static fn(): bool => FALSE);

    $this->assertNull(git_output(['status']));
  }

  public function testGitOutputPassesArgumentsAsTheyAre(): void {
    // Real git runs here, so the null device is the host's.
    $this->mockHost();
    $repository = self::$tmp . '/repository';
    File::mkdir($repository);
    self::gitInit($repository, ['--initial-branch=main']);
    self::gitRun($repository, ['commit', '--allow-empty', '--message', 'Commit']);
    self::gitRun($repository, ['branch', 'feature/100%!']);
    $head = self::gitRun($repository, ['rev-parse', 'HEAD']);
    chdir($repository);

    $this->assertSame($head, git_output(['rev-parse', '--verify', '--quiet', 'refs/heads/feature/100%!']), 'A ref name with "%" and "!" must reach git unchanged.');
    $this->assertSame("feature/100%!\nmain", git_output(['for-each-ref', '--format=%(refname:strip=2)', 'refs/heads/']));
    $this->assertNull(git_output(['rev-parse', '--verify', '--quiet', 'refs/heads/missing']));
  }

  #[DataProvider('dataProviderGithubAnnotation')]
  public function testGithubAnnotation(?string $github_actions, string $type, string $message, string $expected): void {
    if ($github_actions === NULL) {
      self::envUnset('GITHUB_ACTIONS');
    }
    else {
      self::envSet('GITHUB_ACTIONS', $github_actions);
    }

    $output = $this->capture(static fn() => github_annotation($type, $message));

    $this->assertSame($expected, $output);
  }

  public static function dataProviderGithubAnnotation(): \Iterator {
    yield 'error' => ['true', 'error', 'Failed.', "::error::Failed.\n"];
    yield 'notice' => ['true', 'notice', 'Skipped.', "::notice::Skipped.\n"];
    yield 'line break' => ['true', 'error', "First.\nSecond.", "::error::First.%0ASecond.\n"];
    yield 'carriage return' => ['true', 'error', "First.\r\nSecond.", "::error::First.%0D%0ASecond.\n"];
    yield 'percent sign' => ['true', 'error', '100% done.', "::error::100%25 done.\n"];
    yield 'outside GitHub Actions' => [NULL, 'error', 'Failed.', ''];
    yield 'empty flag' => ['', 'error', 'Failed.', ''];
    yield 'other value' => ['1', 'error', 'Failed.', ''];
  }

}
