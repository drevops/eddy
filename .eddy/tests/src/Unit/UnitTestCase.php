<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\File\Testing\DirectoryAssertionsTrait;
use AlexSkrypnyk\File\Testing\FileAssertionsTrait;
use AlexSkrypnyk\PhpunitHelpers\Traits\EnvTrait;
use AlexSkrypnyk\PhpunitHelpers\Traits\SerializableClosureTrait;
use AlexSkrypnyk\PhpunitHelpers\UnitTestCase as UpstreamUnitTestCase;
use DrevOps\Eddy\Tests\Exceptions\QuitErrorException;
use DrevOps\Eddy\Tests\Exceptions\QuitSuccessException;
use DrevOps\Eddy\Tests\Traits\MockTrait;

abstract class UnitTestCase extends UpstreamUnitTestCase {

  use DirectoryAssertionsTrait;
  use EnvTrait;
  use FileAssertionsTrait;
  use MockTrait;
  use SerializableClosureTrait;

  /**
   * A project root that exists only in mocked filesystem calls.
   */
  protected const string PROJECT_ROOT = '/test/project';

  /**
   * The output of each command that mockShellExecOutputs() answers.
   *
   * @var array<string, string|\Closure|null>
   */
  protected array $mockShellExecOutputs = [];

  /**
   * The working directory that tearDown() restores.
   */
  protected string $originalCwd;

  protected function setUp(): void {
    parent::setUp();
    $this->originalCwd = File::cwd();
    require_once self::toolingDir() . '/src/helpers.php';

    // The tooling builds its commands for the host, so unit tests assert the
    // POSIX commands on every host unless a test mocks Windows.
    $this->mockWindows(FALSE);
  }

  protected function tearDown(): void {
    chdir($this->originalCwd);
    // Reset before the mock assertions so a failed mock expectation cannot
    // leave environment variables set for the next test.
    self::envReset();
    $this->mockTearDown();
    parent::tearDown();
  }

  /**
   * Run a callback and return the output it prints.
   *
   * A callback that calls quit() ends in the exception that mockQuit() throws
   * in place of exiting, and its exit code is asserted.
   *
   * @param callable(): mixed $callback
   *   The code to run.
   * @param int|null $expected_exit_code
   *   The exit code the callback quits with, or NULL for a callback that must
   *   return without calling quit().
   *
   * @return string
   *   The captured output.
   */
  protected function capture(callable $callback, ?int $expected_exit_code = NULL): string {
    $exit_code = NULL;
    ob_start();

    try {
      $callback();
    }
    catch (QuitSuccessException | QuitErrorException $exception) {
      $exit_code = $exception->getCode();
    }
    finally {
      $output = (string) ob_get_clean();
    }

    $describe = static fn(?int $code): string => $code === NULL ? 'no quit()' : 'exit code ' . $code;
    $message = sprintf('Expected %s, got %s. Output:%s%s', $describe($expected_exit_code), $describe($exit_code), "\n", $output);
    $this->assertSame($expected_exit_code, $exit_code, $message);

    return $output;
  }

  /**
   * Run a tooling command script and return its output.
   *
   * @param string $command
   *   The script name, such as 'eddy-start'.
   * @param int|null $expected_exit_code
   *   The exit code the script quits with, or NULL for a script that must run
   *   to its end.
   * @param array<int, string> $argv
   *   The arguments the script reads from $argv, the script name first.
   *
   * @return string
   *   The captured output.
   */
  protected function runCommand(string $command, ?int $expected_exit_code = NULL, array $argv = []): string {
    return $this->capture(fn() => self::requireCommand($command, $argv), $expected_exit_code);
  }

  /**
   * Include a tooling command script, which reads $argv from this scope.
   *
   * @param array<int, string> $argv
   *   The arguments the script reads.
   */
  protected static function requireCommand(string $command, array $argv): void {
    require self::toolingDir() . '/src/' . $command;
  }

  protected static function rootDir(): string {
    return dirname(__DIR__, 4);
  }

