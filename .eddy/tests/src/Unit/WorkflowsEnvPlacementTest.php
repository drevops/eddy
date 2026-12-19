<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests that each workflow step lists its 'env' after its 'run' or 'with'.
 *
 * A reader of a step finds what it runs first, and the values it reads after.
 */
#[Group('p0')]
final class WorkflowsEnvPlacementTest extends UnitTestCase {

  #[DataProvider('dataProviderEnvFollowsRun')]
  public function testEnvFollowsRun(string $path): void {
    $parsed = Yaml::parse(File::read($path));
    $this->assertIsArray($parsed);

    $misplaced = [];
    $jobs = $parsed['jobs'] ?? [];

    foreach (is_array($jobs) ? $jobs : [] as $job_id => $job) {
      $steps = is_array($job) ? $job['steps'] ?? [] : [];

      foreach (is_array($steps) ? $steps : [] as $index => $step) {
        if (!is_array($step)) {
          continue;
        }

        $keys = array_keys($step);
        $env = array_search('env', $keys, TRUE);
        $name = is_string($step['name'] ?? NULL) ? $step['name'] : '#' . $index;

        foreach (['run', 'with'] as $key) {
          $position = array_search($key, $keys, TRUE);

          if ($env !== FALSE && $position !== FALSE && $env < $position) {
            $misplaced[] = sprintf('%s: "%s" (env before %s)', $job_id, $name, $key);
          }
        }
      }
    }

    $this->assertSame([], $misplaced, sprintf("%s lists 'env' before 'run' or 'with' in these steps:\n%s", basename($path), implode("\n", $misplaced)));
  }

  public static function dataProviderEnvFollowsRun(): \Iterator {
    $directory = self::rootDir() . '/.github/workflows/';
    $paths = array_merge(glob($directory . '*.yml') ?: [], glob($directory . '*.yaml') ?: []);

    foreach ($paths as $path) {
      yield basename($path) => ['path' => $path];
    }
  }

}
