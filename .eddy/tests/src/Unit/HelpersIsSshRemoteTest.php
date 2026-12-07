<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use function DrevOps\Eddy\Tooling\is_ssh_remote;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[CoversFunction('DrevOps\Eddy\Tooling\is_ssh_remote')]
#[Group('p0')]
final class HelpersIsSshRemoteTest extends UnitTestCase {

  #[DataProvider('dataProviderIsSshRemote')]
  public function testIsSshRemote(string $remote, bool $windows, bool $expected): void {
    $this->mockWindows($windows);

    $this->assertSame($expected, is_ssh_remote($remote));
  }

  public static function dataProviderIsSshRemote(): \Iterator {
    yield 'scp-like with a user' => ['git@git.drupal.org:project/test.git', FALSE, TRUE];
    yield 'scp-like without a user' => ['github.com:drevops/eddy.git', FALSE, TRUE];
    yield 'scp-like with a bracketed host and port' => ['[git@example.com:2222]:project.git', FALSE, TRUE];
    yield 'scp-like without a slash' => ['git@example.com:project.git', FALSE, TRUE];
    yield 'ssh URL' => ['ssh://git@example.com/project.git', FALSE, TRUE];
    yield 'ssh URL with a port' => ['ssh://git@example.com:2222/project.git', FALSE, TRUE];
    yield 'ssh URL in upper case' => ['SSH://git@example.com/project.git', FALSE, TRUE];
    yield 'git+ssh URL' => ['git+ssh://git@example.com/project.git', FALSE, TRUE];
    yield 'ssh+git URL' => ['ssh+git://git@example.com/project.git', FALSE, TRUE];
    yield 'https URL' => ['https://github.com/drevops/eddy.git', FALSE, FALSE];
    yield 'git URL' => ['git://example.com/project.git', FALSE, FALSE];
    yield 'file URL' => ['file:///srv/git/project.git', FALSE, FALSE];
    yield 'absolute path' => ['/srv/git/project.git', FALSE, FALSE];
    yield 'relative path' => ['../project.git', FALSE, FALSE];
    yield 'path without a colon or a slash' => ['project.git', FALSE, FALSE];
    yield 'colon after the first slash' => ['./dir:name/project.git', FALSE, FALSE];
    yield 'drive path on Windows' => ['C:\\git\\project.git', TRUE, FALSE];
    yield 'drive path with a forward slash on Windows' => ['C:/git/project.git', TRUE, FALSE];
    yield 'scp-like on Windows' => ['git@git.drupal.org:project/test.git', TRUE, TRUE];
    // Git on a POSIX system reads a single-letter host the scp-like way.
    yield 'drive-like path on POSIX' => ['C:\\git\\project.git', FALSE, TRUE];
  }

}
