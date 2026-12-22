<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Compares the agent skills of the tooling package with the README template.
 */
#[Group('p0')]
final class ToolingSkillsTest extends UnitTestCase {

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
