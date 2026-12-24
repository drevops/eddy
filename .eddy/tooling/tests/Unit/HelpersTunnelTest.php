<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tooling\Tests\Unit;

use function DrevOps\Eddy\Tooling\tunnel_kill;
use function DrevOps\Eddy\Tooling\tunnel_start;
use function DrevOps\Eddy\Tooling\tunnel_stop;
use function DrevOps\Eddy\Tooling\tunnel_write_settings;
use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Each test runs in an empty project root, so the PID file, the log, '.env'
 * and 'settings.php' are real files. Only the process calls are mocked.
 */
#[CoversFunction('DrevOps\Eddy\Tooling\tunnel_start')]
#[CoversFunction('DrevOps\Eddy\Tooling\tunnel_stop')]
#[CoversFunction('DrevOps\Eddy\Tooling\tunnel_write_settings')]
#[CoversFunction('DrevOps\Eddy\Tooling\tunnel_pid')]
#[CoversFunction('DrevOps\Eddy\Tooling\tunnel_forwards_to')]
#[CoversFunction('DrevOps\Eddy\Tooling\process_command')]
#[CoversFunction('DrevOps\Eddy\Tooling\process_running')]
#[CoversFunction('DrevOps\Eddy\Tooling\windows_process_create')]
#[CoversFunction('DrevOps\Eddy\Tooling\tunnel_log_url')]
#[CoversFunction('DrevOps\Eddy\Tooling\tunnel_responds')]
#[CoversFunction('DrevOps\Eddy\Tooling\tunnel_kill')]
#[CoversFunction('DrevOps\Eddy\Tooling\tunnel_forget')]
#[RunTestsInSeparateProcesses]
final class HelpersTunnelTest extends UnitTestCase {

  protected const string URL = 'https://seasonal-deck-organisms-sf.trycloudflare.com';

  protected const string NEW_URL = 'https://quiet-river-stone-xyz.trycloudflare.com';

  protected const string LAUNCH = "nohup cloudflared tunnel --url 'http://localhost:8000' --no-autoupdate >'.logs/cloudflared.log' 2>&1 & echo \$!";

  protected const string PS = 'ps -p 4242 -o command= 2>/dev/null';

  protected const string WINDOWS_CLOUDFLARED = 'C:\\Program Files\\cloudflared\\cloudflared.exe';

  protected const string API_ERROR = '2026-10-08T00:00:01Z ERR failed to request quick Tunnel: Post "https://api.trycloudflare.com/tunnel": dial tcp: lookup api.trycloudflare.com: no such host' . "\n";

  protected function setUp(): void {
    parent::setUp();

    self::envUnset('CLOUDFLARE_TUNNEL');

    $project_dir = self::$tmp . '/tunnel_' . uniqid();
    File::mkdir($project_dir, 0755);
    chdir($project_dir);
  }

  public function testTunnelStartWithoutCloudflared(): void {
    $this->mockCommandAvailable('cloudflared', FALSE);
    $this->mockShellExec([]);
    $this->mockPassthruNever();

    $output = $this->capture(static fn() => tunnel_start('8000'));

    $this->assertStringContainsString('Starting the Cloudflare quick tunnel.', $output);
    $this->assertStringContainsString('cloudflared is not on PATH; skipping the tunnel.', $output);
    $this->assertFileDoesNotExist('.env');
    $this->assertDirectoryDoesNotExist('.logs');
  }

  /**
   * @param array<int, array{cmd: string}> $kills
   *   The commands expected to stop the previous tunnel.
   */
  #[DataProvider('dataProviderTunnelStartWithoutCloudflaredForgetsTunnel')]
  public function testTunnelStartWithoutCloudflaredForgetsTunnel(string $command, array $kills): void {
    File::dump('.logs/cloudflared.pid', "4242\n");
    File::dump('.logs/cloudflared.log', self::banner(self::URL));
    File::dump('.env', 'TUNNEL_URL=' . self::URL . "\nOTHER=1\n");
    $this->mockCommandAvailable('cloudflared', FALSE);
    $this->mockShellExec([self::PS => $command]);
    $this->mockFunction('get_headers', fn(): false => FALSE);
    $this->mockPassthruMultiple($kills);

    $output = $this->capture(static fn() => tunnel_start('8000'));

    $this->assertStringContainsString('cloudflared is not on PATH; skipping the tunnel.', $output);
    $this->assertFileDoesNotExist('.logs/cloudflared.pid');
    $this->assertSame("OTHER=1\n", File::read('.env'));
  }

