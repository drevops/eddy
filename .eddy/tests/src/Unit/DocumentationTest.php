<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\PhpunitHelpers\Traits\ProcessTrait;
use DrevOps\Eddy\Tests\Traits\CiJobsTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that documentation stays consistent with the files it describes.
 *
 * A script added to the tooling package can lack a 'bin' entry, which leaves
 * it uninstalled. It can also lack a row in the package README and the
 * documentation site.
 *
 * The package README and the documentation site show the tooling constraint
 * in 'scripts/.eddy-tooling-version', which can be raised without them.
 *
 * A path can be copied into a PHPUnit config without being rebased onto the
 * build root.
 *
 * The guides fetch the full update skill from the URL that the tooling copy
 * of the skill fetches, and 'AGENTS.md' and the deployment guide name the
 * skills that the tooling installs, so either side can change alone.
 *
 * The update skill answers every 'install.php' prompt through a variable and
 * detects every tool it offers, so either can be added to 'install.php' alone.
 *
 * The update skill renders both releases outside the project's repository, so
 * it passes the workflow branches and the GitHub repository that
 * 'install.php' would read from git. Either render can stop passing them.
 *
 * Step 0 of the update skill lists a permission for each command the skill
 * runs, so a command can be added without its permission.
 *
 * The documentation site lists the CI jobs, the ignore-failure toggles and the
 * variables that the workflows and the tooling read. Any of them can change
 * without the page that lists it.
 *
 * The home page of the documentation site states the Drupal majors and the
 * PHP versions that CI tests, so 'install.php' can gain a major or a PHP
 * version without it.
 *
 * The documentation links to files on the main branch. The docs build does
 * not check external links, so moving a file breaks those links unnoticed.
 *
 * No such drift is reported by a linter, because each file stays individually
 * valid while the files disagree.
 */
#[Group('p0')]
final class DocumentationTest extends UnitTestCase {

  use CiJobsTrait;
  use ProcessTrait;

  /**
   * Variables that the shell or the SSH agent set, not the project.
   */
  protected const array PROCESS_VARIABLES = ['HOME', 'SSH_AGENT_PID', 'TERM', 'XDG_CONFIG_HOME'];

  public static function setUpBeforeClass(): void {
    self::envSet('SCRIPT_RUN_SKIP', '1');
    require_once self::installerPath();
    parent::setUpBeforeClass();
  }

  #[DataProvider('dataProviderToolingCommandIsDocumented')]
  public function testToolingCommandIsDocumented(string $name, string $path): void {
    $document = File::read($path);

    // The pattern is anchored to the entry column: a name mentioned in another
    // row's description is a cross-reference, not an entry of its own.
    $documented = preg_match('/^\|\s*`' . preg_quote($name, '/') . '`\s*\|/m', $document) === 1;

    $this->assertTrue($documented, sprintf('%s has no table row for `%s`.', self::relativePath($path), $name));
  }

  public static function dataProviderToolingCommandIsDocumented(): \Iterator {
    $documents = [self::toolingDir() . '/README.md', self::docsDir() . '/development/tooling.mdx'];

    foreach (self::toolingCommands() as $name => $command) {
      foreach ($documents as $path) {
        yield $name . ' in ' . self::relativePath($path) => ['name' => $command['name'], 'path' => $path];
      }
    }
  }

  #[DataProvider('dataProviderToolingCommandExists')]
  public function testToolingCommandExists(string $name): void {
    $this->assertFileExists(self::toolingDir() . '/src/' . $name, sprintf('The tooling composer.json declares the bin `%s`, which does not exist.', $name));
  }

  public static function dataProviderToolingCommandExists(): \Iterator {
    yield from self::toolingCommands();
  }

  #[DataProvider('dataProviderToolingScriptIsDeclared')]
  public function testToolingScriptIsDeclared(string $name): void {
    $names = array_column(iterator_to_array(self::toolingCommands()), 'name');

    $this->assertContains($name, $names, sprintf('The tooling composer.json does not declare `src/%s` as a bin, so Composer does not install it.', $name));
  }

  public static function dataProviderToolingScriptIsDeclared(): \Iterator {
    $paths = glob(self::toolingDir() . '/src/*') ?: [];

    self::assertNotSame([], $paths, 'No scripts found in the tooling package.');

    foreach ($paths as $path) {
      $name = basename($path);

      if ($name === 'helpers.php') {
        continue;
      }

      yield $name => ['name' => $name];
    }
  }