  /**
   * Load the functions of the installer.
   *
   * The autoloader of the installer would put its own development packages,
   * such as PHPUnit, ahead of the packages of this suite.
   */
  protected static function loadInstaller(): void {
    $dir = self::rootDir() . '/.eddy/installer';
    require_once $dir . '/vendor/alexskrypnyk/prompty/Prompty.php';

    foreach (glob($dir . '/src/*.php') ?: [] as $source) {
      require_once $source;
    }
  }

  /**
   * The entry script of the installer source, which loads 'src/'.
   */
  protected static function installerPath(): string {
    return self::rootDir() . '/.eddy/installer/bin/installer.php';
  }

  /**
   * The code of the installer: the entry script, then each file of 'src/'.
   */
  protected static function installerSource(): string {
    $source = File::read(self::installerPath());

    foreach (glob(self::rootDir() . '/.eddy/installer/src/*.php') ?: [] as $file) {
      $source .= File::read($file);
    }

    return $source;
  }

  /**
   * The installer that Box builds, which a release ships.
   *
   * 'composer build-installer' builds it, as the CI jobs that run it do.
   */
  protected static function builtInstallerPath(): string {
    $dir = self::rootDir() . '/.eddy/installer';
    $path = $dir . '/build/install.php';

    if (!File::exists($path)) {
      throw new \RuntimeException(sprintf('%s is missing. Build it with "composer --working-dir=.eddy/tests build-installer".', $path));
    }

    $sources = [$dir . '/bin/installer.php', $dir . '/box.json', $dir . '/composer.json', $dir . '/composer.lock', ...(glob($dir . '/src/*.php') ?: [])];
    $newest = max(array_map(static fn(string $source): int => (int) filemtime($source), $sources));

    if ((int) filemtime($path) < $newest) {
      throw new \RuntimeException(sprintf('%s is older than its source. Build it again with "composer --working-dir=.eddy/tests build-installer".', $path));
    }

    return $path;
  }

  protected static function toolingDir(): string {
    return self::rootDir() . '/.eddy/tooling';
  }

  protected static function fixturesDir(): string {
    return dirname(__DIR__, 2) . '/fixtures';
  }

  /**
   * Read the constraint that the template requires the tooling package with.
   *
   * @return string
   *   The constraint in '.eddy/tooling-version'.
   */
  protected static function toolingConstraint(): string {
    $constraint = trim(File::read(self::rootDir() . '/.eddy/tooling-version'));

    self::assertNotSame('', $constraint, '.eddy/tooling-version holds no constraint.');

    return $constraint;
  }

  /**
   * Build the command line that 'ps' prints for the webserver of a project.
   */
  protected static function webserverCommandLine(string $root, string $port = '8000'): string {
    return sprintf('php -S localhost:%2$s -t %1$s/build/web %1$s/build/web/.ht.router.php', $root, $port);
  }

  /**
   * Build the command that windows_process_create() runs.
   *
   * @param string $command
   *   The command, with its arguments quoted for Windows.
   * @param string $log
   *   The log file, quoted for Windows in the command line.
   * @param string $cwd
   *   The directory the process starts in.
   */
  protected static function windowsProcessCreateCommand(string $command, string $log, string $cwd): string {
    $command_line = sprintf('cmd.exe /c "%s >"%s" 2>&1"', $command, $log);
    $script = sprintf('$process = Invoke-CimMethod -ClassName Win32_Process -MethodName Create -Arguments @{CommandLine = \'%s\'; CurrentDirectory = \'%s\'}; if ($process.ReturnValue -eq 0) { $process.ProcessId }', str_replace("'", "''", $command_line), str_replace("'", "''", $cwd));

    return 'powershell -NoProfile -NonInteractive -EncodedCommand ' . base64_encode((string) iconv('UTF-8', 'UTF-16LE', $script)) . ' 2>NUL';
  }

  /**
   * Build the command that process_command() runs on Windows.
   */
  protected static function windowsProcessCommandCommand(int $pid): string {
    return sprintf('powershell -NoProfile -NonInteractive -Command "(Get-CimInstance Win32_Process -Filter \'ProcessId=%d\').CommandLine" 2>NUL', $pid);
  }

