<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tooling\Tests\Unit;

use function DrevOps\Eddy\Tooling\site_db_file;
use function DrevOps\Eddy\Tooling\site_install_marker;
use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
final class ProvisionTest extends UnitTestCase {

  protected function setUp(): void {
    parent::setUp();
    self::envUnset('CLOUDFLARE_TUNNEL');
    // The lock file goes into the logs directory of the working directory.
    chdir(self::$tmp);
    self::envUnset('DRUPAL_PROFILE');
  }

  protected static function drushPrefix(string $cwd): string {
    return 'build/vendor/bin/drush -r ' . self::shellQuote($cwd . '/build/web') . ' -y ';
  }

  /**
   * @return array<int, array{cmd: string, output?: string}>
   *   The drush commands of a provision into a new database, in order.
   */
  protected static function drushCommands(string $prefix, string $db_file, string $site_url, string $drush_version = '13.8.0', string $uli_options = ' --no-browser', string $extension_name = 'test_extension', string $profile = 'standard'): array {
    return [
      ['cmd' => $prefix . sprintf('site-install %s -y --db-url=%s --account-name=admin install_configure_form.enable_update_status_module=NULL install_configure_form.enable_update_status_emails=NULL', self::shellQuote($profile), self::shellQuote('sqlite://localhost/../' . basename($db_file)))],
      ['cmd' => $prefix . 'status'],
      ['cmd' => $prefix . 'pm:enable ' . self::shellQuote($extension_name)],
      ['cmd' => $prefix . 'cr'],
      ['cmd' => $prefix . 'status --field=drush-version', 'output' => $drush_version],
      ['cmd' => $prefix . sprintf('uli -l %s', self::shellQuote($site_url)) . $uli_options, 'output' => $site_url . '/user/reset/1/abc/login'],
    ];
  }

  /**
   * @return array<int, string>
   *   The '[TASK]' and '[ OK ]' lines of the output, in order.
   */
  protected static function statusLines(string $output): array {
    preg_match_all('/^\[(?:TASK| OK )\] .*$/m', $output, $matches);

    return $matches[0];
  }

  /**
   * @return array<int, string>
   *   The lines that name a command wrapper's command list, in order.
   */
  protected static function hintLines(string $output): array {
    preg_match_all('/^Run `.*$/m', $output, $matches);

    return $matches[0];
  }