  #[DataProvider('dataProviderPhpunitCorePathsUseDocrootPrefix')]
  public function testPhpunitCorePathsUseDocrootPrefix(string $path): void {
    $content = File::read($path);

    // These configs are run from the build root, not the Drupal root, so the
    // docroot prefix in `bootstrap` applies to every other core-relative path.
    // Paths inside comments are included.
    preg_match('/bootstrap="([^"]+)"/', $content, $bootstrap);
    $bootstrap_path = $bootstrap[1] ?? '';

    $this->assertNotSame('', $bootstrap_path, sprintf('%s declares no bootstrap attribute.', basename($path)));

    $position = strpos($bootstrap_path, 'core/');
    $this->assertIsInt($position, sprintf('%s bootstraps outside core: %s', basename($path), $bootstrap_path));

    $prefix = substr($bootstrap_path, 0, $position);

    $unprefixed = [];

    foreach (explode("\n", $content) as $index => $line) {
      // Each reference is matched together with the path segments leading
      // into it, so the prefix can be compared by value. A lookbehind does
      // not work here: PCRE requires a fixed-length one, and the prefix is
      // derived.
      preg_match_all('/[A-Za-z0-9_.\/-]*\bcore\//', $line, $references);

      $offenders = array_filter($references[0], static fn(string $reference): bool => !str_starts_with($reference, $prefix));

      foreach ($offenders as $offender) {
        $unprefixed[] = sprintf('line %d: %s', $index + 1, $offender);
      }
    }

    $this->assertSame([], $unprefixed, sprintf('%s references core paths without the `%s` docroot prefix.', basename($path), $prefix));
  }

  public static function dataProviderPhpunitCorePathsUseDocrootPrefix(): \Iterator {
    $paths = glob(self::toolingDir() . '/assets/phpunit*.xml') ?: [];

    self::assertNotSame([], $paths, 'No PHPUnit configuration files found in the tooling assets.');

    foreach ($paths as $path) {
      yield basename($path) => ['path' => $path];
    }
  }

  #[DataProvider('dataProviderGuideFetchesUpdateSkill')]
  public function testGuideFetchesUpdateSkill(string $path): void {
    $url = self::updateSkillUrl();

    $this->assertStringContainsString($url, File::read($path), sprintf('The guide does not fetch the update skill from %s, as the tooling copy of the skill does.', $url));
  }

  public static function dataProviderGuideFetchesUpdateSkill(): \Iterator {
    yield 'updating guide' => ['path' => self::rootDir() . '/.eddy/docs/content/updating/README.mdx'];
    yield 'upgrade guide' => ['path' => self::upgradeGuidePath()];
  }

  public function testUpdateSkillUrlNamesFullSkill(): void {
    $prefix = 'https://raw.githubusercontent.com/drevops/eddy/main/';
    $url = self::updateSkillUrl();

    $this->assertStringStartsWith($prefix, $url, 'The tooling copy of the update skill must fetch the full skill from the main branch.');
    $this->assertFileExists(self::rootDir() . '/' . substr($url, strlen($prefix)), 'The tooling copy of the update skill fetches a file that the repository does not hold.');
  }

  #[DataProvider('dataProviderAgentsNamesToolingSkill')]
  public function testAgentsNamesToolingSkill(string $name): void {
    $this->assertStringContainsString('`.claude/skills/' . $name . '/`', File::read(self::rootDir() . '/AGENTS.md'), sprintf('AGENTS.md does not point agents at the %s skill that the tooling installs.', $name));
  }

  public static function dataProviderAgentsNamesToolingSkill(): \Iterator {
    foreach (glob(self::toolingDir() . '/skills/*/SKILL.md') ?: [] as $path) {
      $name = basename(dirname($path));

      yield $name => ['name' => $name];
    }
  }

  public function testDeploymentGuideNamesProjectPageSkill(): void {
    $guide = File::read(self::rootDir() . '/.eddy/docs/content/deployment/README.mdx');

    $this->assertFileExists(self::toolingDir() . '/skills/create-drupalorg-project-page/SKILL.md');
    $this->assertStringContainsString('`.claude/skills/create-drupalorg-project-page/`', $guide, 'The deployment guide does not name the copy of the project page skill.');
    $this->assertStringContainsString('`vendor/drevops/eddy-tooling/skills/create-drupalorg-project-page/SKILL.md`', $guide, 'The deployment guide does not name the project page skill in the package, which a project without agent files reads.');
  }

  /**
   * Read the URL that the tooling copy of the update skill fetches.
   *
   * @return string
   *   The URL of the full update skill.
   */
  protected static function updateSkillUrl(): string {
    $stub = File::read(self::toolingDir() . '/skills/update-consumer-eddy/SKILL.md');

    if (preg_match('/^\s*curl .*?(https:\/\/\S+)$/m', $stub, $matches) !== 1) {
      self::fail('The tooling copy of the update skill fetches no URL with curl.');
    }

    return $matches[1];
  }