  /**
   * Decode the script of a PowerShell '-EncodedCommand' command line.
   */
  protected static function decodePowershellCommand(string $command): string {
    $prefix = 'powershell -NoProfile -NonInteractive -EncodedCommand ';
    self::assertStringStartsWith($prefix, $command);
    self::assertStringEndsWith(' 2>NUL', $command);

    $encoded = substr($command, strlen($prefix), -strlen(' 2>NUL'));

    return (string) iconv('UTF-16LE', 'UTF-8', (string) base64_decode($encoded, TRUE));
  }

  /**
   * Build the command that kill_processes() runs for process IDs.
   */
  protected static function killProcessesCommand(int ...$pids): string {
    return sprintf('kill -9 %s 2>/dev/null', implode(' ', $pids));
  }

  /**
   * Write a path with '/' separators.
   *
   * Windows returns paths with '\' separators from readlink() and realpath(),
   * and accepts both.
   */
  protected static function slashPath(string $path): string {
    return str_replace('\\', '/', $path);
  }

  /**
   * Quote a shell argument the way escapeshellarg() does on POSIX systems.
   *
   * A data provider runs before setUp() pins the quoting of the tooling, so a
   * command that it builds is quoted here for every host.
   *
   * @param string $argument
   *   The argument.
   *
   * @return string
   *   The argument in single quotes.
   */
  protected static function shellQuote(string $argument): string {
    return "'" . str_replace("'", "'\\''", $argument) . "'";
  }

  /**
   * Build the command that reads the project label of a Selenium container.
   */
  protected static function seleniumInspectCommand(string $port): string {
    return sprintf('docker inspect --format %s %s 2>/dev/null', self::shellQuote('{{.Name}}|{{index .Config.Labels "eddy.project"}}'), self::shellQuote('selenium-' . $port));
  }

  /**
   * Build the command that reads whether a Selenium container is running.
   */
  protected static function seleniumRunningCommand(string $port): string {
    return sprintf('docker inspect --format %s %s 2>/dev/null', self::shellQuote('{{.State.Running}}'), self::shellQuote('selenium-' . $port));
  }

  /**
   * Build the command that selenium_container_remove() runs.
   */
  protected static function seleniumRemoveCommand(string $port): string {
    return sprintf('docker rm -f %s >/dev/null 2>&1', self::shellQuote('selenium-' . $port));
  }

  /**
   * Build the command that composer_show() runs.
   */
  protected static function composerShowCommand(string $package, string $version = ''): string {
    return 'composer show --all --format=json ' . self::shellQuote($package) . ($version === '' ? '' : ' ' . self::shellQuote($version));
  }

  /**
   * Build the outputs of the commands that inspect a Selenium container.
   *
   * @param string $port
   *   The WebDriver port the container publishes.
   * @param string|null $project
   *   The project root in the container's label, '' for a container without
   *   the label, or NULL for no container.
   * @param bool $running
   *   Whether the container is running.
   *
   * @return array<string, string>
   *   The output keyed by command, as for mockShellExecOutputs().
   */
  protected static function seleniumContainerOutputs(string $port, ?string $project, bool $running = TRUE): array {
    if ($project === NULL) {
      return [self::seleniumInspectCommand($port) => '', self::seleniumRunningCommand($port) => ''];
    }

    return [self::seleniumInspectCommand($port) => sprintf("/selenium-%s|%s\n", $port, $project), self::seleniumRunningCommand($port) => $running ? "true\n" : "false\n"];
  }