  public static function dataProviderTunnelStartWithoutCloudflaredForgetsTunnel(): \Iterator {
    yield 'exited tunnel' => ['', []];
    yield 'unreachable tunnel' => ["cloudflared tunnel --url http://localhost:8000 --no-autoupdate\n", [['cmd' => 'kill 4242 >/dev/null 2>&1']]];
  }

  public function testTunnelStartWithoutCloudflaredReusesRunningTunnel(): void {
    File::dump('.logs/cloudflared.pid', "4242\n");
    File::dump('.logs/cloudflared.log', self::banner(self::URL));
    // A running tunnel needs no binary to be reused, for example after PATH
    // changed.
    $this->mockCommandAvailable('cloudflared', FALSE);
    $this->mockShellExec([self::PS => "cloudflared tunnel --url http://localhost:8000 --no-autoupdate\n"]);
    $this->mockFunction('get_headers', fn(): array => ['HTTP/1.1 200 OK']);
    $this->mockPassthruNever();

    $output = $this->capture(static fn() => tunnel_start('8000'));

    $this->assertStringContainsString('Reusing the tunnel at ' . self::URL . '.', $output);
    $this->assertStringNotContainsString('not on PATH', $output);
    $this->assertSame("4242\n", File::read('.logs/cloudflared.pid'));
    $this->assertSame('TUNNEL_URL=' . self::URL . "\n", File::read('.env'));
  }

  public function testTunnelStartStartsTunnel(): void {
    File::dump('.env', "WEBSERVER_PORT=8000\n");
    $this->mockCommandAvailable('cloudflared', TRUE);
    $this->mockShellExec([self::LAUNCH => "4242\n"], self::banner(self::URL));
    $this->mockPassthruNever();
    $sleeps = 0;
    $this->mockSleepCounted($sleeps);

    $output = $this->capture(static fn() => tunnel_start('8000'));

    $this->assertStringContainsString('Waiting for the tunnel URL.', $output);
    $this->assertStringContainsString('Tunnel started at ' . self::URL . '.', $output);
    $this->assertSame(0, $sleeps);
    $this->assertSame("4242\n", File::read('.logs/cloudflared.pid'));
    $this->assertSame("WEBSERVER_PORT=8000\nTUNNEL_URL=" . self::URL . "\n", File::read('.env'));
  }

  public function testTunnelStartWaitsForUrl(): void {
    $this->mockCommandAvailable('cloudflared', TRUE);
    $this->mockShellExec([self::LAUNCH => "4242\n"]);
    $this->mockPassthruNever();
    $sleeps = 0;
    $this->mockSleepCounted($sleeps, [2 => self::banner(self::URL)]);

    $output = $this->capture(static fn() => tunnel_start('8000'));

    $this->assertStringContainsString('Tunnel started at ' . self::URL . '.', $output);
    $this->assertSame(2, $sleeps);
    $this->assertSame('TUNNEL_URL=' . self::URL . "\n", File::read('.env'));
  }

  public function testTunnelStartEmptiesPreviousLog(): void {
    File::dump('.logs/cloudflared.log', self::banner(self::URL));
    $this->mockCommandAvailable('cloudflared', TRUE);
    $this->mockShellExec([self::LAUNCH => "4242\n"]);
    $this->mockPassthruNever();
    $sleeps = 0;
    $this->mockSleepCounted($sleeps, [1 => self::banner(self::NEW_URL)]);

    $output = $this->capture(static fn() => tunnel_start('8000'));

    $this->assertStringContainsString('Tunnel started at ' . self::NEW_URL . '.', $output);
    $this->assertSame(1, $sleeps);
    $this->assertSame('TUNNEL_URL=' . self::NEW_URL . "\n", File::read('.env'));
  }

  #[DataProvider('dataProviderTunnelStartWithoutUrl')]
  public function testTunnelStartWithoutUrl(string $log): void {
    File::dump('.env', "WEBSERVER_PORT=8000\nTUNNEL_URL=" . self::URL . "\n");
    $this->mockCommandAvailable('cloudflared', TRUE);
    $this->mockShellExec([self::LAUNCH => "4242\n"]);
    $this->mockPassthru(['cmd' => 'kill 4242 >/dev/null 2>&1']);
    $sleeps = 0;
    $this->mockSleepCounted($sleeps, [1 => $log]);

    $output = $this->capture(static fn() => tunnel_start('8000'));

    $this->assertStringContainsString('The tunnel published no URL; see .logs/cloudflared.log. Continuing without the tunnel.', $output);
    $this->assertStringNotContainsString('Tunnel started', $output);
    $this->assertSame(30, $sleeps);
    $this->assertFileDoesNotExist('.logs/cloudflared.pid');
    $this->assertSame("WEBSERVER_PORT=8000\n", File::read('.env'));
  }