  #[DataProvider('dataProviderUpdateSkillAnswersInstallPrompt')]
  public function testUpdateSkillAnswersInstallPrompt(string $variable): void {
    $this->assertContains($variable, self::updateSkillInstallVariables(), sprintf('The update skill runs install.php without %s, so that prompt waits for input that never comes.', $variable));
  }

  public static function dataProviderUpdateSkillAnswersInstallPrompt(): \Iterator {
    foreach (self::installPromptVariables() as $variable) {
      // The GitHub questions are children of 'github', which the update skill
      // answers 'false', so they never run in a render.
      if (str_starts_with($variable, 'INSTALL_GITHUB_')) {
        continue;
      }

      yield $variable => ['variable' => $variable];
    }
  }

  public function testUpdateSkillSkipsGithubSetup(): void {
    $this->assertStringContainsString("INSTALL_GITHUB=false \\\n", File::read(self::updateSkillPath()), "The update skill renders without INSTALL_GITHUB=false, so a render can change the project's GitHub repository.");
  }

  #[DataProvider('dataProviderUpdateSkillVariableIsInstallVariable')]
  public function testUpdateSkillVariableIsInstallVariable(string $variable): void {
    $this->assertContains($variable, self::installVariables(), sprintf('The update skill sets %s, which install.php does not read.', $variable));
  }

  public static function dataProviderUpdateSkillVariableIsInstallVariable(): \Iterator {
    foreach (self::updateSkillInstallVariables() as $variable) {
      yield $variable => ['variable' => $variable];
    }
  }

  #[DataProvider('dataProviderUpdateSkillPassesRepositoryValue')]
  public function testUpdateSkillPassesRepositoryValue(string $variable): void {
    $this->assertContains($variable, self::updateSkillInstallVariables(), sprintf('The update skill renders the new release without %s, so install.php falls back to a value that only a run inside the repository gets right.', $variable));

    preg_match('/^## Step 5:.*?(?=^## )/ms', File::read(self::updateSkillPath()), $step_matches);
    // Step 5 names the variable in other sentences too, so only the installer
    // instruction counts.
    preg_match('/^Run the installer .*$/m', $step_matches[0] ?? '', $instruction_matches);
    $instruction = $instruction_matches[0] ?? '';

    $this->assertNotSame('', $instruction, 'Step 5 of the update skill has no "Run the installer" instruction.');
    $this->assertStringContainsString('`' . $variable . '`', $instruction, sprintf('Step 5 of the update skill does not pass %s to the installer, so the 2 renders differ in its value.', $variable));
  }

  public static function dataProviderUpdateSkillPassesRepositoryValue(): \Iterator {
    // install.php reads the default of each from the git repository it runs
    // in, and the renders run outside the project's repository.
    yield 'INSTALL_BRANCHES' => ['variable' => 'INSTALL_BRANCHES'];
    yield 'INSTALL_GITHUB_REPOSITORY' => ['variable' => 'INSTALL_GITHUB_REPOSITORY'];
  }

  #[DataProvider('dataProviderToolingPhpFloorIsDocumented')]
  public function testToolingPhpFloorIsDocumented(string $path): void {
    $manifest = json_decode(File::read(self::toolingDir() . '/composer.json'), TRUE);
    $requirement = is_array($manifest) && is_array($manifest['require'] ?? NULL) ? ($manifest['require']['php'] ?? NULL) : NULL;

    $this->assertIsString($requirement);
    $this->assertMatchesRegularExpression('/^>=\d+\.\d+$/', $requirement, 'The tooling package states its PHP requirement in a form other than ">=X.Y", so the documented floor cannot be checked.');

    $phrase = 'requires PHP ' . substr($requirement, 2) . ' or newer';

    $this->assertFileContainsString($path, $phrase, sprintf('%s does not state the PHP floor of the tooling package: "%s" is missing.', basename($path), $phrase));
  }

  public static function dataProviderToolingPhpFloorIsDocumented(): \Iterator {
    yield 'upgrade guide' => ['path' => self::upgradeGuidePath()];
    yield 'tooling README' => ['path' => self::toolingDir() . '/README.md'];
    yield 'tooling page' => ['path' => self::docsDir() . '/development/tooling.mdx'];
  }

  #[DataProvider('dataProviderToolingConstraintIsDocumented')]
  public function testToolingConstraintIsDocumented(string $path): void {
    $block = "```text\n" . self::toolingConstraint() . "\n```";

    $documented = str_contains(File::read($path), $block);

    $this->assertTrue($documented, sprintf('%s does not show the tooling constraint of scripts/.eddy-tooling-version in a text block: `%s` is missing.', self::relativePath($path), self::toolingConstraint()));
  }

