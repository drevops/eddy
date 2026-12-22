<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tooling\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests the layout of the agent skills that the package ships.
 *
 * Agents find a skill by the 'name' in its 'SKILL.md'.
 */
final class SkillsTest extends UnitTestCase {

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

    preg_match('/\A---(\n(?:.*\n)*?)---\n/', $skill, $matches);
    $frontmatter = $matches[1] ?? '';

    $this->assertNotSame('', $frontmatter, 'The skill has no frontmatter.');
    $this->assertStringContainsString("\nname: " . $name . "\n", $frontmatter, 'The name of the skill differs from its directory.');
    $this->assertMatchesRegularExpression('/\ndescription: \S.*\n/', $frontmatter, 'The skill has no description.');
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
      $this->assertFileExists($dir . '/SKILL.md', sprintf('%s holds no SKILL.md, so no agent can follow it.', basename($dir)));
    }
  }

  public function testPackageKeepsSkills(): void {
    preg_match_all('/^(\/?skills\S*)\s.*export-ignore/m', File::read(self::toolingDir() . '/.gitattributes'), $matches);

    $this->assertSame(['/skills/*/.claude-plugin', '/skills/*/evals'], $matches[1], 'The package archive must hold the skills, without their eval suites and plugin manifests.');
  }

  #[DataProvider('dataProviderSkillEvals')]
  public function testSkillEvals(string $name): void {
    $dir = self::toolingDir() . '/skills/' . $name;

    if (!File::exists($dir . '/evals')) {
      $this->assertDirectoryDoesNotExist($dir . '/.claude-plugin', 'A plugin manifest without an eval suite has nothing to run.');

      return;
    }

    $manifest = json_decode(File::read($dir . '/.claude-plugin/plugin.json'), TRUE);

    $this->assertIsArray($manifest, 'The plugin manifest is not valid JSON.');
    $this->assertSame($name, $manifest['name'] ?? NULL, 'The plugin manifest names another skill.');
    $prompts = glob($dir . '/evals/*/prompt.md') ?: [];
    $this->assertNotSame([], $prompts, 'The eval suite holds no case.');

    $smoke = array_filter($prompts, static fn(string $path): bool => (bool) preg_match('/^tags: \[[^\]\n]*\bsmoke\b/m', File::read($path)));
    $this->assertNotSame([], $smoke, 'The eval suite tags no case as "smoke", which "--tag smoke" runs.');
  }

  public static function dataProviderSkillEvals(): \Iterator {
    return self::dataProviderSkill();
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