  public static function dataProviderTunnelStartWithoutUrl(): \Iterator {
    yield 'nothing logged' => [''];
    yield 'failed request logs the API URL' => [self::API_ERROR];
  }

  public function testTunnelStartWithoutPid(): void {
    File::dump('.env', 'TUNNEL_URL=' . self::URL . "\n");
    $this->mockCommandAvailable('cloudflared', TRUE);
    $this->mockShellExec([self::LAUNCH => NULL]);
    // 'kill 0' would signal this process group, so nothing may be killed.
    $this->mockPassthruNever();
    $sleeps = 0;
    $this->mockSleepCounted($sleeps);

    $output = $this->capture(static fn() => tunnel_start('8000'));

    $this->assertStringContainsString('Unable to read the cloudflared PID; see .logs/cloudflared.log. Continuing without the tunnel.', $output);
    $this->assertStringNotContainsString('Waiting for the tunnel URL.', $output);
    $this->assertSame(0, $sleeps);
    $this->assertFileDoesNotExist('.logs/cloudflared.pid');
    $this->assertSame('', File::read('.env'));
  }

  #[DataProvider('dataProviderTunnelStartWithoutWritableFile')]
  public function testTunnelStartWithoutWritableFile(string $file, bool $expect_launched, string $expected_message): void {
    File::dump('.env', 'TUNNEL_URL=' . self::URL . "\nOTHER=1\n");
    $this->mockCommandAvailable('cloudflared', TRUE);
    $this->mockFunction('file_put_contents', fn(string $path, string $content, int $flags = 0): int|false => $path === $file ? FALSE : \file_put_contents($path, $content, $flags));
    $this->mockShellExec($expect_launched ? [self::LAUNCH => "4242\n"] : []);

    if ($expect_launched) {
      $this->mockPassthru(['cmd' => 'kill 4242 >/dev/null 2>&1']);
    }
    else {
      $this->mockPassthruNever();
    }

    $sleeps = 0;
    $this->mockSleepCounted($sleeps);

    $output = $this->capture(static fn() => tunnel_start('8000'));

    $this->assertStringContainsString($expected_message, $output);
    $this->assertStringNotContainsString('Waiting for the tunnel URL.', $output);
    $this->assertSame(0, $sleeps);
    $this->assertFileDoesNotExist('.logs/cloudflared.pid');
    $this->assertSame("OTHER=1\n", File::read('.env'));
  }

  public static function dataProviderTunnelStartWithoutWritableFile(): \Iterator {
    yield 'log' => ['.logs/cloudflared.log', FALSE, 'Unable to write .logs/cloudflared.log. Continuing without the tunnel.'];
    // tunnel_stop() finds a tunnel only through its PID file, so the tunnel
    // that was launched is stopped.
    yield 'PID file' => ['.logs/cloudflared.pid', TRUE, 'Unable to write .logs/cloudflared.pid. Stopped the tunnel and continuing without it.'];
  }

  public function testTunnelStartWithoutLogsDirectory(): void {
    File::dump('.logs', '');
    $this->mockCommandAvailable('cloudflared', TRUE);
    $this->mockShellExec([]);
    $this->mockPassthruNever();
    $this->mockQuit(1);

    $output = $this->capture(static fn() => tunnel_start('8000'), 1);

    $this->assertStringContainsString('Unable to create directory .logs.', $output);
  }

  #[DataProvider('dataProviderTunnelStartChecksRunningTunnel')]
  public function testTunnelStartChecksRunningTunnel(array|false $headers, bool $expect_reused): void {
    File::dump('.logs/cloudflared.pid', "4242\n");
    File::dump('.logs/cloudflared.log', self::banner(self::URL));
    $this->mockCommandAvailable('cloudflared', TRUE);

    $requested = NULL;
    $options = NULL;
    $this->mockFunction('get_headers', function (string $url, bool $associative, mixed $context) use (&$requested, &$options, $headers): array|false {
      $requested = $url;
      $options = is_resource($context) ? stream_context_get_options($context) : NULL;

      return $headers;
    });

    if ($expect_reused) {
      $this->mockShellExec([self::PS => "cloudflared tunnel --url http://localhost:8000 --no-autoupdate\n"]);
      $this->mockPassthruNever();
    }
    else {
      $this->mockShellExec([self::PS => "cloudflared tunnel --url http://localhost:8000 --no-autoupdate\n", self::LAUNCH => "5151\n"], self::banner(self::NEW_URL));
      $this->mockPassthru(['cmd' => 'kill 4242 >/dev/null 2>&1']);
    }

    $output = $this->capture(static fn() => tunnel_start('8000'));

    $this->assertSame(self::URL, $requested);
    $this->assertSame(['http' => ['method' => 'HEAD', 'timeout' => 5, 'ignore_errors' => TRUE, 'follow_location' => 0]], $options);

    if ($expect_reused) {
      $this->assertStringContainsString('Reusing the tunnel at ' . self::URL . '.', $output);
      $this->assertSame("4242\n", File::read('.logs/cloudflared.pid'));
      $this->assertSame('TUNNEL_URL=' . self::URL . "\n", File::read('.env'));
    }
    else {
      $this->assertStringContainsString('The running tunnel cannot be reused; stopping it.', $output);
      $this->assertStringContainsString('Tunnel started at ' . self::NEW_URL . '.', $output);
      $this->assertSame("5151\n", File::read('.logs/cloudflared.pid'));
      $this->assertSame('TUNNEL_URL=' . self::NEW_URL . "\n", File::read('.env'));
    }
  }