  public static function dataProviderToolingConstraintIsDocumented(): \Iterator {
    yield 'tooling README' => ['path' => self::toolingDir() . '/README.md'];
    yield 'tooling page' => ['path' => self::docsDir() . '/development/tooling.mdx'];
  }

  #[DataProvider('dataProviderCiJobIsDocumented')]
  public function testCiJobIsDocumented(string $label, string $php, string $drupal): void {
    $page = File::read(self::docsDir() . '/continuous-integration/README.mdx');

    $row = '/^\|\s*`' . preg_quote($label, '/') . '`\s*\|\s*`' . preg_quote($php, '/') . '`\s*\|\s*`' . preg_quote($drupal, '/') . '`\s*\|/m';
    $documented = preg_match($row, $page) === 1;

    $this->assertTrue($documented, sprintf('The CI page has no row for `%s` on PHP %s and Drupal %s.', $label, $php, $drupal));
  }

  public static function dataProviderCiJobIsDocumented(): \Iterator {
    foreach (self::ciJobs() as $job) {
      yield $job['label'] => ['label' => $job['label'], 'php' => $job['php'], 'drupal' => $job['drupal']];
    }
  }

  #[DataProvider('dataProviderRequiredJobIsDocumented')]
  public function testRequiredJobIsDocumented(string $label): void {
    $page = File::read(self::docsDir() . '/continuous-integration/branch-protection.mdx');

    $documented = str_contains($page, '`' . $label . '`');

    $this->assertTrue($documented, sprintf('The branch protection page does not list the `%s` job.', $label));
  }

  public static function dataProviderRequiredJobIsDocumented(): \Iterator {
    foreach (self::ciJobs() as $job) {
      yield $job['label'] => ['label' => $job['label']];
    }
  }

  #[DataProvider('dataProviderIgnoreFailureVariableIsDocumented')]
  public function testIgnoreFailureVariableIsDocumented(string $variable): void {
    $page = File::read(self::docsDir() . '/continuous-integration/configuration.mdx');

    $documented = preg_match('/^\|\s*`' . preg_quote($variable, '/') . '`\s*\|/m', $page) === 1;

    $this->assertTrue($documented, sprintf('The CI configuration page has no row for `%s`.', $variable));
  }

  public static function dataProviderIgnoreFailureVariableIsDocumented(): \Iterator {
    $workflow = File::read(self::rootDir() . '/.github/workflows/test.yml');

    preg_match_all('/\bvars\.(CI_\w+_IGNORE_FAILURE)\b/', $workflow, $matches);
    $variables = array_values(array_unique($matches[1]));

    self::assertNotSame([], $variables, 'test.yml has no ignore-failure toggles.');

    foreach ($variables as $variable) {
      yield $variable => ['variable' => $variable];
    }
  }

  #[DataProvider('dataProviderToolingVariableIsDocumented')]
  public function testToolingVariableIsDocumented(string $variable): void {
    $page = File::read(self::docsDir() . '/development/environment-variables.mdx');

    $documented = preg_match('/^\|\s*`' . preg_quote($variable, '/') . '`\s*\|/m', $page) === 1;

    $this->assertTrue($documented, sprintf('The environment variables page has no row for `%s`, which the tooling reads.', $variable));
  }

  public static function dataProviderToolingVariableIsDocumented(): \Iterator {
    $variables = [];

    foreach (glob(self::toolingDir() . '/src/*') ?: [] as $path) {
      preg_match_all("/\b(?:getenv|getenv_default|getenv_or_fail|resolve_env_value|resolve_env_flag|resolve_port_value)\('([A-Z][A-Z0-9_]*)'/", File::read($path), $matches);
      $variables = array_merge($variables, $matches[1]);
    }

    $variables = array_values(array_diff(array_unique($variables), self::PROCESS_VARIABLES));
    sort($variables);

    self::assertNotSame([], $variables, 'The tooling reads no environment variables.');

    foreach ($variables as $variable) {
      yield $variable => ['variable' => $variable];
    }
  }

  #[DataProvider('dataProviderNoWrapperRunExportsWebdriverSettings')]
  public function testNoWrapperRunExportsWebdriverSettings(string $path, string $block): void {
    $this->assertStringContainsString('export WEBDRIVER_HOST="$(vendor/bin/eddy-info webdriver-host)"', $block, sprintf('A run in %s exports WEBDRIVER_PORT for the tests but not WEBDRIVER_HOST.', $path));

    $passes_backend = str_contains($block, 'export WEBDRIVER_BACKEND="$(vendor/bin/eddy-info webdriver-backend)"') || preg_match('/^WEBDRIVER_BACKEND=\S+ php /m', $block) === 1;

    $this->assertTrue($passes_backend, sprintf('A run in %s exports WEBDRIVER_PORT for the tests but does not pass WEBDRIVER_BACKEND to PHPUnit.', $path));
  }