  #[DataProvider('dataProviderProvisionSuccess')]
  public function testProvisionSuccess(array $env, string $extension_type, bool $db_exists, array $suggested, ?array $locked_types, array $expected_enabled, bool $has_ahoy, bool $has_makefile): void {
    self::envSetMultiple($env);

    $expected_host = $env['WEBSERVER_HOST'] ?? 'localhost';
    $expected_port = $env['WEBSERVER_PORT'] ?? '8000';
    $drupal_profile = $env['DRUPAL_PROFILE'] ?? 'standard';

    $extension_name = 'test_extension';
    $info_content = $extension_type === 'theme' ? "name: Test\ntype: theme\n" : "name: Test\ntype: module\n";
    $cwd = self::$tmp . '/provision_' . uniqid();
    File::mkdir($cwd . '/build/web', 0755);

    $this->mockFunction('getcwd', fn(): string => $cwd);

    $this->mockFunction('glob', fn(): array => [$extension_name . '.info.yml']);

    $composer_json = json_encode(['suggest' => $suggested], JSON_THROW_ON_ERROR);
    $composer_lock = $locked_types === NULL ? '' : json_encode(['packages' => array_map(static fn(string $name, string $type): array => ['name' => $name, 'type' => $type], array_keys($locked_types), $locked_types)], JSON_THROW_ON_ERROR);
    $file_get_contents_calls = 0;
    $this->mockFunction('file_get_contents', function (string $file) use (&$file_get_contents_calls, $info_content, $composer_json, $composer_lock): string {
      $file_get_contents_calls++;
      if (str_ends_with($file, '.info.yml')) {
        return $info_content;
      }
      if ($file === 'composer.json') {
        return $composer_json;
      }
      if ($file === 'build/composer.lock') {
        return $composer_lock;
      }
      // The cache pre-warm fetches the site over HTTP.
      if (str_starts_with($file, 'http://')) {
        return '<html></html>';
      }
      return '';
    });

    $db_file = site_db_file($extension_name);
    $this->mockIsFile([
      $db_file => $db_exists,
      $extension_name . '.info.yml' => TRUE,
      'composer.json' => TRUE,
      'build/composer.lock' => $locked_types !== NULL,
      '.env' => FALSE,
      '.ahoy.yml' => $has_ahoy,
      'Makefile' => $has_makefile,
    ]);

    $db_removed = FALSE;
    $this->mockFunction('unlink', function (string $path) use ($db_file, &$db_removed): bool {
      if ($path !== $db_file) {
        return \unlink($path);
      }

      $db_removed = TRUE;

      return TRUE;
    });

    $prefix = self::drushPrefix($cwd);
    $passthru_responses = [];

    $passthru_responses[] = ['cmd' => $prefix . sprintf('site-install %s -y --db-url=%s --account-name=admin install_configure_form.enable_update_status_module=NULL install_configure_form.enable_update_status_emails=NULL', escapeshellarg($drupal_profile), escapeshellarg('sqlite://localhost/../' . basename($db_file)))];

    $passthru_responses[] = ['cmd' => $prefix . 'status'];

    if ($extension_type === 'theme') {
      $passthru_responses[] = ['cmd' => $prefix . 'theme:enable ' . escapeshellarg($extension_name)];
    }
    else {
      $passthru_responses[] = ['cmd' => $prefix . 'pm:enable ' . escapeshellarg($extension_name)];
    }

    $passthru_responses[] = ['cmd' => $prefix . 'cr'];

    foreach ($expected_enabled as $name => $drush_command) {
      $passthru_responses[] = ['cmd' => $prefix . $drush_command . ' ' . escapeshellarg($name)];
    }

    $sdc_devel = isset($locked_types['drupal/sdc_devel']);

    if ($sdc_devel) {
      $passthru_responses[] = ['cmd' => $prefix . 'pm:enable sdc_devel'];
    }

    $site_url = sprintf('http://%s:%s', $expected_host, $expected_port);
    $passthru_responses[] = ['cmd' => $prefix . 'status --field=drush-version', 'output' => '13.8.0'];
    $passthru_responses[] = ['cmd' => $prefix . sprintf('uli -l %s --no-browser', escapeshellarg($site_url)), 'output' => $site_url . '/user/reset/1/abc/login'];

    $this->mockPassthruMultiple($passthru_responses);

    $output = $this->runCommand('eddy-provision');

    $this->assertSame($db_exists, $db_removed, 'An existing database is removed before the install.');
    $this->assertStringContainsString('PROVISION', $output);
    $this->assertSame([
      '[TASK] Installing Drupal into SQLite database ' . $db_file . '.',
      '[ OK ] Drupal installed.',
      '[TASK] Enabling extension ' . $extension_name . '.',
      '[ OK ] Extension enabled.',
      '[TASK] Clearing caches.',
      '[ OK ] Caches cleared.',
      '[TASK] Enabling suggested extensions, if any.',
      '[ OK ] Suggested extensions enabled.',
      ...($sdc_devel ? ['[TASK] Enabling sdc_devel for Single Directory Component validation.', '[ OK ] sdc_devel enabled.'] : []),
      '[TASK] Pre-warming caches.',
      '[ OK ] Caches pre-warmed.',
      '[TASK] Linking browser test output into .logs/browser_output.',
      '[ OK ] Browser test output linked.',
    ], self::statusLines($output), 'Every step must report its outcome before the next one starts.');
    $this->assertStringContainsString('PROVISION COMPLETE', $output);
    $this->assertStringContainsString('http://' . $expected_host . ':' . $expected_port, $output);
    $this->assertStringNotContainsString('does not answer', $output);
    $this->assertStringNotContainsString('tunnel settings', $output);

    $browser_output_link = $cwd . '/build/web/sites/simpletest/browser_output';
    $this->assertTrue(is_link($browser_output_link));
    $this->assertSame(self::slashPath($cwd . '/.logs/browser_output'), self::slashPath((string) readlink($browser_output_link)));

    $expected_hints = [];

    if ($has_ahoy) {
      $expected_hints[] = 'Run `ahoy` to see available commands.';
    }

    if ($has_makefile) {
      $expected_hints[] = 'Run `make help` to see available commands.';
    }

    $this->assertSame($expected_hints, self::hintLines($output));
  }