  public static function dataProviderTunnelStartChecksRunningTunnel(): \Iterator {
    yield 'ok' => [['HTTP/1.1 200 OK'], TRUE];
    yield 'redirect' => [['HTTP/1.1 302 Found'], TRUE];
    yield 'HTTP/2 no content' => [['HTTP/2 204'], TRUE];
    yield 'front page that needs a login' => [['HTTP/1.1 403 Forbidden'], TRUE];
    yield 'unauthorized' => [['HTTP/1.1 401 Unauthorized'], TRUE];
    yield 'status that starts with 403' => [['HTTP/1.1 4031 Unknown'], FALSE];
    yield 'not found' => [['HTTP/1.1 404 Not Found'], FALSE];
    yield 'bad gateway' => [['HTTP/1.1 502 Bad Gateway'], FALSE];
    yield 'origin unreachable' => [['HTTP/1.1 530'], FALSE];
    yield 'no response' => [FALSE, FALSE];
    yield 'no status line' => [[], FALSE];
  }

  public function testTunnelStartRestartsTunnelWithoutLoggedUrl(): void {
    File::dump('.logs/cloudflared.pid', "4242\n");
    File::dump('.logs/cloudflared.log', self::API_ERROR);
    $this->mockCommandAvailable('cloudflared', TRUE);
    $this->mockShellExec([self::PS => "cloudflared tunnel --url http://localhost:8000 --no-autoupdate\n", self::LAUNCH => "5151\n"], self::banner(self::NEW_URL));
    $this->mockPassthru(['cmd' => 'kill 4242 >/dev/null 2>&1']);
    $this->mockFunction('get_headers', function (): never {
      throw new \RuntimeException('A tunnel without a URL must not be requested.');
    });

    $output = $this->capture(static fn() => tunnel_start('8000'));

    $this->assertStringContainsString('The running tunnel cannot be reused; stopping it.', $output);
    $this->assertStringContainsString('Tunnel started at ' . self::NEW_URL . '.', $output);
    $this->assertSame("5151\n", File::read('.logs/cloudflared.pid'));
  }

  #[DataProvider('dataProviderTunnelStartRestartsTunnelForAnotherPort')]
  public function testTunnelStartRestartsTunnelForAnotherPort(string $command): void {
    File::dump('.logs/cloudflared.pid', "4242\n");
    File::dump('.logs/cloudflared.log', self::banner(self::URL));
    $this->mockCommandAvailable('cloudflared', TRUE);
    $this->mockShellExec([self::PS => $command, self::LAUNCH => "5151\n"], self::banner(self::NEW_URL));
    $this->mockPassthru(['cmd' => 'kill 4242 >/dev/null 2>&1']);
    // Whatever listens on the other port now can answer requests to the URL.
    $this->mockFunction('get_headers', function (): never {
      throw new \RuntimeException('A tunnel to another port must not be requested.');
    });

    $output = $this->capture(static fn() => tunnel_start('8000'));

    $this->assertStringContainsString('The running tunnel cannot be reused; stopping it.', $output);
    $this->assertStringContainsString('Tunnel started at ' . self::NEW_URL . '.', $output);
    $this->assertSame("5151\n", File::read('.logs/cloudflared.pid'));
    $this->assertSame('TUNNEL_URL=' . self::NEW_URL . "\n", File::read('.env'));
  }

  public static function dataProviderTunnelStartRestartsTunnelForAnotherPort(): \Iterator {
    yield 'another port' => ["cloudflared tunnel --url http://localhost:9000 --no-autoupdate\n"];
    yield 'a port starting with the same digits' => ["cloudflared tunnel --url http://localhost:80001 --no-autoupdate\n"];
  }