  public static function dataProviderNoWrapperRunExportsWebdriverSettings(): \Iterator {
    $sources = [
      'CONTRIBUTING.dist.md' => '/```bash\n(.*?)```/s',
      '.eddy/docs/content/testing/README.mdx' => '/none=\{`(.*?)`\}/s',
      '.eddy/docs/content/testing/functional-javascript.mdx' => '/none=\{`(.*?)`\}/s',
    ];

    foreach ($sources as $path => $pattern) {
      preg_match_all($pattern, File::read(self::rootDir() . '/' . $path), $matches);
      $blocks = array_values(array_filter($matches[1], static fn(string $block): bool => str_contains($block, 'eddy-info webdriver-port')));

      self::assertNotSame([], $blocks, sprintf('%s has no command block that exports WEBDRIVER_PORT.', $path));

      foreach ($blocks as $index => $block) {
        yield $path . ' block ' . ($index + 1) => ['path' => $path, 'block' => $block];
      }
    }
  }

  #[DataProvider('dataProviderNoWrapperRunExportsBrowserOutputDirectory')]
  public function testNoWrapperRunExportsBrowserOutputDirectory(string $block): void {
    $this->assertStringContainsString('export BROWSERTEST_OUTPUT_DIRECTORY="$PWD/.logs/browser_output"', $block, 'A run in CONTRIBUTING.dist.md sets SIMPLETEST_BASE_URL for the tests but does not export BROWSERTEST_OUTPUT_DIRECTORY, so its browser tests save no pages.');
  }

  public static function dataProviderNoWrapperRunExportsBrowserOutputDirectory(): \Iterator {
    preg_match_all('/```bash\n(.*?)```/s', File::read(self::rootDir() . '/CONTRIBUTING.dist.md'), $matches);
    $blocks = array_values(array_filter($matches[1], static fn(string $block): bool => str_contains($block, 'export SIMPLETEST_BASE_URL')));

    self::assertNotSame([], $blocks, 'CONTRIBUTING.dist.md has no command block that exports SIMPLETEST_BASE_URL.');

    foreach ($blocks as $index => $block) {
      yield 'block ' . ($index + 1) => ['block' => $block];
    }
  }

  #[DataProvider('dataProviderDirectPhpunitRunExportsSiteUrl')]
  public function testDirectPhpunitRunExportsSiteUrl(string $block): void {
    $this->assertStringContainsString('export WEBSERVER_PORT="$(vendor/bin/eddy-info webserver-port)"', $block, 'A direct PHPUnit run in CONTRIBUTING.dist.md does not read the port that start picked, so its Functional tests request the port 8000 of phpunit.xml.');
    $this->assertStringContainsString('webserver_host="$(vendor/bin/eddy-info webserver-host)"', $block, 'A direct PHPUnit run in CONTRIBUTING.dist.md does not read the host that start serves on, so its Functional tests request localhost.');
    $this->assertStringContainsString('export SIMPLETEST_BASE_URL=', $block, 'A direct PHPUnit run in CONTRIBUTING.dist.md does not export SIMPLETEST_BASE_URL, so its Functional tests request the port 8000 of phpunit.xml.');
  }

  public static function dataProviderDirectPhpunitRunExportsSiteUrl(): \Iterator {
    preg_match_all('/```bash\n(.*?)```/s', File::read(self::rootDir() . '/CONTRIBUTING.dist.md'), $matches);
    $blocks = array_values(array_filter($matches[1], static fn(string $block): bool => str_contains($block, 'vendor/bin/phpunit')));

    self::assertNotSame([], $blocks, 'CONTRIBUTING.dist.md has no command block that runs vendor/bin/phpunit.');

    foreach ($blocks as $index => $block) {
      yield 'block ' . ($index + 1) => ['block' => $block];
    }
  }

