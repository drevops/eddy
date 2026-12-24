<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Assets\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

use function DrevOps\Eddy\Assets\Claude\check_dependencies;
use function DrevOps\Eddy\Assets\Claude\fetch_releases;
use function DrevOps\Eddy\Assets\Claude\main;
use function DrevOps\Eddy\Assets\Claude\run_commands;

/**
 * Tests the Claude Code recorder's main flow with its commands mocked.
 *
 * A function mock takes effect only before the recorder first calls the
 * function, so every test runs in its own process.
 */
#[RunTestsInSeparateProcesses]
final class RecordClaudeMainTest extends UnitTestCase {

  protected const string NAMESPACE = 'DrevOps\\Eddy\\Assets\\Claude';

  protected const string ASSETS_NAMESPACE = 'DrevOps\\Eddy\\Assets';

  /**
   * The steps the mocked commands performed, in call order.
   *
   * @var list<string>
   */
  protected array $steps = [];

  /**
   * The subject of the last commit that the recorded update leaves.
   */
  protected string $lastCommit = 'Updated scaffold to 5.5.0.';

  /**
   * Whether the recorded install leaves an installed extension.
   */
  protected bool $isInstalled = TRUE;

  protected string $assetsDir;

  protected string $projectDir;

  protected string $castsDir;

  protected function setUp(): void {
    parent::setUp();
    self::envSet('SCRIPT_RUN_SKIP', '1');
    require_once self::assetsDir() . '/record-claude.php';

    $this->assetsDir = self::$sut . '/eddy/.eddy/assets';
    $this->projectDir = self::$sut . '/eddy';
    $this->castsDir = $this->projectDir . '/.artifacts/tmp/eddy-claude-casts';
    File::mkdir($this->assetsDir . '/node_modules/svg-term');

    $home = self::$sut . '/home';
    File::dump($home . '/.claude.json', '{"oauthAccount": {"emailAddress": "me@example.org"}}');
    self::envSet('HOME', $home);
  }

  public function testMainRecords(): void {
    self::envSet('INSTALL_BRANCHES', 'trunk');
    $this->mockCommands();

    $output = $this->capture(fn() => main(['--from=5.4.1'], $this->assetsDir, $this->projectDir));

    $this->assertSame([
      "install run: mkdir 'your_extension'",
      'install record: install',
      'install project: ahoy stop',
      'install project: ahoy browser-stop',
      'install remove: workspace',
      'condense: install',
      'render: claude-install',
      ...array_map(static fn(string $command): string => 'update run: ' . $command, self::projectCommands($this->assetsDir)),
      'update record: update',
      'update project: git log -1 --format=%s',
      'update project: ahoy stop',
      'update project: ahoy browser-stop',
      'update remove: workspace',
      'condense: update',
      'render: claude-update',
    ], $this->steps);

    $this->assertStringContainsString('Starting release: 5.4.1', $output);
    $this->assertStringContainsString('Rendered: claude-install.svg', $output);
    $this->assertStringContainsString('Rendered: claude-update.svg', $output);
    $this->assertStringContainsString('Done. SVG assets updated in ' . $this->assetsDir, $output);

    foreach (['install', 'update'] as $name) {
      $workspace = $this->workspaceDir($name);
      $this->assertDirectoryDoesNotExist($workspace);
      $this->assertFileExists($this->castsDir . '/' . $name . '.cast');
      $this->assertFileExists($this->assetsDir . '/claude-' . $name . '.svg');
      $this->assertStringNotContainsString($workspace . '/your_extension', $output);

      $home = self::$sut . '/home';
      $parent = dirname($workspace);
      $this->assertSame([
        'text' => [
          $workspace => '/home/user',
          preg_replace('/[^A-Za-z0-9]/', '-', $parent) . '-' => '-home-user-',
          (string) preg_replace('/[^A-Za-z0-9]/', '-', $home) => '-home-user',
          $home => '/home/user',
          'me@example.org' => 'you@example.com',
        ],
        'patterns' => ['[~/]\S*/' . preg_quote(basename($workspace)) => '~', preg_quote($parent) . '/\S*…' => '/home/user/…'],
      ], $this->replacements($name));
    }

    $this->assertFalse(getenv('INSTALL_BRANCHES'), 'An inherited installer answer never reaches the installer.');
  }