  public function testTunnelStartIgnoresRecycledPid(): void {
    File::dump('.logs/cloudflared.pid', "4242\n");
    $this->mockCommandAvailable('cloudflared', TRUE);
    $this->mockShellExec([self::PS => "php -S localhost:8000 -t build/web\n", self::LAUNCH => "5151\n"], self::banner(self::URL));
    // The process that holds the PID now is not the tunnel, so it is left
    // running.
    $this->mockPassthruNever();

    $output = $this->capture(static fn() => tunnel_start('8000'));

    $this->assertStringNotContainsString('cannot be reused', $output);
    $this->assertStringContainsString('Tunnel started at ' . self::URL . '.', $output);
    $this->assertSame("5151\n", File::read('.logs/cloudflared.pid'));
  }

  public function testTunnelStartStartsTunnelOnWindows(): void {
    $this->mockWindows();
    $this->mockCommandPaths(['cloudflared' => self::WINDOWS_CLOUDFLARED]);
    $this->mockShellExec([self::windowsLaunch() => "4242\r\n"], self::banner(self::URL), self::windowsLaunch());
    $this->mockPassthruNever();
    $sleeps = 0;
    $this->mockSleepCounted($sleeps);

    $output = $this->capture(static fn() => tunnel_start('8000'));

    $this->assertStringContainsString('Tunnel started at ' . self::URL . '.', $output);
    $this->assertSame("4242\n", File::read('.logs/cloudflared.pid'));
    $this->assertSame('TUNNEL_URL=' . self::URL . "\n", File::read('.env'));
  }

  #[DataProvider('dataProviderTunnelStartWithoutPidOnWindows')]
  public function testTunnelStartWithoutPidOnWindows(?string $launch_output): void {
    File::dump('.env', 'TUNNEL_URL=' . self::URL . "\n");
    $this->mockWindows();
    $this->mockCommandPaths(['cloudflared' => self::WINDOWS_CLOUDFLARED]);
    $this->mockShellExec([self::windowsLaunch() => $launch_output]);
    $this->mockPassthruNever();
    $sleeps = 0;
    $this->mockSleepCounted($sleeps);

    $output = $this->capture(static fn() => tunnel_start('8000'));

    $this->assertStringContainsString('Unable to read the cloudflared PID; see .logs/cloudflared.log. Continuing without the tunnel.', $output);
    $this->assertSame(0, $sleeps);
    $this->assertFileDoesNotExist('.logs/cloudflared.pid');
    $this->assertSame('', File::read('.env'));
  }

  public static function dataProviderTunnelStartWithoutPidOnWindows(): \Iterator {
    // The script prints nothing when Win32_Process.Create fails.
    yield 'not created' => ["\r\n"];
    yield 'PowerShell not run' => [NULL];
  }

  #[DataProvider('dataProviderTunnelStartChecksRunningTunnelOnWindows')]
  public function testTunnelStartChecksRunningTunnelOnWindows(string $port, bool $expect_reused): void {
    File::dump('.logs/cloudflared.pid', "4242\n");
    File::dump('.logs/cloudflared.log', self::banner(self::URL));
    $this->mockWindows();
    $this->mockCommandPaths(['cloudflared' => self::WINDOWS_CLOUDFLARED]);
    $this->mockFunction('get_headers', fn(): array => ['HTTP/1.1 200 OK']);
    $this->mockShellExec([self::windowsProcessCommandCommand(4242) => self::windowsCommandLine($port), self::windowsLaunch() => "5151\r\n"], self::banner(self::NEW_URL), self::windowsLaunch());

    if ($expect_reused) {
      $this->mockPassthruNever();
    }
    else {
      $this->mockPassthru(['cmd' => 'taskkill /F /T /PID 4242 >NUL 2>&1']);
    }

    $output = $this->capture(static fn() => tunnel_start('8000'));

    if ($expect_reused) {
      $this->assertStringContainsString('Reusing the tunnel at ' . self::URL . '.', $output);
      $this->assertSame("4242\n", File::read('.logs/cloudflared.pid'));
    }
    else {
      $this->assertStringContainsString('The running tunnel cannot be reused; stopping it.', $output);
      $this->assertStringContainsString('Tunnel started at ' . self::NEW_URL . '.', $output);
      $this->assertSame("5151\n", File::read('.logs/cloudflared.pid'));
    }
  }

  public static function dataProviderTunnelStartChecksRunningTunnelOnWindows(): \Iterator {
    // Windows reports the URL in the quotes that escapeshellarg() added.
    yield 'same port' => ['8000', TRUE];
    yield 'another port' => ['9000', FALSE];
    yield 'a port starting with the same digits' => ['80001', FALSE];
  }