  #[DataProvider('dataProviderNoWrapperRunSiteUrl')]
  #[Group('posix')]
  public function testNoWrapperRunSiteUrl(string $path, string $block, string $host, string $expected): void {
    $lines = array_filter(explode("\n", $block), static fn(string $line): bool => preg_match('/WEBSERVER_PORT|webserver_host|SIMPLETEST_BASE_URL/', $line) === 1);

    File::dump(self::$sut . '/vendor/bin/eddy-info', implode("\n", [
      '#!/bin/sh',
      'case "$1" in',
      sprintf("  webserver-host) printf '%%s\\n' '%s' ;;", $host),
      "  webserver-port) printf '%s\\n' '8123' ;;",
      'esac',
      '',
    ]));
    chmod(self::$sut . '/vendor/bin/eddy-info', 0755);

    $this->processCwd = self::$sut;
    $this->processRun('sh', ['-c', implode("\n", $lines) . "\nprintf '%s' \"\$SIMPLETEST_BASE_URL\"\n"], [], ['WEBSERVER_HOST' => FALSE, 'WEBSERVER_PORT' => FALSE, 'SIMPLETEST_BASE_URL' => FALSE]);
    $this->assertProcessSuccessful();

    $this->assertSame($expected, $this->processGet()->getOutput(), sprintf('A run in %s exports a SIMPLETEST_BASE_URL that differs from the URL the command wrappers build for WEBSERVER_HOST=%s.', $path, $host));
  }

  public static function dataProviderNoWrapperRunSiteUrl(): \Iterator {
    $sources = [
      'CONTRIBUTING.dist.md' => '/```bash\n(.*?)```/s',
      '.eddy/docs/content/testing/README.mdx' => '/none=\{`(.*?)`\}/s',
      '.eddy/docs/content/testing/functional-javascript.mdx' => '/none=\{`(.*?)`\}/s',
    ];

    $hosts = [
      'localhost' => 'http://localhost:8123',
      '127.0.0.2' => 'http://127.0.0.2:8123',
      '0.0.0.0' => 'http://127.0.0.1:8123',
    ];

    foreach ($sources as $path => $pattern) {
      preg_match_all($pattern, File::read(self::rootDir() . '/' . $path), $matches);
      // A template literal of a docs page escapes '$' and '\'.
      $blocks = array_map(static fn(string $block): string => strtr($block, ['\\\\' => '\\', '\\$' => '$']), $matches[1]);
      $blocks = array_values(array_filter($blocks, static fn(string $block): bool => str_contains($block, 'export SIMPLETEST_BASE_URL')));

      self::assertNotSame([], $blocks, sprintf('%s has no command block that exports SIMPLETEST_BASE_URL.', $path));

      foreach ($blocks as $index => $block) {
        foreach ($hosts as $host => $expected) {
          yield sprintf('%s block %d, %s', $path, $index + 1, $host) => ['path' => $path, 'block' => $block, 'host' => $host, 'expected' => $expected];
        }
      }
    }
  }

  #[DataProvider('dataProviderUpdateSkillDetectsTool')]
  public function testUpdateSkillDetectsTool(string $tool): void {
    $skill = File::read(self::updateSkillPath());

    // The detection list follows each tool with the file that marks it, such
    // as '`phpcs` (`phpcs.xml`)'.
    $detected = str_contains($skill, '`' . $tool . '` (');

    $this->assertTrue($detected, sprintf('The update skill does not detect the %s tool, so it removes the tool from every project it updates.', $tool));
  }

  public static function dataProviderUpdateSkillDetectsTool(): \Iterator {
    $install = File::read(self::installerPath());

    preg_match('/function tool_options\(\): array \{\s*return \[(.*?)\];/s', $install, $options);
    preg_match_all("/'(\w+)' =>/", $options[1] ?? '', $tools);

    self::assertNotSame([], $tools[1], 'install.php declares no tool options.');

    foreach ($tools[1] as $tool) {
      yield $tool => ['tool' => $tool];
    }
  }

  #[DataProvider('dataProviderUpdateSkillAllowsCommand')]
  public function testUpdateSkillAllowsCommand(string $command): void {
    $allowed = FALSE;

    foreach (self::updateSkillPermissions() as $permission) {
      if (preg_match('/^Bash\((.+?)(:\*)?\)$/', $permission, $matches) !== 1) {
        continue;
      }

      // A rule ending in ':*' allows its command followed by any arguments.
      $is_prefix = isset($matches[2]);

      if ($command === $matches[1] || ($is_prefix && str_starts_with($command, $matches[1] . ' '))) {
        $allowed = TRUE;

        break;
      }
    }

    $this->assertTrue($allowed, sprintf('Step 0 of the update skill does not allow `%s`, so the command stops for approval.', $command));
  }

  public static function dataProviderUpdateSkillAllowsCommand(): \Iterator {
    foreach (self::updateSkillCommands() as $command) {
      yield $command => ['command' => $command];
    }
  }

  #[DataProvider('dataProviderDevcontainerPageIsLinked')]
  public function testDevcontainerPageIsLinked(string $path, string $link): void {
    $this->assertStringContainsString('](' . $link . ')', File::read(self::docsDir() . '/' . $path), sprintf('%s does not link to the dev container page.', $path));
  }