  public function testMainRecordsTheUpdateFromTheReleaseBeforeTheLatest(): void {
    $this->mockCommands();
    $this->mockFunction('file_get_contents', static fn(string $filename, bool $use_include_path = FALSE, mixed $context = NULL): string|false => $filename === 'https://api.github.com/repos/drevops/eddy/releases' ? '[{"tag_name": "5.5.0"}, {"tag_name": "5.4.1"}]' : \file_get_contents($filename), self::NAMESPACE);

    $output = $this->capture(fn() => main(['update'], $this->assetsDir, $this->projectDir));

    $this->assertStringContainsString('Starting release: 5.4.1', $output);
    $this->assertContains('update run: ' . self::projectCommands($this->assetsDir)[1], $this->steps);
    $this->assertNotContains('render: claude-install', $this->steps, 'A named job runs alone.');
  }

  public function testMainFetchesTheReleasesBeforeTheTokenIsCleared(): void {
    self::envSet('GITHUB_TOKEN', 'ghp_demo');
    $this->mockCommands();
    $tokens = [];
    $this->mockFunction('file_get_contents', static function (string $filename, bool $use_include_path = FALSE, mixed $context = NULL) use (&$tokens): string|false {
      if ($filename !== 'https://api.github.com/repos/drevops/eddy/releases') {
        return \file_get_contents($filename);
      }

      $tokens[] = getenv('GITHUB_TOKEN');

      return '[{"tag_name": "5.5.0"}, {"tag_name": "5.4.1"}]';
    }, self::NAMESPACE);

    $this->capture(fn() => main([], $this->assetsDir, $this->projectDir));

    $this->assertContains('render: claude-install', $this->steps);
    $this->assertContains('render: claude-update', $this->steps);
    $this->assertSame(['ghp_demo'], $tokens);
    $this->assertFalse(getenv('GITHUB_TOKEN'), 'The sessions run without the token.');
  }