  public function testTunnelStopWithoutTunnel(): void {
    File::dump('.env', "WEBSERVER_PORT=8000\n");
    $this->mockShellExec([]);
    $this->mockPassthruNever();

    $output = $this->capture(static fn(): bool => tunnel_stop());

    $this->assertSame('', $output);
    $this->assertSame("WEBSERVER_PORT=8000\n", File::read('.env'));
  }

  /**
   * @param array<int, int> $exit_codes
   *   The exit code of each 'kill -0' check.
   */
  #[DataProvider('dataProviderTunnelStopStopsTunnel')]
  public function testTunnelStopStopsTunnel(array $exit_codes, int $expected_sleeps): void {
    File::dump('.logs/cloudflared.pid', "4242\n");
    File::dump('.env', "WEBSERVER_PORT=8000\nTUNNEL_URL=" . self::URL . "\n");
    $this->mockShellExec([self::PS => "cloudflared tunnel --url http://localhost:8000 --no-autoupdate\n"]);

    $responses = [['cmd' => 'kill 4242 >/dev/null 2>&1']];
    foreach ($exit_codes as $exit_code) {
      $responses[] = ['cmd' => 'kill -0 4242 >/dev/null 2>&1', 'result_code' => $exit_code];
    }

    // SIGKILL follows the fourth check.
    if (count($exit_codes) === 5) {
      array_splice($responses, 5, 0, [['cmd' => 'kill -9 4242 >/dev/null 2>&1']]);
    }

    $this->mockPassthruMultiple($responses);

    $sleeps = 0;
    $this->mockSleepCounted($sleeps);

    $output = $this->capture(function (): void {
      $this->assertTrue(tunnel_stop());
    });

    $this->assertStringContainsString('Stopping the Cloudflare quick tunnel.', $output);
    $this->assertStringContainsString('Tunnel stopped.', $output);
    $this->assertSame($expected_sleeps, $sleeps);
    $this->assertFileDoesNotExist('.logs/cloudflared.pid');
    $this->assertSame("WEBSERVER_PORT=8000\n", File::read('.env'));
  }

  public static function dataProviderTunnelStopStopsTunnel(): \Iterator {
    yield 'exits at once' => [[1], 0];
    yield 'exits after 1 second' => [[0, 1], 1];
    yield 'exits after 3 seconds' => [[0, 0, 0, 1], 3];
    yield 'exits after SIGKILL' => [[0, 0, 0, 0, 1], 4];
  }

  public function testTunnelStopKeepsTunnelThatDoesNotExit(): void {
    $env = "WEBSERVER_PORT=8000\nTUNNEL_URL=" . self::URL . "\n";
    File::dump('.logs/cloudflared.pid', "4242\n");
    File::dump('.env', $env);
    $this->mockShellExec([self::PS => "cloudflared tunnel --url http://localhost:8000 --no-autoupdate\n"]);

    $check = ['cmd' => 'kill -0 4242 >/dev/null 2>&1'];
    $this->mockPassthruMultiple([['cmd' => 'kill 4242 >/dev/null 2>&1'], $check, $check, $check, $check, ['cmd' => 'kill -9 4242 >/dev/null 2>&1'], $check]);
    $this->mockSleep();

    $output = $this->capture(function (): void {
      $this->assertFalse(tunnel_stop());
    });

    $this->assertStringContainsString('[FAIL] Unable to stop the tunnel. The site stays public while process 4242 runs.', $output);
    $this->assertStringNotContainsString('Tunnel stopped.', $output);
    $this->assertSame("4242\n", File::read('.logs/cloudflared.pid'));
    $this->assertSame($env, File::read('.env'));
  }

  /**
   * @param array<int, bool> $running
   *   Whether the process list holds the tunnel at each check after the kill.
   */
  #[DataProvider('dataProviderTunnelStopStopsTunnelOnWindows')]
  public function testTunnelStopStopsTunnelOnWindows(array $running, int $expected_sleeps): void {
    File::dump('.logs/cloudflared.pid', "4242\n");
    File::dump('.env', "WEBSERVER_PORT=8000\nTUNNEL_URL=" . self::URL . "\n");
    $this->mockWindows();

    // The first lookup is the PID check of tunnel_pid(), before the kill.
    $lookups = array_merge([TRUE], $running);
    $calls = 0;
    $this->mockShellExec([
      self::windowsProcessCommandCommand(4242) => static function () use ($lookups, &$calls): string {
        $output = $lookups[$calls] ?? throw new \RuntimeException('Unexpected process lookup.');
        $calls++;

        return $output ? self::windowsCommandLine('8000') : "\r\n";
      },
    ]);
    $this->mockPassthruMultiple(array_fill(0, count($running) === 5 ? 2 : 1, ['cmd' => 'taskkill /F /T /PID 4242 >NUL 2>&1']));
    $sleeps = 0;
    $this->mockSleepCounted($sleeps);

    $output = $this->capture(static fn(): bool => tunnel_stop());

    $this->assertStringContainsString('Tunnel stopped.', $output);
    $this->assertSame($expected_sleeps, $sleeps);
    $this->assertSame(count($lookups), $calls);
    $this->assertFileDoesNotExist('.logs/cloudflared.pid');
    $this->assertSame("WEBSERVER_PORT=8000\n", File::read('.env'));
  }