  public static function dataProviderProvisionSuccess(): \Iterator {
    yield 'module, fresh install, no suggestions, no helpers' => [
      'env' => [],
      'extension_type' => 'module',
      'db_exists' => FALSE,
      'suggested' => [],
      'locked_types' => NULL,
      'expected_enabled' => [],
      'has_ahoy' => FALSE,
      'has_makefile' => FALSE,
    ];
    yield 'module, existing DB, with suggestions, ahoy and make' => [
      'env' => [],
      'extension_type' => 'module',
      'db_exists' => TRUE,
      'suggested' => ['drupal/token' => 'Provides token support', 'drupal/pathauto' => 'Provides path aliases'],
      'locked_types' => ['drupal/token' => 'drupal-module', 'drupal/pathauto' => 'drupal-module'],
      'expected_enabled' => ['token' => 'pm:enable', 'pathauto' => 'pm:enable'],
      'has_ahoy' => TRUE,
      'has_makefile' => TRUE,
    ];
    yield 'theme, fresh install, no suggestions, ahoy only' => [
      'env' => [],
      'extension_type' => 'theme',
      'db_exists' => FALSE,
      'suggested' => [],
      'locked_types' => NULL,
      'expected_enabled' => [],
      'has_ahoy' => TRUE,
      'has_makefile' => FALSE,
    ];
    yield 'module, custom profile and port' => [
      'env' => ['DRUPAL_PROFILE' => 'minimal', 'WEBSERVER_PORT' => '9000', 'WEBSERVER_HOST' => '0.0.0.0'],
      'extension_type' => 'module',
      'db_exists' => FALSE,
      'suggested' => [],
      'locked_types' => NULL,
      'expected_enabled' => [],
      'has_ahoy' => FALSE,
      'has_makefile' => TRUE,
    ];
    yield 'module with non-drupal suggestions filtered out' => [
      'env' => [],
      'extension_type' => 'module',
      'db_exists' => FALSE,
      'suggested' => ['drupal/token' => 'Token support', 'ext-json' => 'JSON extension', 'drupal/views_bulk_operations' => 'VBO'],
      'locked_types' => ['drupal/token' => 'drupal-module', 'drupal/views_bulk_operations' => 'drupal-module'],
      'expected_enabled' => ['token' => 'pm:enable', 'views_bulk_operations' => 'pm:enable'],
      'has_ahoy' => FALSE,
      'has_makefile' => FALSE,
    ];
    yield 'module with drupal suggestion containing colon' => [
      'env' => [],
      'extension_type' => 'module',
      'db_exists' => FALSE,
      'suggested' => ['drupal/token:^2.0' => 'Token support with version constraint'],
      'locked_types' => ['drupal/token' => 'drupal-module'],
      'expected_enabled' => ['token' => 'pm:enable'],
      'has_ahoy' => FALSE,
      'has_makefile' => FALSE,
    ];
    yield 'module with a suggested theme and module' => [
      'env' => [],
      'extension_type' => 'module',
      'db_exists' => FALSE,
      'suggested' => ['drupal/gin' => 'Admin theme', 'drupal/token' => 'Token support'],
      'locked_types' => ['drupal/gin' => 'drupal-theme', 'drupal/gin_toolbar' => 'drupal-module', 'drupal/token' => 'drupal-module'],
      'expected_enabled' => ['gin' => 'theme:enable', 'token' => 'pm:enable'],
      'has_ahoy' => FALSE,
      'has_makefile' => FALSE,
    ];
    yield 'theme with a suggested theme' => [
      'env' => [],
      'extension_type' => 'theme',
      'db_exists' => FALSE,
      'suggested' => ['drupal/bootstrap5' => 'Base theme'],
      'locked_types' => ['drupal/bootstrap5' => 'drupal-theme'],
      'expected_enabled' => ['bootstrap5' => 'theme:enable'],
      'has_ahoy' => FALSE,
      'has_makefile' => FALSE,
    ];
    yield 'module with a suggested theme containing colon' => [
      'env' => [],
      'extension_type' => 'module',
      'db_exists' => FALSE,
      'suggested' => ['drupal/bootstrap5:^4' => 'Theme with version constraint'],
      'locked_types' => ['drupal/bootstrap5' => 'drupal-theme'],
      'expected_enabled' => ['bootstrap5' => 'theme:enable'],
      'has_ahoy' => FALSE,
      'has_makefile' => FALSE,
    ];
    yield 'module with a suggested custom theme' => [
      'env' => [],
      'extension_type' => 'module',
      'db_exists' => FALSE,
      'suggested' => ['drupal/custom_theme' => 'Custom theme from a VCS repository'],
      'locked_types' => ['drupal/custom_theme' => 'drupal-custom-theme'],
      'expected_enabled' => ['custom_theme' => 'theme:enable'],
      'has_ahoy' => FALSE,
      'has_makefile' => FALSE,
    ];
    yield 'module with a suggestion missing from the lock file' => [
      'env' => [],
      'extension_type' => 'module',
      'db_exists' => FALSE,
      'suggested' => ['drupal/token' => 'Token support'],
      'locked_types' => ['drupal/pathauto' => 'drupal-module'],
      'expected_enabled' => ['token' => 'pm:enable'],
      'has_ahoy' => FALSE,
      'has_makefile' => FALSE,
    ];
    yield 'module with sdc_devel in the build' => [
      'env' => [],
      'extension_type' => 'module',
      'db_exists' => FALSE,
      'suggested' => [],
      'locked_types' => ['drupal/sdc_devel' => 'drupal-module'],
      'expected_enabled' => [],
      'has_ahoy' => FALSE,
      'has_makefile' => FALSE,
    ];
    yield 'theme with sdc_devel and a suggestion in the build' => [
      'env' => [],
      'extension_type' => 'theme',
      'db_exists' => FALSE,
      'suggested' => ['drupal/token' => 'Token support'],
      'locked_types' => ['drupal/token' => 'drupal-module', 'drupal/sdc_devel' => 'drupal-module'],
      'expected_enabled' => ['token' => 'pm:enable'],
      'has_ahoy' => FALSE,
      'has_makefile' => FALSE,
    ];
    yield 'module with suggestions and no lock file' => [
      'env' => [],
      'extension_type' => 'module',
      'db_exists' => FALSE,
      'suggested' => ['drupal/token' => 'Token support', 'drupal/gin' => 'Admin theme'],
      'locked_types' => NULL,
      'expected_enabled' => ['token' => 'pm:enable', 'gin' => 'pm:enable'],
      'has_ahoy' => FALSE,
      'has_makefile' => FALSE,
    ];
  }

