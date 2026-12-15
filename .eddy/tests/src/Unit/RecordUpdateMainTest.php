<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

use function DrevOps\Eddy\Assets\Update\check_dependencies;
use function DrevOps\Eddy\Assets\Update\fetch_releases;
use function DrevOps\Eddy\Assets\Update\main;
use function DrevOps\Eddy\Assets\Update\run_commands;

/**
 * Tests the update recorder's main flow with its commands mocked.
 *
 * A function mock takes effect only before the recorder first calls the
 * function, so every test runs in its own process.
 */
#[RunTestsInSeparateProcesses]
#[Group('p0')]
final class RecordUpdateMainTest extends UnitTestCase {

  protected const string NAMESPACE = 'DrevOps\\Eddy\\Assets\\Update';

  protected const string ASSETS_NAMESPACE = 'DrevOps\\Eddy\\Assets';

  /**
   * The steps the mocked commands performed, in call order.
   *
   * @var list<string>
   */
  protected array $steps = [];

  /**
   * The subject of the last commit that the recorded session leaves.
   */
  protected string $lastCommit = 'Updated scaffold to 5.5.0.';

  protected string $assetsDir;

  protected string $projectDir;

  protected string $workspaceDir;

  protected string $castsDir;

  protected function setUp(): void {
    parent::setUp();
    self::envSet('SCRIPT_RUN_SKIP', '1');
    require_once self::rootDir() . '/.eddy/assets/record-update.php';

    $this->assetsDir = self::$sut . '/eddy/.eddy/assets';
    $this->projectDir = self::$sut . '/eddy';
    $this->workspaceDir = $this->projectDir . '/.artifacts/tmp/eddy-update-demo';
    $this->castsDir = $this->projectDir . '/.artifacts/tmp/eddy-update-demo-casts';
    File::mkdir($this->assetsDir . '/node_modules/svg-term');

    $home = self::$sut . '/home';
    File::dump($home . '/.claude.json', '{"oauthAccount": {"emailAddress": "me@example.org"}}');
    self::envSet('HOME', $home);
  }

  public function testMainRecords(): void {
    self::envSet('INSTALL_BRANCHES', 'trunk');
    $this->mockCommands();

    $output = $this->capture(fn() => main(['--from=5.4.1'], $this->assetsDir, $this->projectDir));

    $project = $this->workspaceDir . '/your_extension';
    $this->assertSame([
      ...array_map(static fn(string $command): string => 'run: ' . $command, self::projectCommands($this->assetsDir)),
      'record: update',
      'project: git log -1 --format=%s',
      'project: ahoy stop',
      'project: ahoy browser-stop',
      'remove: workspace',
      'condense',
      'render: update',
    ], $this->steps);

    $this->assertStringContainsString('Starting release: 5.4.1', $output);
    $this->assertStringContainsString('Done. Rendered ' . $this->assetsDir . '/update.svg', $output);
    $this->assertDirectoryDoesNotExist($this->workspaceDir);
    $this->assertFileExists($this->castsDir . '/update.cast');
    $this->assertFileExists($this->assetsDir . '/update.svg');
    $home = self::$sut . '/home';
    $parent = dirname($this->workspaceDir);
    $this->assertSame([
      'text' => [
        $this->workspaceDir => '/home/user',
        preg_replace('/[^A-Za-z0-9]/', '-', $parent) . '-' => '-home-user-',
        (string) preg_replace('/[^A-Za-z0-9]/', '-', $home) => '-home-user',
        $home => '/home/user',
        'me@example.org' => 'you@example.com',
      ],
      'patterns' => ['[~/]\S*/eddy\-update\-demo' => '~', preg_quote($parent) . '/\S*…' => '/home/user/…'],
    ], $this->replacements());
    $this->assertStringNotContainsString($project, $output);
    $this->assertFalse(getenv('INSTALL_BRANCHES'), 'An inherited installer answer never reaches the installer.');
  }

  public function testMainRecordsFromTheReleaseBeforeTheLatest(): void {
    $this->mockCommands();
    $this->mockFunction('file_get_contents', static fn(string $filename, bool $use_include_path = FALSE, mixed $context = NULL): string|false => $filename === 'https://api.github.com/repos/drevops/eddy/releases' ? '[{"tag_name": "5.5.0"}, {"tag_name": "5.4.1"}]' : \file_get_contents($filename), self::NAMESPACE);

    $output = $this->capture(fn() => main([], $this->assetsDir, $this->projectDir));

    $this->assertStringContainsString('Starting release: 5.4.1', $output);
    $this->assertContains('run: ' . self::projectCommands($this->assetsDir)[1], $this->steps);
  }