  public static function dataProviderTunnelStopStopsTunnelOnWindows(): \Iterator {
    yield 'exits at once' => [[FALSE], 0];
    yield 'exits after 1 second' => [[TRUE, FALSE], 1];
    yield 'exits after 3 seconds' => [[TRUE, TRUE, TRUE, FALSE], 3];
    yield 'exits after the second kill' => [[TRUE, TRUE, TRUE, TRUE, FALSE], 4];
  }

  public function testTunnelStopForgetsExitedTunnel(): void {
    File::dump('.logs/cloudflared.pid', "4242\n");
    File::dump('.env', 'TUNNEL_URL=' . self::URL . "\nOTHER=1\n");
    $this->mockShellExec([self::PS => '']);
    $this->mockPassthruNever();

    $output = $this->capture(static fn(): bool => tunnel_stop());

    $this->assertSame('', $output);
    $this->assertFileDoesNotExist('.logs/cloudflared.pid');
    $this->assertSame("OTHER=1\n", File::read('.env'));
  }

  #[DataProvider('dataProviderTunnelStopIgnoresInvalidPidFile')]
  public function testTunnelStopIgnoresInvalidPidFile(string $pid): void {
    File::dump('.logs/cloudflared.pid', $pid);
    $this->mockShellExec([]);
    $this->mockPassthruNever();

    $output = $this->capture(static fn(): bool => tunnel_stop());

    $this->assertSame('', $output);
    $this->assertFileDoesNotExist('.logs/cloudflared.pid');
  }

  public static function dataProviderTunnelStopIgnoresInvalidPidFile(): \Iterator {
    yield 'empty' => [''];
    yield 'not a number' => ['abc'];
    yield 'trailing text' => ["4242abc\n"];
    yield 'zero' => ["0\n"];
    yield 'negative' => ["-1\n"];
  }

  public function testTunnelStopKeepsUrlOfAnotherTunnel(): void {
    File::dump('.env', "TUNNEL_URL=https://example.ngrok.app\n");
    $this->mockShellExec([]);
    $this->mockPassthruNever();

    $this->capture(static fn(): bool => tunnel_stop());

    $this->assertSame("TUNNEL_URL=https://example.ngrok.app\n", File::read('.env'));
  }

  public function testTunnelWriteSettingsWithoutSettingsFile(): void {
    $output = $this->capture(static fn() => tunnel_write_settings('build/web/sites/default/settings.php'));

    $this->assertStringContainsString('build/web/sites/default/settings.php not found; skipping the tunnel settings.', $output);
    $this->assertFileDoesNotExist('build/web/sites/default/settings.php');
  }

  #[Group('posix')]
  public function testTunnelWriteSettingsAppendsOnce(): void {
    $file = 'build/web/sites/default/settings.php';
    File::dump($file, "<?php\n\n\$databases = [];\n");
    // The installer leaves the file read-only.
    chmod($file, 0444);

    $expected = <<<'PHP'
<?php

$databases = [];

# Cloudflare quick tunnel settings.
$settings['reverse_proxy'] = TRUE;
$settings['reverse_proxy_addresses'] = ['127.0.0.1', '::1'];
$settings['reverse_proxy_trusted_headers'] = \Symfony\Component\HttpFoundation\Request::HEADER_X_FORWARDED_FOR | \Symfony\Component\HttpFoundation\Request::HEADER_X_FORWARDED_PROTO;
$settings['trusted_host_patterns'][] = '^[a-z0-9-]+\.trycloudflare\.com$';
$settings['trusted_host_patterns'][] = '^localhost$';
$settings['trusted_host_patterns'][] = '^127\.0\.0\.1$';
$settings['trusted_host_patterns'][] = '^0\.0\.0\.0$';

PHP;

    $output = $this->capture(static fn() => tunnel_write_settings($file));

    $this->assertStringContainsString('Adding the tunnel settings to ' . $file . '.', $output);
    $this->assertStringContainsString('Tunnel settings added.', $output);
    $this->assertSame($expected, File::read($file));
    $this->assertSame(0644, fileperms($file) & 0777);

    $output = $this->capture(static fn() => tunnel_write_settings($file));

    $this->assertSame('', $output);
    $this->assertSame($expected, File::read($file));
  }