  /**
   * @param array<int, string> $expected_present
   *   The strings the output contains.
   * @param array<int, string> $expected_absent
   *   The strings the output does not contain.
   */
  #[DataProvider('dataProviderProvisionReadsDotenv')]
  public function testProvisionReadsDotenv(string $dotenv, string $site_url, string $expected_profile, array $expected_present, array $expected_absent): void {
    $extension_name = 'test_extension';
    $info_content = "name: Test\ntype: module\n";

    $this->mockFunction('getcwd', fn(): string => self::PROJECT_ROOT);
    $this->mockFunction('glob', fn(): array => [$extension_name . '.info.yml']);

    $this->mockFunction('file_get_contents', function (string $file) use ($info_content, $dotenv): string {
      if (str_ends_with($file, '.info.yml')) {
        return $info_content;
      }
      if ($file === '.env') {
        return $dotenv;
      }
      if ($file === 'composer.json') {
        return json_encode(['suggest' => []], JSON_THROW_ON_ERROR);
      }
      if (str_starts_with($file, 'http://')) {
        return '<html></html>';
      }

      return '';
    });

    $this->mockIsFile([site_db_file($extension_name) => FALSE, $extension_name . '.info.yml' => TRUE, 'composer.json' => TRUE, '.env' => TRUE]);

    $this->mockInstallMarker($extension_name);

    $prefix = self::drushPrefix(self::PROJECT_ROOT);
    $db_file = site_db_file($extension_name);
    $this->mockPassthruMultiple(self::drushCommands($prefix, $db_file, $site_url, profile: $expected_profile));

    $output = $this->runCommand('eddy-provision');

    foreach ($expected_present as $expected) {
      $this->assertStringContainsString($expected, $output);
    }

    foreach ($expected_absent as $unexpected) {
      $this->assertStringNotContainsString($unexpected, $output);
    }
  }

