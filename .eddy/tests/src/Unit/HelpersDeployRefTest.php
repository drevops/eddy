<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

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
  public function testGitOutput(array $arguments, bool $windows, string $expected_command, array $lines, int $exit_code, ?string $expected): void {
    $this->mockWindows($windows);
    $this->mockExecOutput($expected_command, $lines, $exit_code);

    $this->assertSame($expected, git_output($arguments));
  }

  public static function dataProviderGitOutput(): \Iterator {
    yield 'single line' => [['rev-parse', 'HEAD'], FALSE, "git 'rev-parse' 'HEAD' 2>/dev/null", ['abc123'], 0, 'abc123'];
    yield 'several lines' => [['tag', '--points-at', 'abc123'], FALSE, "git 'tag' '--points-at' 'abc123' 2>/dev/null", ['1.0.0', '2.0.0'], 0, "1.0.0\n2.0.0"];
    yield 'no output' => [['show-ref', '--verify', '--quiet', 'refs/heads/main'], FALSE, "git 'show-ref' '--verify' '--quiet' 'refs/heads/main' 2>/dev/null", [], 0, ''];
    yield 'argument with a quote' => [['rev-parse', "it's"], FALSE, "git 'rev-parse' 'it'\\''s' 2>/dev/null", ['abc123'], 0, 'abc123'];
    yield 'failure' => [['rev-parse', '--verify', 'missing'], FALSE, "git 'rev-parse' '--verify' 'missing' 2>/dev/null", [], 1, NULL];
    yield 'failure with output' => [['merge-base', '--is-ancestor', 'a', 'b'], FALSE, "git 'merge-base' '--is-ancestor' 'a' 'b' 2>/dev/null", ['partial'], 128, NULL];
    yield 'Windows' => [['rev-parse', 'HEAD'], TRUE, 'git "rev-parse" "HEAD" 2>NUL', ['abc123'], 0, 'abc123'];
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
