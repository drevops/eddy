<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;

/**
 * Tests the agent skills that the tooling package ships.
 *
 * 'SkillsTest' of the package covers the layout of each skill. These tests
 * compare the skills with the template and with the archive of the package.
 */
#[Group('p0')]
final class ToolingSkillsTest extends UnitTestCase {

  /**
   * The package archive leaves out the development files.
   *
   * GitHub builds the archive that Composer installs with 'git archive' of
   * the mirror, whose root is '.eddy/tooling'. 'git stash create' records
   * the tracked changes of the working tree, so the test covers them too.
   */
  public function testPackageArchive(): void {
    $root = self::rootDir();

    // A stash commit needs an identity, which a CI checkout has none of.
    $stash = new Process(['git', '-c', 'user.name=Tests', '-c', 'user.email=tests@example.com', 'stash', 'create'], $root);
    $stash->mustRun();
    $tree = (trim($stash->getOutput()) ?: 'HEAD') . ':.eddy/tooling';

    $files = new Process(['git', 'ls-tree', '-r', '-z', '--name-only', $tree], $root);
    $files->mustRun();
    $tracked = array_values(array_filter(explode("\0", $files->getOutput()), static fn(string $path): bool => $path !== ''));

    $archive = new Process(['git', 'archive', '--format=tar', $tree], $root);
    $archive->mustRun();
    $list = new Process(['tar', '-tf', '-'], $root);
    $list->setInput($archive->getOutput());
    $list->mustRun();
    $actual = array_values(array_filter(explode("\n", str_replace("\r", '', $list->getOutput())), static fn(string $path): bool => $path !== '' && !str_ends_with($path, '/')));

    $expected = array_values(array_filter($tracked, static fn(string $path): bool => preg_match('#^(?:skills/[^/]+/(?:evals|\.claude-plugin)/|tests/|(?:phpcs\.xml|phpstan\.neon|phpunit\.xml|rector\.php)$)#', $path) !== 1));
    sort($expected);
    sort($actual);

    $this->assertNotSame($tracked, $expected, 'The tooling holds no eval suite for the archive to leave out.');
    $this->assertNotContains('composer.lock', $tracked, 'The tooling is a library, so it must not track a lock file.');
    $this->assertContains('tests/Unit/UnitTestCase.php', $tracked, 'The tooling holds no tests for the archive to leave out.');
    $this->assertContains('skills/update-readme/SKILL.md', $actual, 'The archive holds the skills.');
    $this->assertSame($expected, $actual, 'The archive holds every tracked file of the tooling apart from its tests, their configuration, and the eval suites and plugin manifests of the skills.');
  }

  #[DataProvider('dataProviderReadmeSections')]
  public function testReadmeSections(string $path): void {
    preg_match_all('/^\| `## ([^`]+)` \|/m', File::read(self::toolingDir() . '/' . $path), $matches);

    $this->assertSame(self::readmeSections(), $matches[1], sprintf('%s names other README sections than README.dist.md, or in another order.', $path));
  }

  public static function dataProviderReadmeSections(): \Iterator {
    yield 'update-readme' => ['path' => 'skills/update-readme/SKILL.md'];
    yield 'create-drupalorg-project-page' => ['path' => 'skills/create-drupalorg-project-page/SKILL.md'];
  }

  #[DataProvider('dataProviderReadmeStub')]
  public function testReadmeStub(string $stub): void {
    $this->assertStringContainsString($stub, File::read(self::rootDir() . '/README.dist.md'), 'The README template no longer holds the stub text that the skills look for.');

    foreach (['update-readme', 'create-drupalorg-project-page'] as $skill) {
      $this->assertStringContainsString('"' . $stub . '"', File::read(self::toolingDir() . '/skills/' . $skill . '/SKILL.md'), sprintf('%s does not look for the stub text of the README template.', $skill));
    }
  }

  public static function dataProviderReadmeStub(): \Iterator {
    yield 'intro' => ['stub' => 'solves a problem for someone'];
    yield 'features' => ['stub' => 'Your first feature'];
    yield 'describe' => ['stub' => 'Describe'];
    yield 'list' => ['stub' => 'List the modules'];
    yield 'link' => ['stub' => 'Link to'];
  }

  /**
   * List the '##' sections of the README template, in order.
   *
   * @return array<int, string>
   *   The section headings.
   */
  protected static function readmeSections(): array {
    preg_match_all('/^## (.+)$/m', File::read(self::rootDir() . '/README.dist.md'), $matches);

    self::assertNotSame([], $matches[1], 'The README template holds no sections.');

    return $matches[1];
  }

}