  public static function dataProviderProvisionReadsDotenv(): \Iterator {
    yield 'port from .env' => ["WEBSERVER_PORT=8123\n", 'http://localhost:8123', 'standard', ['http://localhost:8123'], []];
    // The pre-warm still hits the local host:port, but the login link and the
    // completion banner report the public tunnel URL.
    yield 'tunnel URL from .env' => [
      "WEBSERVER_PORT=8000\nTUNNEL_URL=https://abc.trycloudflare.com\n",
      'https://abc.trycloudflare.com',
      'standard',
      ['Site URL:            https://abc.trycloudflare.com'],
      ['Site URL:            http://'],
    ];
    yield 'profile from .env' => ["DRUPAL_PROFILE=minimal\n", 'http://localhost:8000', 'minimal', ['PROVISION COMPLETE'], []];
  }

  #[DataProvider('dataProviderProvisionLoginLinkOptions')]
  public function testProvisionLoginLinkOptions(string $drush_version, string $expected_options): void {
    $extension_name = 'test_extension';
    $site_url = 'http://localhost:8000';

    $this->mockFunction('getcwd', fn(): string => self::PROJECT_ROOT);
    $this->mockFunction('glob', fn(): array => [$extension_name . '.info.yml']);

    $this->mockFunction('file_get_contents', function (string $file): string {
      if (str_ends_with($file, '.info.yml')) {
        return "name: Test\ntype: module\n";
      }
      if ($file === 'composer.json') {
        return json_encode(['suggest' => []], JSON_THROW_ON_ERROR);
      }
      if (str_starts_with($file, 'http://')) {
        return '<html></html>';
      }

      return '';
    });

    $this->mockIsFile([site_db_file($extension_name) => FALSE, $extension_name . '.info.yml' => TRUE, 'composer.json' => TRUE, '.env' => FALSE]);

    $this->mockInstallMarker($extension_name);

    $prefix = self::drushPrefix(self::PROJECT_ROOT);
    $db_file = site_db_file($extension_name);
    $this->mockPassthruMultiple(self::drushCommands($prefix, $db_file, $site_url, $drush_version . "\n", $expected_options));

    $output = $this->runCommand('eddy-provision');

    $this->assertStringContainsString('One-time login link: ' . $site_url . '/user/reset/1/abc/login', $output);
  }

  #[DataProvider('dataProviderProvisionWithoutWebserver')]
  public function testProvisionWithoutWebserver(string $dotenv, string $site_url): void {
    $extension_name = 'test_extension';
    $requested_urls = [];

    $this->mockFunction('getcwd', fn(): string => self::PROJECT_ROOT);
    $this->mockFunction('glob', fn(): array => [$extension_name . '.info.yml']);

    $this->mockFunction('file_get_contents', function (string $file) use (&$requested_urls, $dotenv): string|false {
      if (str_ends_with($file, '.info.yml')) {
        return "name: Test\ntype: module\n";
      }
      if ($file === '.env') {
        return $dotenv;
      }
      if ($file === 'composer.json') {
        return json_encode(['suggest' => []], JSON_THROW_ON_ERROR);
      }
      // An HTTP read fails as a refused connection does.
      if (str_starts_with($file, 'http://')) {
        $requested_urls[] = $file;

        return FALSE;
      }

      return '';
    });

    $this->mockIsFile([site_db_file($extension_name) => FALSE, $extension_name . '.info.yml' => TRUE, 'composer.json' => TRUE, '.env' => $dotenv !== '']);

    $this->mockInstallMarker($extension_name);

    $prefix = self::drushPrefix(self::PROJECT_ROOT);
    $this->mockPassthruMultiple(self::drushCommands($prefix, site_db_file($extension_name), $site_url));

    $output = $this->runCommand('eddy-provision');

    $this->assertSame(['http://localhost:8000'], $requested_urls, 'The server is requested once, on the local address.');
    $this->assertContains('[ OK ] Skipped pre-warming caches: the development server does not answer on http://localhost:8000.', self::statusLines($output));
    $this->assertNotContains('[ OK ] Caches pre-warmed.', self::statusLines($output));
    $this->assertStringContainsString('PROVISION COMPLETE', $output);
    $this->assertStringContainsString('Site URL:            ' . $site_url . "\n", $output);
    $this->assertStringContainsString('One-time login link: ' . $site_url . '/user/reset/1/abc/login' . "\n", $output);
    $this->assertStringContainsString('[INFO] The development server does not answer on http://localhost:8000. Run start before you open the links above.', $output);
  }

