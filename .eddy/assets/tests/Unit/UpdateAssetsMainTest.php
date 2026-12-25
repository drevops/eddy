<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Assets\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

use function DrevOps\Eddy\Assets\github_stub_start;
use function DrevOps\Eddy\Assets\github_stub_stop;
use function DrevOps\Eddy\Assets\install_template;
use function DrevOps\Eddy\Assets\main;
use function DrevOps\Eddy\Assets\prepare_tooling;
use function DrevOps\Eddy\Assets\release_download;

/**
 * Tests the asset generator's main flow with its commands mocked.
 *
 * A function mock takes effect only before the generator first calls the
 * function, so every test runs in its own process.
 */
#[RunTestsInSeparateProcesses]
final class UpdateAssetsMainTest extends UnitTestCase {

  protected const string NAMESPACE = 'DrevOps\\Eddy\\Assets';

  /**
   * The steps the mocked commands performed, in call order.
   *
   * @var list<string>
   */
  protected array $steps = [];

  /**
   * The messages written to STDERR.
   *
   * @var list<string>
   */
  protected array $stderr = [];

  /**
   * The exit code and output lines of each workspace command, keyed by command.
   *
   * @var array<string, array{0: int, 1: list<string>}>
   */
  protected array $results = [];

  /**
   * The asset whose recording exits with an error, if any.
   */
  protected ?string $failingRecording = NULL;

  /**
   * Whether the export of the tooling leaves no tooling behind.
   */
  protected bool $isToolingExportFailing = FALSE;

  /**
   * Whether the export of the installer leaves no 'box.json' behind.
   */
  protected bool $isInstallerExportFailing = FALSE;

  /**
   * Whether the build of the installer exits with an error.
   */
  protected bool $isInstallerBuildFailing = FALSE;

  /**
   * Called when a recording starts, while the workspace exists.
   */
  protected ?\Closure $onRecord = NULL;

  /**
   * The global Composer home, or '' when Composer reports none.
   */
  protected string $composerHome = '';

  protected string $assetsDir;

  protected string $projectDir;

  protected string $recordingsDir;

  protected string $workspaceDir = '';

  protected function setUp(): void {
    parent::setUp();
    self::envSet('SCRIPT_RUN_SKIP', '1');
    require_once self::assetsDir() . '/update-assets.php';

    $this->assetsDir = self::$sut . '/assets';
    $this->projectDir = self::$sut . '/project';
    $this->recordingsDir = $this->projectDir . '/.artifacts/tmp/asciinema';
    File::mkdir($this->assetsDir . '/node_modules/svg-term');
    File::dump($this->projectDir . '/.eddy/tooling-version', "~1.4.0\n");
    File::dump($this->projectDir . '/.eddy/installer/build/install.php', '<?php');

    $this->composerHome = self::$sut . '/composer-home';
    File::dump($this->composerHome . '/config.json', '{"config": {"platform": {"php": "8.3.0"}}}');
    File::dump($this->composerHome . '/auth.json', '{"github-oauth": {"github.com": "token"}}');
  }

  /**
   * @param list<string> $only
   *   The asset names passed to main().
   * @param list<string> $expected_steps
   *   The steps expected, in order.
   * @param list<string> $expected_rendered
   *   The assets expected to be rendered.
   */
  #[DataProvider('dataProviderMain')]
  public function testMain(array $only, array $expected_steps, array $expected_rendered): void {
    $this->mockCommands();

    $output = $this->capture(fn() => main($only, $this->assetsDir, $this->projectDir));

    $this->assertSame(self::resolveSteps($expected_steps), $this->steps);

    foreach (['install', 'build', 'lint', 'test'] as $name) {
      $this->assertSame(in_array($name, $expected_rendered, TRUE), File::exists($this->assetsDir . '/' . $name . '.svg'), sprintf('Rendered %s.svg.', $name));
      $this->assertSame(in_array($name, $expected_rendered, TRUE), str_contains($output, 'Rendered: ' . $name . '.svg'));
    }

    $this->assertStringContainsString('Workspace: ' . $this->workspaceDir, $output);
    $this->assertStringContainsString('Done. SVG assets updated in ' . $this->assetsDir, $output);
    $this->assertDirectoryDoesNotExist($this->workspaceDir);
    $this->assertDirectoryDoesNotExist($this->recordingsDir);
    $this->assertSame([], $this->stderr);
  }