  /**
   * @param list<string> $expected_last_steps
   *   The last steps expected.
   */
  #[DataProvider('dataProviderMainFailsWhenTheSessionFallsShort')]
  public function testMainFailsWhenTheSessionFallsShort(string $job, bool $is_installed, string $last_commit, string $expected_message, array $expected_last_steps): void {
    $this->isInstalled = $is_installed;
    $this->lastCommit = $last_commit;
    File::dump($this->castsDir . '/' . $job . '.replacements.json', '{"text": {"earlier@example.org": "you@example.com"}}');
    $this->mockCommands();

    try {
      $this->capture(fn() => main([$job, '--from=5.4.1'], $this->assetsDir, $this->projectDir));
      $this->fail('Expected the recorder to fail.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame(str_replace('{project}', $this->workspaceDir($job) . '/your_extension', $expected_message), $exception->getMessage());
    }

    $this->assertSame($expected_last_steps, array_slice($this->steps, -count($expected_last_steps)));
    $this->assertDirectoryExists($this->workspaceDir($job), 'A failed recording keeps its workspace.');
    $this->assertFileDoesNotExist($this->castsDir . '/' . $job . '.replacements.json', 'A failed recording leaves no replacements to render it with.');
  }

  public static function dataProviderMainFailsWhenTheSessionFallsShort(): \Iterator {
    yield 'install without an extension' => [
      'install',
      FALSE,
      'Updated scaffold to 5.5.0.',
      'The session did not install the extension: {project}/your_extension.info.yml is missing.',
      ['install record: install', 'install project: ahoy stop', 'install project: ahoy browser-stop'],
    ];
    yield 'update without the update commit' => [
      'update',
      TRUE,
      'Initial commit.',
      "The session did not commit the update. The last commit is 'Initial commit.'.",
      ['update record: update', 'update project: git log -1 --format=%s', 'update project: ahoy stop', 'update project: ahoy browser-stop'],
    ];
  }

  public function testMainRenders(): void {
    File::dump($this->castsDir . '/install.cast', '{"version": 3}');
    File::dump($this->castsDir . '/install.replacements.json', '{"text": {"recorded@example.org": "you@example.com"}}');
    $this->mockCommands();

    $output = $this->capture(fn() => main(['install', '--render'], $this->assetsDir, $this->projectDir));

    $this->assertSame(['condense: install', 'render: claude-install'], $this->steps);
    $this->assertStringNotContainsString('Recording', $output);
    $this->assertFileExists($this->assetsDir . '/claude-install.svg');
    $this->assertSame(['text' => ['recorded@example.org' => 'you@example.com']], $this->replacements('install'), 'A render keeps the replacements of the recording.');
  }

  /**
   * @param list<string> $files
   *   The files the casts directory holds.
   * @param non-empty-string $missing
   *   The file the render reports as missing.
   */
  #[DataProvider('dataProviderMainRendersNothingWithoutRecording')]
  public function testMainRendersNothingWithoutRecording(array $files, string $missing): void {
    foreach ($files as $file) {
      File::dump($this->castsDir . '/' . $file, '{}');
    }

    $this->mockCommands();

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('No recording to render: ' . $this->castsDir . '/' . $missing);

    $this->capture(fn() => main(['update', '--render'], $this->assetsDir, $this->projectDir));
  }

  public static function dataProviderMainRendersNothingWithoutRecording(): \Iterator {
    yield 'no recording' => [[], 'update.cast'];
    yield 'no replacements' => [['update.cast'], 'update.replacements.json'];
  }

  public function testMainRefusesConcurrentRun(): void {
    File::mkdir($this->castsDir);
    $lock = fopen($this->castsDir . '/.lock', 'c');
    $this->assertNotFalse($lock);
    $this->assertTrue(flock($lock, LOCK_EX));
    $this->mockCommands();

    try {
      $this->capture(fn() => main(['--from=5.4.1'], $this->assetsDir, $this->projectDir));
      $this->fail('Expected the recorder to refuse a second run.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('Another run of the recorder holds ' . $this->castsDir . '/.lock', $exception->getMessage());
    }
    finally {
      flock($lock, LOCK_UN);
      fclose($lock);
    }

    $this->assertSame([], $this->steps);
  }

  public function testMainFailsToCondense(): void {
    File::dump($this->castsDir . '/update.cast', '{"version": 3}');
    File::dump($this->castsDir . '/update.replacements.json', '{}');
    $this->mockCommands(condense_output: ['SyntaxError: Unexpected token']);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Failed to condense the recording: ' . $this->castsDir . '/update.cast' . "\n" . 'SyntaxError: Unexpected token');

    $this->capture(fn() => main(['update', '--render'], $this->assetsDir, $this->projectDir));
  }

  /**
   * @param list<string> $installed
   *   The commands that are installed.
   */
  #[DataProvider('dataProviderCheckDependencies')]
  public function testCheckDependencies(array $installed, ?string $expected_message): void {
    $this->mockFunction('shell_exec', static function (string $command) use ($installed): ?string {
      $name = preg_match("/^command -v '([^']+)' 2>\\/dev\\/null$/", $command, $matches) === 1 ? $matches[1] : '';

      return in_array($name, $installed, TRUE) ? '/usr/bin/' . $name . "\n" : NULL;
    }, self::NAMESPACE);

    if ($expected_message !== NULL) {
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessage($expected_message);
    }

    check_dependencies(['claude', 'expect', 'node']);
    $this->addToAssertionCount(1);
  }

  public static function dataProviderCheckDependencies(): \Iterator {
    yield 'all installed' => [['claude', 'expect', 'node'], NULL];
    yield 'some missing' => [['expect'], 'Missing required dependencies: claude, node'];
  }

  #[DataProvider('dataProviderFetchReleases')]
  public function testFetchReleases(?string $token, string|false $response, ?string $expected_header): void {
    if ($token === NULL) {
      self::envUnset('GITHUB_TOKEN');
    }
    else {
      self::envSet('GITHUB_TOKEN', $token);
    }

    $headers = '';
    $this->mockFunction('file_get_contents', static function (string $filename, bool $use_include_path, mixed $context) use ($response, &$headers): string|false {
      if (is_resource($context)) {
        $options = stream_context_get_options($context);
        $headers = is_string($options['http']['header'] ?? NULL) ? $options['http']['header'] : '';
      }

      return $response;
    }, self::NAMESPACE);

    if ($response === FALSE) {
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessage('Unable to fetch the releases from https://api.github.com/repos/drevops/eddy/releases');
    }

    $this->assertSame($response, fetch_releases());
    $this->assertStringContainsString('User-Agent: eddy-claude-recorder', $headers);

    if ($expected_header === NULL) {
      $this->assertStringNotContainsString('Authorization', $headers);
    }
    else {
      $this->assertStringContainsString($expected_header, $headers);
    }
  }

  public static function dataProviderFetchReleases(): \Iterator {
    yield 'without a token' => [NULL, '[]', NULL];
    yield 'with a token' => ['ghp_demo', '[]', 'Authorization: Bearer ghp_demo'];
    yield 'empty token' => ['', '[]', NULL];
    yield 'request fails' => [NULL, FALSE, NULL];
  }

  public function testRunCommandsStopsAtTheFirstFailure(): void {
    $this->mockFunction('exec', function (string $command, ?array &$output = NULL, ?int &$result_code = NULL): string {
      $this->steps[] = $command;
      $output = str_contains($command, 'fails') ? ['It failed.'] : [];
      $result_code = $output === [] ? 0 : 2;

      return '';
    }, self::ASSETS_NAMESPACE);

    try {
      run_commands('/w', ['first', 'fails', 'never']);
      $this->fail('Expected the commands to fail.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame("Command 'fails' failed with exit code 2.\nIt failed.", $exception->getMessage());
    }

    $this->assertSame(["cd '/w' && first 2>&1", "cd '/w' && fails 2>&1"], $this->steps);
  }

  /**
   * Get the workspace of a job.
   */
  protected function workspaceDir(string $name): string {
    return $this->projectDir . '/.artifacts/tmp/eddy-claude-' . $name;
  }

  /**
   * Build the commands that create the recorded update project.
   *
   * @return list<string>
   *   The commands, as the recorder runs them in the workspace.
   */
  protected static function projectCommands(string $assets_dir): array {
    $skill = self::shellQuote($assets_dir . '/../tooling/skills/update-consumer-eddy/SKILL.md');
    $verifier = self::shellQuote($assets_dir . '/../installer/verify-release.php');

    return [
      "mkdir release 'your_extension'",
      "curl -fsSL -o 'release/install.php' 'https://github.com/drevops/eddy/releases/download/5.4.1/install.php'",
      "curl -fsSL -o 'release/eddy-5.4.1.tar.gz' 'https://github.com/drevops/eddy/releases/download/5.4.1/eddy-5.4.1.tar.gz'",
      "curl -fsSL -o 'release/SHA256SUMS' 'https://github.com/drevops/eddy/releases/download/5.4.1/SHA256SUMS'",
      "curl -fsSL -o 'release/SHA256SUMS.asc' 'https://github.com/drevops/eddy/releases/download/5.4.1/SHA256SUMS.asc'",
      'php ' . $verifier . ' release',
      "cp release/install.php 'your_extension'",
      "cd 'your_extension' && env -u EDDY_GITHUB_TOKEN -u GITHUB_TOKEN -u GH_TOKEN INSTALL_NAME='Your Extension' INSTALL_COMMAND_WRAPPER=ahoy INSTALL_GITHUB_REPOSITORY=your-org/your_extension php install.php < /dev/null",
      'git init -q --bare origin.git',
      "cd 'your_extension' && git init -q -b 1.x",
      "cd 'your_extension' && git config user.name 'Your Name' && git config user.email 'you@example.com' && git config commit.gpgsign false",
      "cd 'your_extension' && git add -A && git commit -q -m 'Initial commit.'",
      "cd 'your_extension' && git remote add origin ../origin.git && git push -q -u origin 1.x && git remote set-head origin 1.x",
      "mkdir -p 'your_extension/.claude/skills/update-consumer-eddy' && cp " . $skill . " 'your_extension/.claude/skills/update-consumer-eddy/SKILL.md'",
    ];
  }

  /**
   * Read the replacements that the recorder passed to the condenser.
   *
   * @return array<mixed>
   *   The replacements.
   */
  protected function replacements(string $name): array {
    $replacements = json_decode(File::read($this->castsDir . '/' . $name . '.replacements.json'), TRUE);
    $this->assertIsArray($replacements);

    return $replacements;
  }

  /**
   * Mock the commands the recorder runs, with real files in the test paths.
   *
   * @param list<string> $condense_output
   *   The output of a failing condenser, or [] for a condenser that succeeds.
   */
  protected function mockCommands(array $condense_output = []): void {
    $this->mockFunction('shell_exec', static fn(string $command): string => '/usr/bin/tool' . "\n", self::NAMESPACE);

    $this->mockFunction('exec', function (string $command, ?array &$output = NULL, ?int &$result_code = NULL) use ($condense_output): string {
      $output = $condense_output;
      $result_code = $condense_output === [] ? 0 : 1;

      if (preg_match("/^node '[^']+\\/condense-cast\\.js' '([^']+)' '([^']+)' '([^']+)' 2>&1$/", $command, $matches) !== 1) {
        throw new \RuntimeException('Unexpected command: ' . $command);
      }

      $this->assertFileExists($matches[1]);
      $this->assertFileExists($matches[3]);
      $this->steps[] = 'condense: ' . basename($matches[1], '.cast');

      if ($condense_output === []) {
        File::dump($matches[2], '{"version": 2}');
      }

      return (string) end($output);
    }, self::NAMESPACE);

    $this->mockFunction('exec', function (string $command, ?array &$output = NULL, ?int &$result_code = NULL): string {
      $output = [];
      $result_code = 0;

      foreach (['install', 'update'] as $name) {
        $workspace = $this->workspaceDir($name);
        $project = $workspace . '/your_extension';

        if (str_starts_with($command, "cd '" . $project . "' && ")) {
          $step = substr($command, strlen("cd '" . $project . "' && "), -strlen(' 2>&1'));
          $this->steps[] = $name . ' project: ' . $step;
          $output = $step === 'git log -1 --format=%s' ? [$this->lastCommit] : [];

          return (string) end($output);
        }

        if (str_starts_with($command, "cd '" . $workspace . "' && ")) {
          $this->steps[] = $name . ' run: ' . substr($command, strlen("cd '" . $workspace . "' && "), -strlen(' 2>&1'));

          return '';
        }

        if (preg_match("/^asciinema rec .* --command='" . preg_quote($workspace, '/') . "\\/([a-z]+)\\.exp' .* '([^']+)' 2>&1$/", $command, $matches) === 1) {
          $this->assertFileExists($workspace . '/' . $matches[1] . '.exp');
          $this->assertFileExists($workspace . '/bashrc');
          $this->assertFileExists($workspace . '/settings.json');
          $this->steps[] = $name . ' record: ' . $matches[1];
          File::dump($matches[2], '{"version": 3}');
          // The sessions leave a project with Ahoy, and the install leaves
          // the extension it installs.
          File::dump($project . '/.ahoy.yml', '');

          if ($name === 'install' && $this->isInstalled) {
            File::dump($project . '/your_extension.info.yml', '');
          }

          return '';
        }

        if ($command === sprintf("rm -rf '%s' 2>&1", $workspace)) {
          $this->steps[] = $name . ' remove: workspace';
          File::rmdir($workspace);

          return '';
        }
      }

      if (preg_match("/^node '[^']+' '([^']+)' '([^']+)' --line-height 1\\.1 2>&1$/", $command, $matches) === 1) {
        $this->assertFileExists($matches[1]);
        $this->steps[] = 'render: ' . basename($matches[2], '.svg');
        File::dump($matches[2], '<svg/>');

        return '';
      }

      if (!str_starts_with($command, 'chmod -R u+w ')) {
        throw new \RuntimeException('Unexpected command: ' . $command);
      }

      return '';
    }, self::ASSETS_NAMESPACE);
  }

}