  public static function dataProviderProvisionWithoutWebserver(): \Iterator {
    yield 'local site' => ['', 'http://localhost:8000'];
    yield 'site behind a tunnel' => ["TUNNEL_URL=https://abc.trycloudflare.com\n", 'https://abc.trycloudflare.com'];
  }

  public function testProvisionCountsAnyResponseAsAnswering(): void {
    $extension_name = 'test_extension';
    $contexts = [];

    $this->mockFunction('getcwd', fn(): string => self::PROJECT_ROOT);
    $this->mockFunction('glob', fn(): array => [$extension_name . '.info.yml']);

    $this->mockFunction('file_get_contents', function (string $file, bool $use_include_path = FALSE, mixed $context = NULL) use (&$contexts): string {
      if (str_ends_with($file, '.info.yml')) {
        return "name: Test\ntype: module\n";
      }
      if ($file === 'composer.json') {
        return json_encode(['suggest' => []], JSON_THROW_ON_ERROR);
      }
      if (str_starts_with($file, 'http://')) {
        $contexts[] = is_resource($context) ? stream_context_get_options($context) : [];

        return 'Internal Server Error';
      }

      return '';
    });

    $this->mockIsFile([site_db_file($extension_name) => FALSE, $extension_name . '.info.yml' => TRUE, 'composer.json' => TRUE, '.env' => FALSE]);

    $this->mockInstallMarker($extension_name);

    $prefix = self::drushPrefix(self::PROJECT_ROOT);
    $this->mockPassthruMultiple(self::drushCommands($prefix, site_db_file($extension_name), 'http://localhost:8000'));

    $output = $this->runCommand('eddy-provision');

    $this->assertSame([['http' => ['ignore_errors' => TRUE]]], $contexts, 'An error status is a response, so the request reads it rather than failing.');
    $this->assertContains('[ OK ] Caches pre-warmed.', self::statusLines($output));
    $this->assertStringNotContainsString('does not answer', $output);
  }

  public function testProvisionKeepsMarkerWhenInstallFails(): void {
    $extension_name = 'test_extension';
    $cwd = self::$tmp . '/provision_fails_' . uniqid();
    File::mkdir($cwd . '/build');
    File::dump($cwd . '/' . $extension_name . '.info.yml', "name: Test\ntype: module\n");
    chdir($cwd);
    $this->mockFunction('getcwd', fn(): string => $cwd);

    $install = self::drushCommands(self::drushPrefix($cwd), site_db_file($extension_name), 'http://localhost:8000')[0];
    $this->mockPassthruMultiple([['result_code' => 1] + $install]);
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-provision', 1);

    $this->assertStringNotContainsString('Drupal installed.', $output);
    $this->assertTrue(File::exists(site_install_marker($extension_name)), 'A failed install keeps its marker.');
  }

  public function testProvisionFailsWhenMarkerIsNotRemoved(): void {
    $extension_name = 'test_extension';
    $cwd = self::$tmp . '/provision_marker_' . uniqid();
    File::mkdir($cwd . '/build');
    File::dump($cwd . '/' . $extension_name . '.info.yml', "name: Test\ntype: module\n");
    chdir($cwd);
    $this->mockFunction('getcwd', fn(): string => $cwd);
    $this->mockFunction('unlink', fn(string $path): bool => $path === site_install_marker($extension_name) ? FALSE : \unlink($path));

    $this->mockPassthruMultiple([self::drushCommands(self::drushPrefix($cwd), site_db_file($extension_name), 'http://localhost:8000')[0]]);
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-provision', 1);

    $this->assertStringContainsString('Failed to remove ' . site_install_marker($extension_name) . '.', $output);
    $this->assertStringNotContainsString('Drupal installed.', $output);
  }