  #[DataProvider('dataProviderTunnelWriteSettingsFailure')]
  public function testTunnelWriteSettingsFailure(string $function, string $expected_message): void {
    $file = 'build/web/sites/default/settings.php';
    File::dump($file, "<?php\n");
    $this->mockFunction($function, fn(): false => FALSE);
    $this->mockQuit(1);

    $output = $this->capture(static fn() => tunnel_write_settings($file), 1);

    $this->assertStringContainsString(sprintf($expected_message, $file), $output);
  }

  public static function dataProviderTunnelWriteSettingsFailure(): \Iterator {
    yield 'reading the file' => ['file_get_contents', 'Unable to read %s.'];
    yield 'writing the file' => ['file_put_contents', 'Unable to write %s.'];
  }

  /**
   * @param array<int, string> $expected
   *   The commands expected to run.
   */
  #[DataProvider('dataProviderTunnelKill')]
  public function testTunnelKill(bool $windows, int $pid, array $expected): void {
    $this->mockWindows($windows);
    $commands = [];
    $this->mockFunction('passthru', function (string $command) use (&$commands): void {
      $commands[] = $command;
    });

    tunnel_kill($pid);

    $this->assertSame($expected, $commands);
  }

  public static function dataProviderTunnelKill(): \Iterator {
    yield 'process' => [FALSE, 4242, ['kill 4242 >/dev/null 2>&1']];
    // 'kill' signals a process group for 0 and negative IDs.
    yield 'zero' => [FALSE, 0, []];
    yield 'negative' => [FALSE, -1, []];
    // The PID is that of the 'cmd.exe' that runs 'cloudflared'.
    yield 'windows, process tree' => [TRUE, 4242, ['taskkill /F /T /PID 4242 >NUL 2>&1']];
    yield 'windows, zero' => [TRUE, 0, []];
  }

  protected static function banner(string $url): string {
    return implode("\n", [
      '2026-10-08T00:00:00Z INF Requesting new quick Tunnel on trycloudflare.com...',
      '2026-10-08T00:00:01Z INF |  Your quick Tunnel has been created! Visit it at (it may take some time to be reachable):  |',
      '2026-10-08T00:00:01Z INF |  ' . $url . '  |',
    ]) . "\n";
  }

  /**
   * @param array<string, string|\Closure|null> $outputs
   *   Output keyed by command. A closure is called for its output. Any other
   *   command fails the test.
   * @param string|null $log
   *   Log content written when the tunnel is launched, the way 'cloudflared'
   *   prints its banner.
   * @param string $launch
   *   The command that launches the tunnel.
   */
  protected function mockShellExec(array $outputs, ?string $log = NULL, string $launch = self::LAUNCH): void {
    if ($log !== NULL) {
      $launch_output = $outputs[$launch] ?? NULL;
      $outputs[$launch] = static function () use ($launch_output, $log): ?string {
        File::dump('.logs/cloudflared.log', $log);

        return $launch_output instanceof \Closure ? $launch_output() : $launch_output;
      };
    }

    $this->mockShellExecOutputs($outputs);
  }

  /**
   * Build the command that launches the tunnel on Windows.
   */
  protected static function windowsLaunch(): string {
    return self::windowsProcessCreateCommand('"' . self::WINDOWS_CLOUDFLARED . '" tunnel --url "http://localhost:8000" --no-autoupdate', '.logs/cloudflared.log', File::cwd());
  }

  /**
   * Build the command line that Windows reports for a tunnel process.
   */
  protected static function windowsCommandLine(string $port): string {
    return sprintf('cmd.exe /c ""%s" tunnel --url "http://localhost:%s" --no-autoupdate >".logs/cloudflared.log" 2>&1"' . "\r\n", self::WINDOWS_CLOUDFLARED, $port);
  }

  /**
   * @param int $count
   *   Populated by reference with the number of calls.
   * @param array<int, string> $logs
   *   Log content written by call number, the way 'cloudflared' prints its
   *   banner while the command waits.
   */
  protected function mockSleepCounted(int &$count, array $logs = []): void {
    $this->mockFunction('sleep', function () use (&$count, $logs): int {
      $count++;

      if (isset($logs[$count])) {
        File::dump('.logs/cloudflared.log', $logs[$count]);
      }

      return 0;
    });
  }

}
