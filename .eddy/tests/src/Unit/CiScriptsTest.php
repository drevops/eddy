<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests the steps of the 'eddy-*' workflows that run a script in '.eddy/ci/'.
 *
 * Each script lists the variables it reads in the 'Environment:' lines of its
 * header and runs with 'set -u', so a variable that its step doesn't provide
 * stops the step. The bats tests of a script set every variable themselves,
 * so only the workflow shows a missing one.
 */
#[Group('p0')]
final class CiScriptsTest extends UnitTestCase {

  /**
   * @param list<string> $provided
   *   The variables that the step gets.
   */
  #[DataProvider('dataProviderStepProvidesScriptEnvironment')]
  public function testStepProvidesScriptEnvironment(string $script, array $provided): void {
    $path = self::rootDir() . '/.eddy/ci/' . $script;
    $this->assertFileExists($path);

    $content = File::read($path);
    $this->assertMatchesRegularExpression('/^# Environment: /m', $content, sprintf('%s must list the variables it reads in an "Environment:" header.', $script));

    $missing = [];

    foreach (self::scriptEnvironment($content) as $name) {
      // A runner sets these for every step.
      if (preg_match('/^(GITHUB|RUNNER)_/', $name) === 1) {
        continue;
      }

      // A default makes the variable optional.
      if (str_contains($content, '${' . $name . ':-')) {
        continue;
      }

      if (!in_array($name, $provided, TRUE)) {
        $missing[] = $name;
      }
    }

    $this->assertSame([], $missing, sprintf('The step that runs %s must provide %s through its env, the env of its job or workflow, or an earlier step of the job.', $script, implode(', ', $missing)));
  }

  public static function dataProviderStepProvidesScriptEnvironment(): \Iterator {
    foreach (glob(self::rootDir() . '/.github/workflows/eddy-*.yml') ?: [] as $file) {
      $workflow = Yaml::parse(File::read($file));

      if (!is_array($workflow) || !is_array($workflow['jobs'] ?? NULL)) {
        continue;
      }

      $workflow_env = is_array($workflow['env'] ?? NULL) ? array_keys($workflow['env']) : [];

      foreach ($workflow['jobs'] as $job_id => $job) {
        if (!is_array($job) || !is_array($job['steps'] ?? NULL)) {
          continue;
        }

        $job_env = is_array($job['env'] ?? NULL) ? array_keys($job['env']) : [];
        $earlier = [];

        foreach ($job['steps'] as $step) {
          if (!is_array($step)) {
            continue;
          }

          $run = is_string($step['run'] ?? NULL) ? $step['run'] : '';

          if (preg_match('#^(?:\.\./)*\.eddy/ci/([\w-]+\.sh)\b#', $run, $matches) === 1) {
            $step_env = is_array($step['env'] ?? NULL) ? array_keys($step['env']) : [];
            $name = is_string($step['name'] ?? NULL) ? $step['name'] : $matches[1];
            $provided = array_merge($workflow_env, $job_env, $step_env, $earlier);

            yield sprintf('%s %s %s', basename($file), $job_id, $name) => [$matches[1], array_values(array_unique(array_map(strval(...), $provided)))];
          }

          $earlier = array_merge($earlier, self::writtenEnvironment($run));
        }
      }
    }
  }

  /**
   * Read the variables that a script header lists.
   *
   * @param string $content
   *   The script.
   *
   * @return list<string>
   *   The variable names.
   */
  protected static function scriptEnvironment(string $content): array {
    if (preg_match('/^# Environment: (.+?)(?=^#\s*$|^# [A-Z][a-z]+:|^[^#])/ms', $content, $matches) !== 1) {
      return [];
    }

    preg_match_all('/\b[A-Z][A-Z0-9_]+\b/', str_replace("\n#", ' ', $matches[1]), $names);

    return array_values(array_unique($names[0]));
  }

  /**
   * Read the variables that a step writes to GITHUB_ENV for later steps.
   *
   * @param string $run
   *   The 'run' block of the step.
   *
   * @return list<string>
   *   The variable names.
   */
  protected static function writtenEnvironment(string $run): array {
    if (!str_contains($run, 'GITHUB_ENV')) {
      $script = preg_match('#^(?:\.\./)*\.eddy/ci/([\w-]+\.sh)\b#', $run, $matches) === 1 ? self::rootDir() . '/.eddy/ci/' . $matches[1] : NULL;

      if ($script === NULL || !File::exists($script)) {
        return [];
      }

      // A script names what it writes in an "Output: 'NAME' in GITHUB_ENV"
      // line.
      preg_match_all("/'([A-Z][A-Z0-9_]+)' in GITHUB_ENV/", File::read($script), $names);

      return $names[1];
    }

    preg_match_all('/echo "([A-Z][A-Z0-9_]+)=/', $run, $names);

    return $names[1];
  }

}