  public static function dataProviderDevcontainerPageIsLinked(): \Iterator {
    yield 'development section' => ['path' => 'development/README.mdx', 'link' => 'dev-container.mdx'];
    yield 'installer question' => ['path' => 'installation.mdx', 'link' => 'development/dev-container.mdx'];
  }

  /**
   * @param array<int, string> $needles
   */
  #[DataProvider('dataProviderDevcontainerPageCoversTrap')]
  public function testDevcontainerPageCoversTrap(array $needles): void {
    preg_match('/^## Traps\n(.*?)(?=^## |\z)/ms', File::read(self::docsDir() . '/development/dev-container.mdx'), $matches);
    $section = $matches[1] ?? '';

    $this->assertNotSame('', $section, 'The dev container page has no "Traps" section.');

    foreach ($needles as $needle) {
      $this->assertStringContainsString($needle, $section, sprintf('The "Traps" section of the dev container page does not name %s.', $needle));
    }
  }

  public static function dataProviderDevcontainerPageCoversTrap(): \Iterator {
    yield 'a PHP without sodium' => [['`sodium`', 'mise', '`lcobucci/jwt`']];
    yield 'flock() on a shared workspace' => [['`flock()`', 'Rector', '`build/.rector`']];
    yield 'git stat data on a shared workspace' => [['`core.checkStat`', '`minimal`']];
  }

  public function testHomePageListsDrupalMajors(): void {
    $majors = array_map(strval(...), array_keys(drupal_version_options()));

    $this->assertSame($majors, self::homePageList('DRUPAL_MAJORS'), 'The home page of the documentation site does not list the Drupal majors that install.php offers.');
  }

  public function testHomePageListsPhpVersions(): void {
    $versions = sort_php_versions(array_merge(...array_values(drupal_version_php_versions())));

    $this->assertSame($versions, self::homePageList('PHP_VERSIONS'), 'The home page of the documentation site does not list the PHP versions that the Drupal majors support.');
  }

  #[DataProvider('dataProviderRepositoryLinkResolves')]
  public function testRepositoryLinkResolves(string $path, string $target): void {
    $this->assertFileExists(self::rootDir() . '/' . $target, sprintf('%s links to `%s` on the main branch, which the repository does not have.', self::relativePath($path), $target));
  }

  public static function dataProviderRepositoryLinkResolves(): \Iterator {
    $links = [];

    foreach (self::markdownFiles() as $path) {
      preg_match_all('#https://(?:github\.com/drevops/eddy/(?:blob|tree)|raw\.githubusercontent\.com/drevops/eddy)/main/([\w./-]+)#', File::read($path), $matches);

      foreach ($matches[1] as $target) {
        // A link that ends a sentence is followed by its full stop.
        $target = rtrim($target, '.');

        $links[self::relativePath($path) . ': ' . $target] = ['path' => $path, 'target' => $target];
      }
    }

    self::assertNotSame([], $links, 'No document links to a file on the main branch.');

    yield from $links;
  }

  /**
   * List the commands the tooling package installs.
   *
   * @return \Iterator<string, array{name: string}>
   *   The command names, keyed by name.
   */
  protected static function toolingCommands(): \Iterator {
    $manifest = json_decode(File::read(self::toolingDir() . '/composer.json'), TRUE);
    $bins = is_array($manifest) && is_array($manifest['bin'] ?? NULL) ? $manifest['bin'] : [];

    self::assertNotSame([], $bins, 'The tooling composer.json declares no bins.');

    foreach ($bins as $bin) {
      self::assertIsString($bin);
      $name = basename($bin);

      yield $name => ['name' => $name];
    }
  }

  /**
   * List the variables that answer the prompts of 'install.php'.
   *
   * @return array<int, string>
   *   The variable names, such as 'INSTALL_NAME'.
   */
  protected static function installPromptVariables(): array {
    $install = File::read(self::installerPath());

    preg_match("/env_prefix: '(\w+)'/", $install, $matches);
    $prefix = $matches[1] ?? '';

    self::assertNotSame('', $prefix, 'install.php sets no prefix for its prompt variables.');

    preg_match_all("/^ +->(?:text|select|multiselect|confirm)\(\s*'(\w+)'/m", $install, $keys);

    self::assertNotSame([], $keys[1], 'install.php declares no prompts.');

    // Prompty reads the answer to each step from the variable named by the
    // prefix and the step key in upper case.
    return array_map(static fn(string $key): string => $prefix . strtoupper($key), $keys[1]);
  }