  public static function dataProviderMain(): \Iterator {
    [$start, $stop] = self::stubSteps();
    $install = [$start, 'record: install', 'render: install'];
    $build = ['{install template}', 'record: build', 'render: build'];
    $lint = ['record: lint', 'render: lint'];
    $test = ['run: ahoy browser-start', 'record: test', 'render: test'];

    yield 'every asset' => [
      [],
      ['export', 'export: tooling', ...$install, ...$build, ...$lint, ...$test, 'run: ahoy browser-stop', 'run: ahoy stop', $stop, 'remove: workspace', 'remove: recordings'],
      ['install', 'build', 'lint', 'test'],
    ];
    yield 'the first asset' => [
      ['install'],
      ['export', 'export: tooling', ...$install, $stop, 'remove: workspace', 'remove: recordings'],
      ['install'],
    ];
    yield 'a later asset records the ones before it' => [
      ['lint'],
      ['export', 'export: tooling', $start, 'record: install', '{install template}', 'record: build', ...$lint, 'run: ahoy stop', $stop, 'remove: workspace', 'remove: recordings'],
      ['lint'],
    ];
  }

  public function testMainKeepsRecordings(): void {
    self::envSet('SCRIPT_KEEP_CASTS', '1');
    $this->mockCommands();

    $output = $this->capture(fn() => main(['build'], $this->assetsDir, $this->projectDir));

    [$start, $stop] = self::stubSteps();
    $this->assertSame(self::resolveSteps(['export', 'export: tooling', $start, 'record: install', '{install template}', 'record: build', 'render: build', 'run: ahoy stop', $stop, 'remove: workspace']), $this->steps);
    $this->assertStringContainsString('Keeping recordings: ' . $this->recordingsDir, $output);

    foreach (['install.exp', 'install.cast', 'build.exp', 'build.cast', 'build.canonical.cast'] as $file) {
      $this->assertFileExists($this->recordingsDir . '/' . $file);
    }

    // Every session reads the tooling through the Composer home, and a job
    // keeps its own variables.
    foreach (['install', 'build'] as $name) {
      $script = File::read($this->recordingsDir . '/' . $name . '.exp');
      $this->assertStringContainsString('set env(COMPOSER_HOME) {' . $this->workspaceDir . '/vendor/.eddy-assets/composer}', $script);
      $this->assertStringContainsString('set env(COMPOSER_CACHE_DIR) {' . $this->composerHome . '/cache}', $script);
    }

    $this->assertStringContainsString('set env(WEBSERVER_HOST) {127.0.0.1}', File::read($this->recordingsDir . '/build.exp'));

    // A token of the host never reaches the recording, and the install job
    // sets the stub's own after clearing it.
    $install = File::read($this->recordingsDir . '/install.exp');
    $this->assertStringContainsString('unset -nocomplain env(EDDY_GITHUB_TOKEN)', File::read($this->recordingsDir . '/build.exp'));
    $this->assertLessThan(strpos($install, 'set env(EDDY_GITHUB_TOKEN) {demo}'), strpos($install, 'unset -nocomplain env(EDDY_GITHUB_TOKEN)'));
    $this->assertStringContainsString('set env(INSTALL_GITHUB_API_URL) {http://127.0.0.1:8971}', $install);
  }