  public function testMainFailsWithoutTheUpdateCommit(): void {
    $this->lastCommit = 'Initial commit.';
    $this->mockCommands();

    try {
      $this->capture(fn() => main(['--from=5.4.1'], $this->assetsDir, $this->projectDir));
      $this->fail('Expected the recorder to fail.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame("The session did not commit the update. The last commit is 'Initial commit.'.", $exception->getMessage());
    }

    $this->assertSame(['record: update', 'project: git log -1 --format=%s', 'project: ahoy stop', 'project: ahoy browser-stop'], array_slice($this->steps, -4));
    $this->assertDirectoryExists($this->workspaceDir, 'A failed recording keeps its workspace.');
  }

  public function testMainRenders(): void {
    File::dump($this->castsDir . '/update.cast', '{"version": 3}');
    File::dump($this->castsDir . '/replacements.json', '{"text": {"recorded@example.org": "you@example.com"}}');
    $this->mockCommands();

    $output = $this->capture(fn() => main(['--render'], $this->assetsDir, $this->projectDir));

    $this->assertSame(['condense', 'render: update'], $this->steps);
    $this->assertStringNotContainsString('Starting release', $output);
    $this->assertFileExists($this->assetsDir . '/update.svg');
    $this->assertSame(['text' => ['recorded@example.org' => 'you@example.com']], $this->replacements(), 'A render keeps the replacements of the recording.');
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

    $this->capture(fn() => main(['--render'], $this->assetsDir, $this->projectDir));
  }

  public static function dataProviderMainRendersNothingWithoutRecording(): \Iterator {
    yield 'no recording' => [[], 'update.cast'];
    yield 'no replacements' => [['update.cast'], 'replacements.json'];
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
    File::dump($this->castsDir . '/replacements.json', '{}');
    $this->mockCommands(condense_output: ['SyntaxError: Unexpected token']);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Failed to condense the recording: ' . $this->castsDir . '/update.cast' . "\n" . 'SyntaxError: Unexpected token');

    $this->capture(fn() => main(['--render'], $this->assetsDir, $this->projectDir));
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
    $this->assertStringContainsString('User-Agent: eddy-update-recorder', $headers);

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
   * Build the commands that create the recorded project.
   *
   * @return list<string>
   *   The commands, as the recorder runs them in the workspace.
   */
  protected static function projectCommands(string $assets_dir): array {
    $skill = self::shellQuote($assets_dir . '/../tooling/skills/update-consumer-eddy/SKILL.md');

    return [
      "mkdir 'your_extension'",
      "curl -fsSL -o 'your_extension/install.php' 'https://github.com/drevops/eddy/releases/download/5.4.1/install.php'",
      "curl -fsSL -o 'your_extension/SHA256SUMS' 'https://github.com/drevops/eddy/releases/download/5.4.1/SHA256SUMS'",
      "cd 'your_extension' && shasum -a 256 --ignore-missing -c SHA256SUMS",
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
  protected function replacements(): array {
    $replacements = json_decode(File::read($this->castsDir . '/replacements.json'), TRUE);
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
      $this->steps[] = 'condense';

      if ($condense_output === []) {
        File::dump($matches[2], '{"version": 2}');
      }

      return (string) end($output);
    }, self::NAMESPACE);

    $this->mockFunction('exec', function (string $command, ?array &$output = NULL, ?int &$result_code = NULL): string {
      $output = [];
      $result_code = 0;
      $project = $this->workspaceDir . '/your_extension';

      if (str_starts_with($command, "cd '" . $project . "' && ")) {
        $step = substr($command, strlen("cd '" . $project . "' && "), -strlen(' 2>&1'));
        $this->steps[] = 'project: ' . $step;
        $output = $step === 'git log -1 --format=%s' ? [$this->lastCommit] : [];
      }
      elseif (str_starts_with($command, "cd '" . $this->workspaceDir . "' && ")) {
        $this->steps[] = 'run: ' . substr($command, strlen("cd '" . $this->workspaceDir . "' && "), -strlen(' 2>&1'));
      }
      elseif (preg_match("/^asciinema rec .* --command='([^']+)' .* '([^']+)' 2>&1$/", $command, $matches) === 1) {
        $this->assertFileExists($matches[1]);
        $this->assertFileExists($this->workspaceDir . '/bashrc');
        $this->assertFileExists($this->workspaceDir . '/settings.json');
        $this->steps[] = 'record: ' . basename($matches[1], '.exp');
        File::dump($matches[2], '{"version": 3}');
      }
      elseif (preg_match("/^node '[^']+' '([^']+)' '([^']+)' --line-height 1\\.1 2>&1$/", $command, $matches) === 1) {
        $this->assertFileExists($matches[1]);
        $this->steps[] = 'render: ' . basename($matches[2], '.svg');
        File::dump($matches[2], '<svg/>');
      }
      elseif (preg_match("/^rm -rf '([^']+)' 2>&1$/", $command, $matches) === 1) {
        $this->assertSame($this->workspaceDir, $matches[1]);
        $this->steps[] = 'remove: workspace';
        File::rmdir($matches[1]);
      }
      elseif (!str_starts_with($command, 'chmod -R u+w ')) {
        throw new \RuntimeException('Unexpected command: ' . $command);
      }

      return (string) end($output);
    }, self::ASSETS_NAMESPACE);
  }

}