  /**
   * List the variables that 'install.php' reads.
   *
   * @return array<int, string>
   *   The variable names: those that answer the prompts, then those that
   *   'install.php' reads with 'getenv()'.
   */
  protected static function installVariables(): array {
    $install = File::read(self::installerPath());

    preg_match_all("/getenv\('(INSTALL_\w+)'\)/", $install, $matches);

    return array_values(array_unique([...self::installPromptVariables(), ...$matches[1]]));
  }

  /**
   * List the variables the update skill sets for 'install.php'.
   *
   * @return array<int, string>
   *   The variable names, in order of appearance.
   */
  protected static function updateSkillInstallVariables(): array {
    $skill = File::read(self::updateSkillPath());

    // A list item can indent the command block that holds the assignments.
    preg_match_all('/^[ \t]*(INSTALL_\w+)=/m', $skill, $matches);

    self::assertNotSame([], $matches[1], 'The update skill sets no INSTALL_ variables.');

    return array_values(array_unique($matches[1]));
  }

  /**
   * List the permissions that Step 0 of the update skill grants.
   *
   * @return array<int, string>
   *   The permission rules, such as 'Bash(git:*)'.
   */
  protected static function updateSkillPermissions(): array {
    $skill = File::read(self::updateSkillPath());

    preg_match('/^## Step 0:.*?^```json\n(.*?)^```/ms', $skill, $matches);
    $permissions = json_decode($matches[1] ?? '', TRUE);

    self::assertIsArray($permissions, 'Step 0 of the update skill lists no permissions.');

    return array_values(array_filter($permissions, is_string(...)));
  }

  /**
   * List the commands the update skill runs.
   *
   * @return array<int, string>
   *   The commands in order of appearance, each without the variables
   *   assigned in front of it.
   */
  protected static function updateSkillCommands(): array {
    $skill = File::read(self::updateSkillPath());

    preg_match_all('/^[ \t]*```bash\n(.*?)^[ \t]*```/ms', $skill, $blocks);

    $commands = [];

    foreach ($blocks[1] as $block) {
      foreach (explode("\n", str_replace("\\\n", ' ', $block)) as $line) {
        // Step 0 can't list the values a project assigns in front of a
        // command, so the check starts at the program.
        $command = (string) preg_replace("/^(?:\w+=(?:'[^']*'|\S*)\s+)+/", '', trim($line));

        if ($command !== '') {
          $commands[] = $command;
        }
      }
    }

    self::assertNotSame([], $commands, 'The update skill runs no commands.');

    return array_values(array_unique($commands));
  }

  /**
   * List the Markdown files of the repository.
   *
   * Skips dependencies, build output and the snapshot fixtures.
   *
   * @return array<int, string>
   *   The absolute paths, sorted.
   */
  protected static function markdownFiles(): array {
    $skipped = ['.git', '.idea', '.chromedriver', 'vendor', 'node_modules', '.artifacts', '.logs', '.phpunit.cache', 'build', '.docusaurus', 'fixtures'];

    $directory = new \RecursiveDirectoryIterator(self::rootDir(), \FilesystemIterator::SKIP_DOTS);
    $filter = new \RecursiveCallbackFilterIterator($directory, static fn(\SplFileInfo $current): bool => !$current->isDir() || !in_array($current->getFilename(), $skipped, TRUE));

    $paths = [];

    foreach (new \RecursiveIteratorIterator($filter) as $file) {
      if ($file instanceof \SplFileInfo && in_array($file->getExtension(), ['md', 'mdx'], TRUE)) {
        $paths[] = $file->getPathname();
      }
    }

    sort($paths);

    return $paths;
  }

  /**
   * List the items of a constant list that the documentation home page holds.
   *
   * @return array<int, string>
   *   The items, in order.
   */
  protected static function homePageList(string $name): array {
    $page = File::read(self::rootDir() . '/.eddy/docs/src/pages/index.js');

    preg_match('/^export const ' . preg_quote($name, '/') . ' = \[(.*)\];$/m', $page, $matches);
    $list = $matches[1] ?? '';

    self::assertNotSame('', $list, sprintf('The home page of the documentation site holds no %s list.', $name));

    preg_match_all("/'([^']*)'/", $list, $items);

    return $items[1];
  }

  protected static function updateSkillPath(): string {
    return self::rootDir() . '/.eddy/skills/update-consumer-eddy/SKILL.md';
  }

  protected static function upgradeGuidePath(): string {
    return self::docsDir() . '/updating/upgrading-from-4x.mdx';
  }

  protected static function docsDir(): string {
    return self::rootDir() . '/.eddy/docs/content';
  }

  protected static function relativePath(string $path): string {
    return substr($path, strlen(self::rootDir()) + 1);
  }

}