  #[DataProvider('dataProviderPrepareTooling')]
  public function testPrepareTooling(bool $has_global_home): void {
    if (!$has_global_home) {
      $this->composerHome = '';
    }

    $this->mockCommands();
    $workspace_dir = self::$sut . '/workspace';
    $home_dir = $workspace_dir . '/vendor/.eddy-assets/composer';
    $tooling_dir = $workspace_dir . '/vendor/.eddy-assets/tooling';

    $env = [];
    $output = $this->capture(function () use ($workspace_dir, &$env): void {
      $env = prepare_tooling($this->projectDir, $workspace_dir);
    });

    $this->assertSame(['export: tooling'], $this->steps);
    $this->assertStringContainsString('Exporting the tooling to workspace...', $output);
    $this->assertSame($has_global_home ? ['COMPOSER_HOME' => $home_dir, 'COMPOSER_CACHE_DIR' => $this->composerHome . '/cache'] : ['COMPOSER_HOME' => $home_dir], $env);

    $repository = ['type' => 'path', 'url' => $tooling_dir, 'options' => ['symlink' => FALSE, 'versions' => ['drevops/eddy-tooling' => '1.4.0']]];
    $expected_config = $has_global_home ? ['config' => ['platform' => ['php' => '8.3.0']], 'repositories' => [$repository]] : ['repositories' => [$repository]];
    $this->assertSame($expected_config, json_decode(File::read($home_dir . '/config.json'), TRUE));

    if ($has_global_home) {
      $this->assertFileEquals($this->composerHome . '/auth.json', $home_dir . '/auth.json');
    }
    else {
      $this->assertFileDoesNotExist($home_dir . '/auth.json');
    }

    // Windows reports every file as 0777, as it has no POSIX modes.
    if (PHP_OS_FAMILY === 'Windows') {
      return;
    }

    $this->assertSame(0700, fileperms($home_dir) & 0777);

    if ($has_global_home) {
      $this->assertSame(0600, fileperms($home_dir . '/auth.json') & 0777);
    }
  }

  public static function dataProviderPrepareTooling(): \Iterator {
    yield 'global home' => [TRUE];
    yield 'no global home' => [FALSE];
  }

  public function testMainRecordsVersion(): void {
    self::envSet('SCRIPT_KEEP_CASTS', '1');
    $this->mockCommands();

    $curl = '';
    $php = '';
    $box = '';
    $this->onRecord = function () use (&$curl, &$php, &$box): void {
      $curl = File::read($this->workspaceDir . '/vendor/.eddy-assets/bin/curl');
      $php = File::read($this->workspaceDir . '/vendor/.eddy-assets/bin/php');
      $box = File::read($this->workspaceDir . '/vendor/.eddy-assets/installer/box.json');
    };

    $output = $this->capture(fn() => main(['install', '--version=5.8.0'], $this->assetsDir, $this->projectDir));

    $release_dir = $this->workspaceDir . '/vendor/.eddy-assets/release';
    $installer_dir = $this->workspaceDir . '/vendor/.eddy-assets/installer';
    $archive = $release_dir . '/eddy-5.8.0.tar.gz';
    $url = 'https://github.com/drevops/eddy/releases/download/5.8.0/eddy-5.8.0.tar.gz';

    $this->assertSame([
      'export',
      'export: tooling',
      sprintf("run: git -C '%s' archive --format=tar.gz --prefix='eddy-5.8.0/' --output='%s' HEAD", $this->projectDir, $archive),
      sprintf("run: git -C '%s' archive HEAD:.eddy/installer | tar -x -C '%s'", $this->projectDir, $installer_dir),
      sprintf("run: composer --working-dir='%s' install --no-interaction --no-dev", $installer_dir),
      sprintf("run: composer --working-dir='%s' build", $installer_dir),
      sprintf("run: cp '%s/build/install.php' '%s/install.php'", $installer_dir, $release_dir),
      'run: mkdir your_extension && ' . github_stub_start(),
      'record: install',
      'render: install',
      'run: ' . github_stub_stop(),
      'remove: workspace',
    ], $this->steps);
    $this->assertStringContainsString('Building the installer of 5.8.0...', $output);

    $this->assertSame(sprintf("#!/bin/sh\nexec cat '%s/install.php'\n", $release_dir), $curl);
    $this->assertStringStartsWith(sprintf("#!/bin/sh\nRELEASE_STUB_URL='%s' RELEASE_STUB_FILE='%s' exec ", $url, $archive), $php);
    $this->assertStringEndsWith("/release-stub.php' \"\$@\"\n", $php);
    $this->assertSame([
      'main' => 'bin/installer.php',
      'replacements' => [
        'eddy-version' => '5.8.0',
        'eddy-template-archive-url' => $url,
        'eddy-template-archive-sha256' => hash('sha256', 'archive'),
      ],
    ], json_decode($box, TRUE));
  }

