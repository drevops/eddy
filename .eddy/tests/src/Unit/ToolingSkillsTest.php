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
      $this->assertFileExists($dir . '/SKILL.md', sprintf('%s holds no SKILL.md, so no agent can follow it.', basename($dir)));
    }
  }

  public function testPackageKeepsSkills(): void {
    preg_match_all('/^(\/?skills\S*)\s.*export-ignore/m', File::read(self::toolingDir() . '/.gitattributes'), $matches);

    $this->assertSame(['/skills/*/.claude-plugin', '/skills/*/evals'], $matches[1], 'The package archive must hold the skills, without their eval suites and plugin manifests.');
  }

  /**
   * The package archive leaves out the eval suites and plugin manifests.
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

    $expected = array_values(array_filter($tracked, static fn(string $path): bool => preg_match('#^skills/[^/]+/(?:evals|\.claude-plugin)/#', $path) !== 1));
    sort($expected);
    sort($actual);

    $this->assertNotSame($tracked, $expected, 'The tooling holds no eval suite for the archive to leave out.');
    $this->assertContains('skills/update-readme/SKILL.md', $actual, 'The archive holds the skills.');
    $this->assertSame($expected, $actual, 'The archive holds every tracked file of the tooling apart from the eval suites and plugin manifests of the skills.');
  }

  #[DataProvider('dataProviderSkillEvals')]
  public function testSkillEvals(string $name): void {
    $dir = self::toolingDir() . '/skills/' . $name;

    if (!is_dir($dir . '/evals')) {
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
