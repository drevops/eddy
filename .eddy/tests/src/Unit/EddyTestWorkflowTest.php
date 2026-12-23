<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests how the 'eddy-test.yml' workflow divides and cancels its work.
 *
 * A test class that a split leaves out, or a cancelled run on 'main', leaves
 * no failed check behind.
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
   * A suite that runs in 2 processes must run the split class in exactly 1.
   */
  #[DataProvider('dataProviderSplitCoversSuite')]
  public function testSplitCoversSuite(string $job, string $step, string $suite, string $class_file): void {
    $this->assertFileExists(self::rootDir() . '/' . $class_file, 'The class that the step splits off must exist.');
    $class = basename($class_file, '.php');

    $run = self::step($job, $step)['run'] ?? NULL;
    $this->assertIsString($run);

    preg_match_all('/"([^"]*--working-dir=' . preg_quote($suite, '/') . ' [^"]*)"/', $run, $matches);
    $this->assertCount(2, $matches[1], 'The step must run the suite in 2 processes.');

    $filters = [];
    $selections = [];

    foreach ($matches[1] as $command) {
      preg_match_all('/--(?:exclude-)?filter=\S+/', $command, $options);
      $filters[] = implode(' ', $options[0]);
      preg_match_all('/--(?:group|testsuite|exclude-group)=[^\s"]+/', $command, $options);
      $selections[] = $options[0];
    }

    $this->assertSame(['--filter=' . $class, '--exclude-filter=' . $class], $filters, 'The processes must divide the suite by the same class.');
    $this->assertSame($selections[0], $selections[1], 'The processes must select the same tests before the split.');
  }

  public static function dataProviderSplitCoversSuite(): \Iterator {
    yield 'scaffold unit tests' => [
      'job' => 'eddy-test-tooling',
      'step' => 'Run tooling and PHP tests with coverage',
      'suite' => '.eddy/tests',
      'class_file' => '.eddy/tests/src/Unit/DeployWorkflowBranchTest.php',
    ];

    yield 'installer unit tests' => [
      'job' => 'eddy-test-installer',
      'step' => 'Run unit tests with coverage',
      'suite' => '.eddy/installer',
      'class_file' => '.eddy/installer/tests/Unit/InstallProcessTest.php',
    ];
  }

  /**
   * Every group with a test that runs the built installer must build it.
   */
  public function testInstallerIsBuiltForItsGroups(): void {
    $expected = [];

    foreach (['Unit', 'Functional'] as $directory) {
      foreach (glob(dirname(__DIR__) . '/' . $directory . '/*Test.php') ?: [] as $file) {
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
   * @return array<mixed>
   *   The step.
   */
  protected static function step(string $job, string $name): array {
    $jobs = self::workflow()['jobs'] ?? NULL;
    $steps = is_array($jobs) && is_array($jobs[$job] ?? NULL) ? $jobs[$job]['steps'] ?? NULL : NULL;

    foreach (is_array($steps) ? $steps : [] as $step) {
      if (is_array($step) && ($step['name'] ?? NULL) === $name) {
        return $step;
      }
    }

    self::fail(sprintf('The %s job has no "%s" step.', $job, $name));
  }

  /**
   * @return array<mixed>
   *   The workflow.
   */
  protected static function workflow(): array {
    $workflow = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/eddy-test.yml'));
    self::assertIsArray($workflow);

    return $workflow;
  }

}
