<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the agent skills that the tooling package ships.
 *
 * 'scripts/eddy-tooling' copies a directory into '.claude/skills/' only when
 * it holds a 'SKILL.md', and agents find a skill by the 'name' in it.
 */
#[Group('p0')]
final class ToolingSkillsTest extends UnitTestCase {

  /**
   * The ids of the sections of the Drupal.org project page template, in order.
   */
  protected const array TEMPLATE_IDS = [
    'module-project--features',
    'module-project--post-installation',
    'module-project--additional-requirements',
    'module-project--recommended-libraries',
    'module-project--similar-projects',
    'module-project--support',
    'module-project--community-documentation',
  ];

  #[DataProvider('dataProviderSkill')]
  public function testSkill(string $name): void {
    $skill = File::read(self::toolingDir() . '/skills/' . $name . '/SKILL.md');

    $this->assertMatchesRegularExpression('/\A---\n(?:.*\n)*?---\n/', $skill, 'The skill has no frontmatter.');
    $this->assertStringContainsString("\nname: " . $name . "\n", $skill, 'The name of the skill differs from its directory.');
    $this->assertMatchesRegularExpression('/\ndescription: \S.*\n/', $skill, 'The skill has no description.');
  }

  public static function dataProviderSkill(): \Iterator {
    $paths = glob(self::toolingDir() . '/skills/*/SKILL.md') ?: [];

    self::assertNotSame([], $paths, 'The tooling ships no skill.');

    foreach ($paths as $path) {
      $name = basename(dirname($path));

      yield $name => ['name' => $name];
    }
  }

  public function testEveryDirectoryIsSkill(): void {
    foreach (glob(self::toolingDir() . '/skills/*', GLOB_ONLYDIR) ?: [] as $dir) {
      $this->assertFileExists($dir . '/SKILL.md', sprintf('%s holds no SKILL.md, so the tooling never copies it.', basename($dir)));
    }
  }

  public function testPackageKeepsSkills(): void {
    $gitattributes = self::toolingDir() . '/.gitattributes';

    if (!is_file($gitattributes)) {
      $this->assertFileDoesNotExist($gitattributes);

      return;
    }

    $this->assertDoesNotMatchRegularExpression('/^\/?skills\S*\s.*export-ignore/m', File::read($gitattributes), 'The package archive must hold the skills.');
  }

  public function testProjectPageTemplate(): void {
    $template = File::read(self::toolingDir() . '/skills/create-drupalorg-project-page/references/template-project.html');

    preg_match_all('/<h3 id="([^"]+)">/', $template, $matches);

    $this->assertSame(self::TEMPLATE_IDS, $matches[1], 'The template holds the sections of the Drupal.org project page template, in its order.');
    $this->assertStringContainsString('What solution does this module provide?', $template, 'The template holds the question of the intro.');
  }

  #[DataProvider('dataProviderProjectPageSkillNamesSection')]
  public function testProjectPageSkillNamesSection(string $heading): void {
    $this->assertStringContainsString('**' . $heading . '**', File::read(self::toolingDir() . '/skills/create-drupalorg-project-page/SKILL.md'), sprintf('The skill says nothing about the "%s" section of the template.', $heading));
  }

  public static function dataProviderProjectPageSkillNamesSection(): \Iterator {
    $template = File::read(self::toolingDir() . '/skills/create-drupalorg-project-page/references/template-project.html');

    preg_match_all('/<h3 id="[^"]+">([^<]+)<\/h3>/', $template, $matches);

    foreach ($matches[1] as $heading) {
      yield $heading => ['heading' => $heading];
    }
  }

  public function testProjectPageSkillReadsTemplate(): void {
    $this->assertStringContainsString('`references/template-project.html`', File::read(self::toolingDir() . '/skills/create-drupalorg-project-page/SKILL.md'));
  }

}