  /**
   * Mock the lookup of the processes that listen on a port.
   *
   * @param string $port
   *   The TCP port.
   * @param array<int, string|array{0: string, 1: string}> $listeners
   *   The command line of each listening process, or its command line and
   *   working directory, keyed by process ID.
   * @param array<string, string|\Closure|null> $outputs
   *   The output of other shell_exec() commands, as for
   *   mockShellExecOutputs().
   */
  protected function mockPortListeners(string $port, array $listeners = [], array $outputs = []): void {
    $outputs[sprintf('lsof -ti tcp:%s -sTCP:LISTEN 2>/dev/null', escapeshellarg($port))] = implode("\n", array_keys($listeners)) . "\n";

    foreach ($listeners as $pid => $listener) {
      [$command, $cwd] = is_array($listener) ? $listener : [$listener, NULL];
      $outputs[sprintf('ps -p %d -o command= 2>/dev/null', $pid)] = $command . "\n";

      if ($cwd !== NULL) {
        $outputs[sprintf('lsof -a -p %d -d cwd -Fn 2>/dev/null', $pid)] = sprintf("p%d\nfcwd\nn%s\n", $pid, $cwd);
      }
    }

    $this->mockShellExecOutputs($outputs);
  }

  /**
   * Mock shell_exec() with the output of each expected command.
   *
   * A later call adds its outputs to those of an earlier one, and replaces the
   * output of a command that both list.
   *
   * @param array<string, string|\Closure|null> $outputs
   *   The output keyed by command. A closure is called for its output. Any
   *   command not listed fails the test.
   */
  protected function mockShellExecOutputs(array $outputs): void {
    $this->mockShellExecOutputs = $outputs + $this->mockShellExecOutputs;

    if (isset($this->mocks['shell_exec'])) {
      return;
    }

    $this->mockFunction('shell_exec', function (string $command): ?string {
      if (!array_key_exists($command, $this->mockShellExecOutputs)) {
        throw new \RuntimeException(sprintf('shell_exec() called with unexpected command "%s".', $command));
      }

      $output = $this->mockShellExecOutputs[$command];

      return $output instanceof \Closure ? $output() : $output;
    });
  }

  /**
   * Mock is_file() for the files whose reads a test mocks.
   *
   * @param array<string, bool> $files
   *   Whether each path is a file, keyed by path. Any other path is checked
   *   on disk.
   */
  protected function mockIsFile(array $files): void {
    $this->mockFunction('is_file', fn(string $file): bool => $files[$file] ?? \is_file($file));
  }

  /**
   * Mock exec() for 1 expected command.
   *
   * @param string $expected_command
   *   The command line exec() receives; any other fails the test.
   * @param array<int, string> $output
   *   The lines the command prints.
   * @param int $exit_code
   *   The exit code of the command.
   */
  protected function mockExecOutput(string $expected_command, array $output, int $exit_code = 0): void {
    $this->mockFunction('exec', function (string $command, ?array &$lines = NULL, ?int &$result_code = NULL) use ($expected_command, $output, $exit_code): string {
      $this->assertSame($expected_command, $command);
      $lines = $output;
      $result_code = $exit_code;

      return '';
    });
  }

  /**
   * Mock proc_open() and proc_close() with the result of each command.
   *
   * Each started command gets a standard output pipe that holds its lines.
   *
   * @param array<string, array{0: list<string>, 1: int}> $results
   *   The lines each command prints and its exit code, keyed by the command
   *   and its arguments joined by spaces. Any command not listed fails the
   *   test.
   */
  protected function mockProcOpenOutputs(array $results): void {
    $exit_codes = [];

    $this->mockFunction('proc_open', function (array|string $command, array $descriptors, ?array &$pipes = NULL) use ($results, &$exit_codes) {
      $key = is_array($command) ? implode(' ', $command) : $command;
      $this->assertArrayHasKey($key, $results, sprintf('proc_open() called with unexpected command "%s".', $key));
      [$lines, $exit_code] = $results[$key];

      $stdout = fopen('php://memory', 'w+');
      $process = fopen('php://memory', 'r');

      if ($stdout === FALSE || $process === FALSE) {
        $this->fail('Unable to open a memory stream.');
      }

      fwrite($stdout, $lines === [] ? '' : implode("\n", $lines) . "\n");
      rewind($stdout);
      $pipes = [1 => $stdout];
      $exit_codes[(int) $process] = $exit_code;

      return $process;
    });

    $this->mockFunction('proc_close', function ($process) use (&$exit_codes): int {
      $exit_code = $exit_codes[(int) $process];
      fclose($process);

      return $exit_code;
    });
  }

}