  #[DataProvider('dataProviderMainVersionFails')]
  public function testMainVersionFails(bool $is_export_failing, string $expected): void {
    $this->isInstallerExportFailing = $is_export_failing;
    $this->isInstallerBuildFailing = !$is_export_failing;
    $this->mockCommands();

    try {
      $this->capture(fn() => main(['install', '--version=5.8.0'], $this->assetsDir, $this->projectDir));
      $this->fail('Expected the generator to fail.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString($expected, $exception->getMessage());
    }

    $this->assertNotContains('record: install', $this->steps);
    $this->assertDirectoryDoesNotExist($this->workspaceDir);
  }

  public static function dataProviderMainVersionFails(): \Iterator {
    yield 'exporting the installer leaves no configuration' => [TRUE, 'Failed to export the installer: box.json is missing or invalid.'];
    yield 'building the installer fails' => [FALSE, " build' failed with exit code 1.\nBox failed."];
  }

  public function testMainQuiet(): void {
    self::envSet('SCRIPT_QUIET', '1');
    $this->mockCommands();

    $output = $this->capture(fn() => main(['install'], $this->assetsDir, $this->projectDir));

    $this->assertSame('', $output);
    $this->assertFileExists($this->assetsDir . '/install.svg');
  }

  public function testMainReportsFailedCleanup(): void {
    $this->results['ahoy browser-stop'] = [1, ['No browser is running.']];
    $this->mockCommands();

    $output = $this->capture(fn() => main([], $this->assetsDir, $this->projectDir));

    $this->assertSame(["WARNING: Cleanup 'ahoy browser-stop' failed with exit code 1.\nNo browser is running.\n"], $this->stderr);
    $this->assertContains('run: ahoy stop', $this->steps, 'A failed cleanup does not stop the next one.');
    $this->assertStringContainsString('Done. SVG assets updated in ' . $this->assetsDir, $output);
    $this->assertDirectoryDoesNotExist($this->workspaceDir);
  }

  /**
   * @param array<string, array{0: int, 1: list<string>}> $results
   *   The exit code and output lines of each workspace command.
   * @param string|null $failing_recording
   *   The asset whose recording exits with an error, if any.
   * @param bool $is_tooling_export_failing
   *   Whether the export of the tooling leaves no tooling behind.
   * @param string|null $version_constraint
   *   The content of the project's tooling version file, or NULL to keep the
   *   default.
   * @param non-empty-string $expected_start
   *   The start of the exception message.
   * @param list<string> $expected_steps
   *   The steps expected, in order.
   */
  #[DataProvider('dataProviderMainFails')]
  public function testMainFails(array $results, ?string $failing_recording, bool $is_tooling_export_failing, ?string $version_constraint, string $expected_start, array $expected_steps): void {
    $this->results = $results;
    $this->failingRecording = $failing_recording;
    $this->isToolingExportFailing = $is_tooling_export_failing;

    if ($version_constraint !== NULL) {
      File::dump($this->projectDir . '/.eddy/tooling-version', $version_constraint);
    }

    $this->mockCommands();

    try {
      $this->capture(fn() => main([], $this->assetsDir, $this->projectDir));
      $this->fail('Expected the generator to fail.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringStartsWith($expected_start, $exception->getMessage());
      $this->assertStringEndsWith("\n" . 'Recordings kept in ' . $this->recordingsDir, $exception->getMessage());
    }

    $this->assertSame(self::resolveSteps($expected_steps), $this->steps);
    $this->assertDirectoryDoesNotExist($this->workspaceDir);
    $this->assertDirectoryExists($this->recordingsDir);
  }

  public static function dataProviderMainFails(): \Iterator {
    [$start, $stop] = self::stubSteps();
    $before_test = ['export', 'export: tooling', $start, 'record: install', 'render: install', '{install template}', 'record: build', 'render: build', 'record: lint', 'render: lint'];

    yield 'exporting the tooling fails' => [
      [],
      NULL,
      TRUE,
      NULL,
      'Failed to export the tooling: fatal: not a tree object',
      ['export', 'export: tooling', 'remove: workspace'],
    ];
    yield 'the tooling version is unreadable' => [
      [],
      NULL,
      FALSE,
      '*',
      "Unable to read a tooling version from '*' in .eddy/tooling-version.",
      ['export', 'export: tooling', 'remove: workspace'],
    ];
    yield 'preparing an asset fails' => [
      ['ahoy browser-start' => [1, ['Chrome is not installed.']]],
      NULL,
      FALSE,
      NULL,
      "Preparing 'test' failed:\nChrome is not installed.",
      [...$before_test, 'run: ahoy browser-start', 'run: ahoy browser-stop', 'run: ahoy stop', $stop, 'remove: workspace'],
    ];
    yield 'recording an asset fails' => [
      [],
      'build',
      FALSE,
      NULL,
      "Recording 'build' failed. The session exited with code 1. Its last output:\n\$ ahoy build",
      ['export', 'export: tooling', $start, 'record: install', 'render: install', '{install template}', 'record: build', 'run: ahoy stop', $stop, 'remove: workspace'],
    ];
  }

  /**
   * Name the steps that start and stop the GitHub API stub.
   *
   * The commands are quoted only once the test mocks the quoting, so a data
   * provider names them and 'resolveSteps()' fills them in.
   *
   * @return array{string, string}
   *   The start step and the stop step.
   */
  protected static function stubSteps(): array {
    return ['{stub start}', '{stub stop}'];
  }

  /**
   * Fill in the commands of the named steps.
   *
   * @param list<string> $steps
   *   The steps, with the names that 'stubSteps()' returns and
   *   '{install template}' for the install before the build.
   *
   * @return list<string>
   *   The steps with the commands the generator runs.
   */
  protected static function resolveSteps(array $steps): array {
    $commands = [
      '{stub start}' => 'run: mkdir your_extension && ' . release_download() . ' && ' . github_stub_start(),
      '{stub stop}' => 'run: ' . github_stub_stop(),
      '{install template}' => 'run: ' . install_template(),
    ];

    return array_map(static fn(string $step): string => $commands[$step] ?? $step, $steps);
  }

  /**
   * Mock the commands the generator runs, with real files in the test paths.
   */
  protected function mockCommands(): void {
    $this->mockFunction('sys_get_temp_dir', fn(): string => self::$tmp, self::NAMESPACE);

    $this->mockFunction('fwrite', function (mixed $stream, string $data): int {
      $this->stderr[] = $data;

      return strlen($data);
    }, self::NAMESPACE);

    $this->mockFunction('shell_exec', function (string $command): string {
      if (preg_match("/^which '([^']+)' 2>\\/dev\\/null$/", $command, $matches) === 1) {
        return '/usr/bin/' . $matches[1] . "\n";
      }

      if (preg_match("/^cd '([^']+)' && git archive HEAD \\| tar -x -C '([^']+)' 2>&1$/", $command, $matches) === 1) {
        $this->assertSame($this->projectDir, $matches[1]);
        $this->workspaceDir = $matches[2];
        $this->steps[] = 'export';
        File::dump($this->workspaceDir . '/your_extension.info.yml', 'name: Your Extension');

        return '';
      }

      if (preg_match("/^cd '([^']+)' && git archive HEAD:\\.eddy\\/tooling \\| tar -x -C '([^']+)' 2>&1$/", $command, $matches) === 1) {
        $this->assertSame($this->projectDir, $matches[1]);
        $this->steps[] = 'export: tooling';

        if ($this->isToolingExportFailing) {
          return 'fatal: not a tree object';
        }

        File::dump($matches[2] . '/composer.json', '{"name": "drevops/eddy-tooling"}');

        return '';
      }

      if ($command === 'composer config --global home 2>/dev/null') {
        return $this->composerHome === '' ? '' : $this->composerHome . "\n";
      }

      if ($command === 'composer config --global cache-dir 2>/dev/null') {
        return $this->composerHome === '' ? '' : $this->composerHome . "/cache\n";
      }

      throw new \RuntimeException('Unexpected command: ' . $command);
    }, self::NAMESPACE);

    $this->mockFunction('exec', function (string $command, ?array &$output = NULL, ?int &$result_code = NULL): string {
      $output = [];
      $result_code = 0;

      if (preg_match("/^cd '([^']+)' && (.+) 2>&1$/", $command, $matches) === 1) {
        $this->assertSame($this->workspaceDir, $matches[1]);
        $this->steps[] = 'run: ' . $matches[2];
        [$result_code, $output] = $this->results[$matches[2]] ?? [0, []];

        if (preg_match("/ --output='([^']+)' HEAD$/", $matches[2], $paths) === 1) {
          File::dump($paths[1], 'archive');
        }
        elseif (!$this->isInstallerExportFailing && preg_match("/ HEAD:\\.eddy\\/installer \\| tar -x -C '([^']+)'$/", $matches[2], $paths) === 1) {
          File::dump($paths[1] . '/box.json', '{"main": "bin/installer.php", "replacements": {"eddy-version": "development"}}');
        }
        elseif ($this->isInstallerBuildFailing && str_ends_with($matches[2], ' build')) {
          [$result_code, $output] = [1, ['Box failed.']];
        }
      }
      elseif (preg_match("/^asciinema rec .* --command='([^']+)' .* '([^']+)' 2>&1$/", $command, $matches) === 1) {
        $name = basename($matches[1], '.exp');
        $this->assertFileExists($matches[1]);
        $this->steps[] = 'record: ' . $name;

        if ($this->onRecord instanceof \Closure) {
          ($this->onRecord)();
        }

        File::dump($matches[2], self::cast(self::typedCommand($matches[1])));
        $result_code = $name === $this->failingRecording ? 1 : 0;
      }
      elseif (preg_match("/^node '[^']+' '([^']+)' '([^']+)' --line-height 1\\.1 2>&1$/", $command, $matches) === 1) {
        $this->assertFileExists($matches[1]);
        $this->steps[] = 'render: ' . basename($matches[2], '.svg');
        File::dump($matches[2], '<svg/>');
      }
      elseif (preg_match("/^rm -rf '([^']+)' 2>&1$/", $command, $matches) === 1) {
        $this->steps[] = 'remove: ' . match ($matches[1]) {
          $this->workspaceDir => 'workspace',
          $this->recordingsDir => 'recordings',
          default => throw new \RuntimeException('Unexpected directory removed: ' . $matches[1]),
        };
        File::rmdir($matches[1]);
      }
      elseif (!str_starts_with($command, 'chmod -R u+w ')) {
        throw new \RuntimeException('Unexpected command: ' . $command);
      }

      return (string) end($output);
    }, self::NAMESPACE);
  }

  /**
   * Read the command that an expect script types at the prompt.
   */
  protected static function typedCommand(string $expect_script): string {
    if (preg_match('/^type_text \{(.+)\}$/m', File::read($expect_script), $matches) !== 1) {
      throw new \RuntimeException('The expect script types no command: ' . $expect_script);
    }

    return $matches[1];
  }

  /**
   * Build a recording that opens with the prompt and the typed command.
   */
  protected static function cast(string $command): string {
    $events = [[0.5, 'o', '$ '], [0.1, 'o', $command], [0.1, 'o', "\r\n"], [0.1, 'o', "Done.\r\n"], [0.1, 'o', '$ ']];
    $lines = [json_encode(['version' => 3, 'term' => ['cols' => 80, 'rows' => 24]], JSON_THROW_ON_ERROR)];

    foreach ($events as $event) {
      $lines[] = json_encode($event, JSON_THROW_ON_ERROR);
    }

    return implode("\n", $lines) . "\n";
  }

}