  public function testProvisionFailsWhenTunnelDoesNotExit(): void {
    $db_file = $this->createInstalledSite();
    File::dump('.logs/cloudflared.pid', "4141\n");

    $this->mockShellExecOutputs(['ps -p 4141 -o command= 2>/dev/null' => "cloudflared tunnel --url http://localhost:8000 --no-autoupdate\n"]);
    $check = ['cmd' => 'kill -0 4141 >/dev/null 2>&1'];
    $this->mockPassthruMultiple([['cmd' => 'kill 4141 >/dev/null 2>&1'], $check, $check, $check, $check, ['cmd' => 'kill -9 4141 >/dev/null 2>&1'], $check]);
    $this->mockSleep();
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-provision', 1);

    $this->assertStringContainsString('[FAIL] Unable to stop the tunnel.', $output);
    $this->assertFileExists($db_file, 'The site stays installed while the tunnel is open.');
    $this->assertFileExists('.logs/cloudflared.pid');
  }

  public function testProvisionFailsDuringAnotherProvision(): void {
    $db_file = $this->createInstalledSite();
    File::mkdir('.logs');
    $lock = fopen('.logs/provision.lock', 'c');
    $this->assertNotFalse($lock);
    $this->assertTrue(flock($lock, LOCK_EX));
    $this->mockPassthruNever();
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-provision', 1);
    fclose($lock);

    $this->assertStringContainsString('[FAIL] Another provision or start of this project is running.', $output);
    $this->assertFileExists($db_file);
  }

  /**
   * Create a project with a site database and change into it.
   *
   * @return string
   *   The path to the database.
   */
  protected function createInstalledSite(): string {
    $cwd = self::$tmp . '/provision_installed_' . uniqid();
    File::dump($cwd . '/test_extension.info.yml', "name: Test\ntype: module\n");
    File::dump($cwd . '/build/site_test_extension.sqlite', 'data');
    chdir($cwd);
    $this->mockFunction('getcwd', fn(): string => $cwd);

    return $cwd . '/build/site_test_extension.sqlite';
  }

  /**
   * Mock the marker of an unfinished install in the fake project root.
   */
  protected function mockInstallMarker(string $extension_name): void {
    $marker = site_install_marker($extension_name);
    $this->mockFunction('file_put_contents', fn(string $path, string $content, int $flags = 0): int|false => $path === $marker ? 0 : \file_put_contents($path, $content, $flags));
    $this->mockFunction('unlink', fn(string $path): bool => $path === $marker || \unlink($path));
  }

  /**
   * A database file that stays would keep its owner and its data, since Drush
   * installs into a file that it finds.
   */
  #[DataProvider('dataProviderProvisionFailsWhenDatabaseIsNotRemoved')]
  public function testProvisionFailsWhenDatabaseIsNotRemoved(bool $is_file, bool $is_link): void {
    $extension_name = 'test_extension';

    $this->mockFunction('getcwd', fn(): string => self::PROJECT_ROOT);
    $db_file = site_db_file($extension_name);
    $this->assertStringStartsWith(self::PROJECT_ROOT . '/build/', $db_file, 'The path must come from the mocked working directory.');
    $this->mockFunction('glob', fn(): array => [$extension_name . '.info.yml']);
    $this->mockFunction('file_get_contents', fn(string $file): string => str_ends_with($file, '.info.yml') ? "name: Test\ntype: module\n" : '');
    $this->mockIsFile([$db_file => $is_file, $extension_name . '.info.yml' => TRUE, 'composer.json' => TRUE, '.env' => FALSE]);
    $this->mockFunction('is_link', fn(string $path): bool => $path === $db_file ? $is_link : \is_link($path));
    $this->mockFunction('unlink', fn(string $path): bool => $path === $db_file ? FALSE : \unlink($path));
    $this->mockPassthruMultiple([]);
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-provision', 1);

    $this->assertStringContainsString('Failed to remove the SQLite database ' . $db_file . '.', $output);
    $this->assertStringNotContainsString('Drupal installed.', $output);
  }

  public static function dataProviderProvisionFailsWhenDatabaseIsNotRemoved(): \Iterator {
    yield 'file' => [TRUE, FALSE];
    yield 'link' => [FALSE, TRUE];
  }

  public static function dataProviderProvisionLoginLinkOptions(): \Iterator {
    yield 'Drush 12' => ['12.5.3', ' --no-browser'];
    yield 'Drush 13' => ['13.8.0', ' --no-browser'];
    yield 'Drush 14' => ['14.0.0', ''];
    yield 'Drush 14 development branch' => ['14.x-dev', ''];
  }

