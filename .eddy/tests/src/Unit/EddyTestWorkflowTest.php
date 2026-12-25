<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests the concurrency, the caches and the installer build of the CI jobs.
 */
#[Group('p0')]
final class EddyTestWorkflowTest extends UnitTestCase {

  public function testConcurrency(): void {
    $this->assertSame([
      'group' => 'eddy-test-${{ github.event.pull_request.number || github.run_id }}',
      'cancel-in-progress' => "\${{ github.event_name == 'pull_request' }}",
    ], self::workflow()['concurrency'] ?? NULL, 'Runs of a pull request must share a group, and each run on main must have its own, since a shared group cancels waiting runs.');
  }

  /**
   * Every group with a test that runs the built installer must build it.
   */
  public function testInstallerIsBuiltForItsGroups(): void {
    $expected = [];

    foreach (['Unit', 'Functional'] as $directory) {
      foreach (glob(__DIR__ . '/../' . $directory . '/*Test.php') ?: [] as $file) {
        $content = File::read($file);

        if (preg_match('/^  use Installer(Help)?Trait;$/m', $content) !== 1) {
          continue;
        }

        preg_match_all("/#\\[Group\\('(p\\d)'\\)\\]/", $content, $matches);
        $expected = array_merge($expected, $matches[1]);
      }
    }

    $expected = array_values(array_unique($expected));
    sort($expected);

    $condition = self::step('eddy-test-tooling', 'Build installer')['if'] ?? NULL;
    $this->assertIsString($condition);
    preg_match_all("/matrix\\.group == '(p\\d)'/", $condition, $matches);
    $actual = $matches[1];
    sort($actual);

    $this->assertSame($expected, $actual, 'The step must build the installer for exactly the groups whose tests run it.');
  }

  /**
   * A job that restores another key or path than the saved one always misses.
   */
  #[DataProvider('dataProviderComposerCacheIsShared')]
  public function testComposerCacheIsShared(string $file, string $job, string $install): void {
    $saved = self::step('eddy-test-tooling', 'Restore Composer cache')['with'] ?? NULL;
    $this->assertIsArray($saved);
    $this->assertSame('${{ runner.temp }}/composer-cache/files', $saved['path'] ?? NULL, 'Composer keeps the archives in the "files" directory of its cache.');

    $restore = self::step($job, 'Restore Composer cache', $file);
    $this->assertSame($saved, $restore['with'] ?? NULL, sprintf('The %s job must restore the cache that the tooling job saves.', $job));

    $run = self::step($job, 'Prepare Composer cache', $file)['run'] ?? NULL;
    $this->assertIsString($run);
    $this->assertStringContainsString('"COMPOSER_CACHE_DIR=${RUNNER_TEMP}/composer-cache"', $run);

    $names = array_column(self::steps($job, $file), 'name');
    $this->assertContains($install, $names);
    $this->assertLessThan(array_search($install, $names, TRUE), array_search('Restore Composer cache', $names, TRUE), sprintf('The %s job must restore the cache before "%s" runs Composer.', $job, $install));
  }

  public static function dataProviderComposerCacheIsShared(): \Iterator {
    yield 'tooling, before the tests install' => ['eddy-test.yml', 'eddy-test-tooling', 'Install PHP test dependencies'];
    yield 'tooling, before the browser starts' => ['eddy-test.yml', 'eddy-test-tooling', 'Start chromedriver (chromedriver backend)'];
    yield 'installer' => ['eddy-test.yml', 'eddy-test-installer', 'Install dependencies'];
    yield 'dev container project' => ['eddy-publish-devcontainer.yml', 'eddy-publish-devcontainer-build-image', 'Install the test dependencies'];
  }

  public function testComposerCacheIsSavedOncePerSystem(): void {
    $save = self::step('eddy-test-tooling', 'Save Composer cache');

    $this->assertSame("matrix.group == 'p7' && matrix.backend == 'chromedriver' && steps.composer-cache-restore.outputs.cache-hit != 'true'", $save['if'] ?? NULL, 'Only 1 leg of each system may save, since every saved cache counts toward the quota of the repository.');
    $this->assertSame([
      'path' => '${{ runner.temp }}/composer-cache/files',
      'key' => '${{ steps.composer-cache-restore.outputs.cache-primary-key }}',
    ], $save['with'] ?? NULL);
  }

  public function testReleaseRunRestoresNoComposerCache(): void {
    $step = self::step('eddy-publish-devcontainer-build-image', 'Restore Composer cache', 'eddy-publish-devcontainer.yml');

    $this->assertSame("matrix.project && inputs.version == ''", $step['if'] ?? NULL, 'A release run must test its images without a cache that other jobs can write.');
  }

  /**
   * @return array<mixed>
   *   The step.
   */
  protected static function step(string $job, string $name, string $file = 'eddy-test.yml'): array {
    foreach (self::steps($job, $file) as $step) {
      if (($step['name'] ?? NULL) === $name) {
        return $step;
      }
    }

    self::fail(sprintf('The %s job has no "%s" step.', $job, $name));
  }

  /**
   * @return array<int, array<mixed>>
   *   The steps, in order.
   */
  protected static function steps(string $job, string $file): array {
    $jobs = self::workflow($file)['jobs'] ?? NULL;
    $steps = is_array($jobs) && is_array($jobs[$job] ?? NULL) ? $jobs[$job]['steps'] ?? NULL : NULL;

    return array_values(array_filter(is_array($steps) ? $steps : [], is_array(...)));
  }

  /**
   * @return array<mixed>
   *   The workflow.
   */
  protected static function workflow(string $file = 'eddy-test.yml'): array {
    $workflow = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/' . $file));
    self::assertIsArray($workflow);

    return $workflow;
  }

}