  /**
   * @param bool $served
   *   Whether the project's webserver listens on the port.
   * @param bool $running
   *   Whether a tunnel runs before the provision.
   * @param bool $answers
   *   Whether the port accepts a connection. Without it, the ownership check
   *   runs on a host that has nothing to compare.
   */
  #[DataProvider('dataProviderProvisionOpensTunnelAfterInstall')]
  public function testProvisionOpensTunnelAfterInstall(bool $served, bool $running, bool $answers = TRUE): void {
    self::envSet('CLOUDFLARE_TUNNEL', '1');

    $extension_name = 'test_extension';
    $cwd = self::$tmp . '/provision_tunnel_' . uniqid();
    $settings_file = $cwd . '/build/web/sites/default/settings.php';
    File::dump($settings_file, "<?php\n");
    chdir($cwd);

    if ($running) {
      File::dump('.logs/cloudflared.pid', "4141\n");
    }

    $this->mockFunction('getcwd', fn(): string => $cwd);
    $this->mockFunction('glob', fn(): array => [$extension_name . '.info.yml']);

    $this->mockFunction('file_get_contents', function (string $file) use ($answers): string|false {
      if (str_ends_with($file, '.info.yml')) {
        return "name: Test\ntype: module\n";
      }
      if ($file === 'composer.json') {
        return json_encode(['suggest' => []], JSON_THROW_ON_ERROR);
      }
      if (str_starts_with($file, 'http://')) {
        return $answers ? '<html></html>' : FALSE;
      }

      return (string) \file_get_contents($file);
    });

    // '.env' is a real file, so the provision reads back the URL it writes.
    $this->mockIsFile([site_db_file($extension_name) => FALSE, $extension_name . '.info.yml' => TRUE, 'composer.json' => TRUE, '/proc/net/tcp' => FALSE]);

    $tunnel_url = 'https://seasonal-deck-organisms-sf.trycloudflare.com';
    $this->mockCommandPaths(['cloudflared' => '/usr/bin/cloudflared'] + ($answers ? ['lsof' => '/usr/bin/lsof'] : []));
    $this->mockSleep();
    $this->mockPortListeners('8000', $served ? [1234 => self::webserverCommandLine($cwd)] : [], [
      'ps -p 4141 -o command= 2>/dev/null' => "cloudflared tunnel --url http://localhost:8000 --no-autoupdate\n",
      "nohup cloudflared tunnel --url 'http://localhost:8000' --no-autoupdate >'.logs/cloudflared.log' 2>&1 & echo \$!" => function () use ($tunnel_url): string {
        File::dump('.logs/cloudflared.log', 'INF |  ' . $tunnel_url . '  |' . "\n");

        return "4242\n";
      },
    ]);

    // The calls are asserted in order: a running tunnel closes before the
    // install.
    $stop = $running ? [['cmd' => 'kill 4141 >/dev/null 2>&1'], ['cmd' => 'kill -0 4141 >/dev/null 2>&1', 'result_code' => 1]] : [];
    $site_url = $served ? $tunnel_url : 'http://localhost:8000';
    $this->mockPassthruMultiple(array_merge($stop, self::drushCommands(self::drushPrefix($cwd), site_db_file($extension_name), $site_url)));

    $output = $this->runCommand('eddy-provision');

    $this->assertStringContainsString('Adding the tunnel settings to build/web/sites/default/settings.php.', $output);
    $this->assertStringContainsString("# Cloudflare quick tunnel settings.\n\$settings['reverse_proxy'] = TRUE;", File::read($settings_file));
    $this->assertSame($running, str_contains($output, 'Tunnel stopped.'));
    $this->assertFalse(File::exists(site_install_marker($extension_name)), 'A finished install leaves no marker.');
    $this->assertSame($served, str_contains($output, 'Tunnel started at ' . $tunnel_url . '.'));

    if ($served) {
      $this->assertGreaterThan(strpos($output, 'Tunnel settings added.'), strpos($output, 'Tunnel started at'), 'The tunnel opens once Drupal has its settings.');
    }
  }

  public static function dataProviderProvisionOpensTunnelAfterInstall(): \Iterator {
    yield 'webserver running' => [TRUE, FALSE];
    yield 'webserver and tunnel running' => [TRUE, TRUE];
    yield 'no webserver' => [FALSE, FALSE];
    yield 'tunnel without a webserver' => [FALSE, TRUE];
    yield 'closed port on a host without lsof and a socket table' => [FALSE, FALSE, FALSE];
  }

}
