<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tooling\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
final class AssembleTest extends UnitTestCase {

  /**
   * Versions listed for 'drupal/recommended-project'.
   */
  protected const array RELEASES = ['12.0.x-dev', '12.0.0-beta1', '12.0.0-alpha1', '11.x-dev', '11.5.0-beta1', '11.4.x-dev', '11.4.8', '11.4.0', '11.1.x-dev', '11.1.10', '11.1.0', '10.6.x-dev', '10.6.18', '10.6.0'];

  /**
   * @var array<int, string>
   */
  protected array $capturedBuildComposerJson = [];

  /**
   * Names of the items symlinked into the extension directory.
   *
   * @var array<int, string>
   */
  protected array $symlinkedItems = [];

  /**
   * Assignments passed to putenv(), in call order.
   *
   * @var array<int, string>
   */
  protected array $putenvCalls = [];

  /**
   * Content appended to each file, keyed by path.
   *
   * @var array<string, string>
   */
  protected array $appendedContent = [];

  /**
   * Content of the last write to each file that is not an append, by path.
   *
   * @var array<string, string>
   */
  protected array $writtenContent = [];

  /**
   * The source of each copied file, keyed by destination.
   *
   * @var array<string, string>
   */
  protected array $copiedFiles = [];

  /**
   * Build mocks and expected passthru sequence for an assemble run.
   *
   * @param array $config
   *   Configuration with keys: extension_name, extension_type, drupal_version,
   *   drupal_release, releases, releases_result_code, has_build_dir,
   *   has_patches, github_token, suggestions, extension_require,
   *   extension_require_dev, extension_extra, extension_config,
   *   dev_composer_json, has_deprecations_disabled, has_package_lock,
   *   has_skip_npm_build, has_nvmrc, has_nvm, has_node_modules, tool_files,
   *   has_version_specific_phpunit, has_polyfill_bootstrap,
   *   create_project_result_code, installed_packages, php_requirement,
   *   expect_php_failure, dotenv, failing_call, build_dir_remains,
   *   build_dir_emptied, webserver_port, listeners, killed, patch_dry_run.
   *   build_dir_emptied lets an assembly with build_dir_remains go on past the
   *   removal of the build directory. A NULL drupal_release
   *   means the release resolution fails, and a NULL php_requirement makes the
   *   core lookup fail. A NULL dotenv means there is no '.env'. failing_call
   *   names the call that fails: 'unlink' for the lock file,
   *   'file_put_contents' for 'build/composer.json', 'mkdir' for the module
   *   custom directory, 'copy' or 'symlink'. listeners holds the command line
   *   of each process listening on webserver_port, keyed by process ID, and
   *   killed the process IDs that the stop of the environment kills.
   *   patch_dry_run is the exit code of the dry run of each php-file-iterator
   *   patch, or NULL when php-file-iterator is not installed.
   *
   * @return array
   *   The configuration with defaults applied, plus nvm_dir when has_nvmrc is
   *   set.
   */
  protected function setupAssembleMocks(array $config): array {
    $config += [
      'extension_name' => 'test_extension',
      'extension_type' => 'module',
      'drupal_version' => '11',
      'drupal_release' => '11.4.8',
      'releases' => self::RELEASES,
      'releases_result_code' => 0,
      'php_requirement' => '>=8.1',
      'expect_php_failure' => FALSE,
      'has_build_dir' => FALSE,
      'has_patches' => FALSE,
      'github_token' => '',
      'suggestions' => [],
      'extension_require' => [],
      'extension_require_dev' => [],
      'extension_extra' => [],
      'extension_config' => [],
      'dev_composer_json' => ['require-dev' => ['drupal/coder' => '^8']],
      'has_deprecations_disabled' => FALSE,
      'has_package_lock' => FALSE,
      'has_skip_npm_build' => FALSE,
      'has_nvmrc' => FALSE,
      'has_nvm' => FALSE,
      'has_node_modules' => FALSE,
      'tool_files' => ['phpcs.xml', 'phpunit.xml'],
      'has_version_specific_phpunit' => FALSE,
      'has_polyfill_bootstrap' => FALSE,
      'create_project_result_code' => 0,
      'installed_packages' => [],
      'dotenv' => NULL,
      'failing_call' => NULL,
      'build_dir_remains' => FALSE,
      'build_dir_emptied' => FALSE,
      'webserver_port' => '8000',
      'listeners' => [],
      'killed' => [],
      'patch_dry_run' => NULL,
      'core_version_requirement' => '^11.4',
    ];

    $drupal_version_major = explode('.', explode('@', (string) $config['drupal_version'])[0])[0];

    $composer_json = ['name' => 'drupal/' . $config['extension_name']];
    if ($config['extension_require'] !== []) {
      $composer_json['require'] = $config['extension_require'];
    }
    if ($config['extension_require_dev'] !== []) {
      $composer_json['require-dev'] = $config['extension_require_dev'];
    }
    if ($config['suggestions'] !== []) {
      $composer_json['suggest'] = $config['suggestions'];
    }
    if ($config['extension_extra'] !== []) {
      $composer_json['extra'] = $config['extension_extra'];
    }
    if ($config['extension_config'] !== []) {
      $composer_json['config'] = $config['extension_config'];
    }
    $composer_json_str = json_encode($composer_json, JSON_THROW_ON_ERROR);

    // The mocked build/composer.json includes the extension's require and
    // require-dev, as the real assemble flow merges them in.
    $build_composer_json = json_encode([
      'repositories' => [
        ['type' => 'composer', 'url' => 'https://packages.drupal.org/8'],
      ],
      'require' => array_merge(['drupal/core-recommended' => '^11', 'drupal/core-composer-scaffold' => '^11'], $config['extension_require']),
      'require-dev' => array_merge(['drupal/core-dev' => '^11'], $config['extension_require_dev']),
      'minimum-stability' => 'stable',
      'prefer-stable' => TRUE,
    ], JSON_THROW_ON_ERROR);

    $dev_composer_json = json_encode($config['dev_composer_json'], JSON_THROW_ON_ERROR);

    $installed_packages = [];
    foreach ($config['installed_packages'] as $name => $version) {
      $installed_packages[] = ['name' => $name, 'version' => $version];
    }
    $build_composer_lock = json_encode(['packages' => $installed_packages], JSON_THROW_ON_ERROR);

    $this->mockFunction('getcwd', fn(): string => self::PROJECT_ROOT);

    $this->mockFunction('exec', function (string $command, ?array &$output = NULL, ?int &$result_code = NULL) use ($config): string {
      $output ??= [];
      $result_code = 0;
      if (str_contains($command, 'command -v composer')) {
        $output[] = '/usr/bin/composer';
      }
      if (str_contains($command, 'command -v patch')) {
        $output[] = '/usr/bin/patch';
      }
      if ($command === self::composerShowCommand('drupal/recommended-project')) {
        $output = explode("\n", json_encode(['name' => 'drupal/recommended-project', 'versions' => $config['releases']], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $result_code = $config['releases_result_code'];
      }
      if ($command === self::composerShowCommand('drupal/core', (string) $config['drupal_release'])) {
        $output = is_string($config['php_requirement']) ? explode("\n", json_encode(['name' => 'drupal/core', 'requires' => ['php' => $config['php_requirement']]], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)) : [];
        $result_code = is_string($config['php_requirement']) ? 0 : 1;
      }
      return '';
    });

    $this->mockFunction('glob', function (string $pattern) use ($config): array {
      if ($pattern === '*.info.yml') {
        return [$config['extension_name'] . '.info.yml'];
      }
      if ($pattern === self::PROJECT_ROOT . '/*') {
        return [self::PROJECT_ROOT . '/src', self::PROJECT_ROOT . '/composer.json', self::PROJECT_ROOT . '/vendor', self::PROJECT_ROOT . '/build'];
      }
      // The patches that the tooling ships.
      if (str_starts_with(self::slashPath($pattern), self::slashPath(self::toolingDir()) . '/')) {
        return \glob($pattern) ?: [];
      }
      return [];
    });

    $all_tool_files = ['.npmrc', '.prettierignore', '.prettierrc.json', '.stylelintrc.js', '.twig-cs-fixer.php', 'eslint.config.mjs', 'jest.config.js', 'package-lock.json', 'package.json', 'phpcs.xml', 'phpstan-baseline.neon', 'phpstan.neon', 'phpmd.xml', 'phpunit.xml', 'rector.php', 'twigstan-loader.php', 'twigstan.php'];
    $this->mockFunction('is_file', function (string $file) use ($config, $all_tool_files, $drupal_version_major): bool {
      if (in_array($file, ['composer.json', 'composer.dev.json', 'build/composer.json', 'build/composer.lock', 'build/web/index.php'], TRUE)) {
        return TRUE;
      }
      if (str_ends_with($file, '.info.yml')) {
        return TRUE;
      }
      if ($file === '.env') {
        return $config['dotenv'] !== NULL;
      }
      if ($file === '.logs/cloudflared.pid') {
        return FALSE;
      }
      if ($file === 'build/package-lock.json') {
        return $config['has_package_lock'];
      }
      if ($file === '.skip_npm_build') {
        return $config['has_skip_npm_build'];
      }
      if ($file === '.nvmrc') {
        return $config['has_nvmrc'];
      }
      $version_specific = 'phpunit.d' . $drupal_version_major . '.xml';
      if ($file === $version_specific) {
        return $config['has_version_specific_phpunit'];
      }
      if (str_contains($file, 'polyfill-php83/bootstrap.php')) {
        return $config['has_polyfill_bootstrap'];
      }
      if (in_array($file, $all_tool_files, TRUE)) {
        return in_array($file, $config['tool_files'], TRUE);
      }
      // nvm_prefix() checks for 'nvm.sh' on disk.
      return \is_file($file);
    });

    // With 'build_dir_remains', every 'build' check returns TRUE. Otherwise
    // the first check comes from assemble and returns the config value, and
    // later checks come from chmod_recursive and remove_dir and return FALSE
    // to avoid real filesystem iteration.
    $build_dir_checked = FALSE;
    $this->mockFunction('is_dir', function (string $path) use ($config, &$build_dir_checked) {
      if ($path === 'build') {
        if ($config['build_dir_remains']) {
          return TRUE;
        }
        if (!$build_dir_checked) {
          $build_dir_checked = TRUE;
          return $config['has_build_dir'];
        }
        return FALSE;
      }
      if ($path === 'patches') {
        return $config['has_patches'];
      }
      if ($path === 'build/patches') {
        return FALSE;
      }
      // remove_dir() walks these directories on disk, so they exist only in a
      // test that creates them.
      if (str_starts_with($path, 'build/web/modules/custom') || str_starts_with($path, 'build/web/themes/custom')) {
        return \is_dir($path);
      }
      if ($path === 'build/node_modules') {
        return $config['has_node_modules'];
      }
      if ($path === 'build/vendor/phpunit/php-file-iterator') {
        return $config['patch_dry_run'] !== NULL;
      }
      return FALSE;
    });

    $this->mockFunction('mkdir', fn(string $dir): bool => $config['failing_call'] !== 'mkdir' || $dir !== 'build/web/modules/custom');

    $info_content = 'name: Test' . "\n" . 'type: ' . $config['extension_type'] . "\n" . 'core_version_requirement: ' . $config['core_version_requirement'] . "\n";
    $this->mockFunction('file_get_contents', function (string $file) use ($config, $info_content, $composer_json_str, $build_composer_json, $dev_composer_json, $build_composer_lock) {
      if (str_ends_with($file, '.info.yml')) {
        return $info_content;
      }
      if ($file === '.env') {
        return (string) $config['dotenv'];
      }
      if ($file === 'composer.json') {
        return $composer_json_str;
      }
      // Reads return the last write, so each step builds on the one before it
      // as it does on disk.
      if ($file === 'build/composer.json') {
        return $this->capturedBuildComposerJson === [] ? $build_composer_json : $this->capturedBuildComposerJson[array_key_last($this->capturedBuildComposerJson)];
      }
      if ($file === 'build/composer.lock') {
        return $build_composer_lock;
      }
      if ($file === 'composer.dev.json') {
        return $dev_composer_json;
      }
      if (str_contains($file, 'default.settings.php') || str_contains($file, 'index.php') || str_contains($file, 'bootstrap.php')) {
        return "<?php\n";
      }
      // The base manifest and the configuration files that the tooling ships.
      if (str_starts_with(self::slashPath($file), self::slashPath(self::toolingDir()) . '/')) {
        return \file_get_contents($file);
      }
      return '';
    });

    $this->capturedBuildComposerJson = [];
    $this->appendedContent = [];
    $this->writtenContent = [];
    $this->mockFunction('file_put_contents', function (string $file, string $content, int $flags = 0) use ($config): int|false {
      if ($file === 'build/composer.json') {
        if ($config['failing_call'] === 'file_put_contents') {
          return FALSE;
        }

        $this->capturedBuildComposerJson[] = $content;
      }

      if (($flags & FILE_APPEND) !== 0) {
        $this->appendedContent[$file] = ($this->appendedContent[$file] ?? '') . $content;
      }
      else {
        $this->writtenContent[$file] = $content;
      }

      return 100;
    });

    $this->copiedFiles = [];
    $this->mockFunction('copy', function (string $source, string $destination) use ($config): bool {
      $this->copiedFiles[$destination] = $source;

      return $config['failing_call'] !== 'copy';
    });

    $this->symlinkedItems = [];
    $this->mockFunction('symlink', function (string $target, string $link) use ($config): bool {
      if ($config['failing_call'] === 'symlink') {
        return FALSE;
      }

      $this->symlinkedItems[] = basename($link);

      return TRUE;
    });

    $this->putenvCalls = [];
    $this->mockFunction('putenv', function (string $assignment): bool {
      $this->putenvCalls[] = $assignment;

      return TRUE;
    });

    $this->mockFunction('unlink', fn(string $file): bool => $config['failing_call'] !== 'unlink' || $file !== 'build/composer.lock');

    // nvm_prefix() checks for 'nvm.sh' on disk, so NVM_DIR names a real
    // directory.
    if ($config['has_nvmrc']) {
      $config['nvm_dir'] = self::$tmp . '/nvm';
      File::mkdir($config['nvm_dir'], 0755);

      if ($config['has_nvm']) {
        File::dump($config['nvm_dir'] . '/nvm.sh');
      }

      self::envSet('NVM_DIR', $config['nvm_dir']);
    }

    $this->mockPortListeners($config['webserver_port'], $config['listeners']);
    $this->mockSleep();

    $passthru_responses = [];

    $passthru_responses[] = ['cmd' => 'composer validate --ansi --strict'];

    if ($config['drupal_release'] === NULL || $config['expect_php_failure']) {
      $this->mockPassthruMultiple($passthru_responses);

      return $config;
    }

    if ($config['killed'] !== []) {
      $passthru_responses[] = ['cmd' => self::killProcessesCommand(...$config['killed'])];
    }

    if ($config['build_dir_remains'] && !$config['build_dir_emptied']) {
      $this->mockPassthruMultiple($passthru_responses);

      return $config;
    }

    $passthru_responses[] = ['cmd' => sprintf('composer create-project %s build --no-install --no-interaction', escapeshellarg('drupal/recommended-project:' . $config['drupal_release'])), 'result_code' => $config['create_project_result_code']];

    if ($config['create_project_result_code'] !== 0 || in_array($config['failing_call'], ['unlink', 'file_put_contents', 'mkdir'], TRUE)) {
      $this->mockPassthruMultiple($passthru_responses);

      return $config;
    }

    if ($config['has_patches']) {
      // copy_dir() is a real function using PHP iterators and needs no mock.
      // HelpersCopyDirTest covers it.
    }

    $passthru_responses[] = ['cmd' => 'composer --working-dir=build install'];

    foreach (array_keys($config['suggestions']) as $suggest) {
      if (isset($config['extension_require'][$suggest])) {
        continue;
      }

      if (isset($config['extension_require_dev'][$suggest])) {
        continue;
      }

      if (str_starts_with((string) $suggest, 'ext-') || $suggest === 'php') {
        continue;
      }

      $passthru_responses[] = ['cmd' => sprintf('composer --working-dir=build require --no-interaction %s', escapeshellarg((string) $suggest))];
    }

    if ($config['patch_dry_run'] !== NULL) {
      foreach (['hidden-parent-symlink-5.patch', 'hidden-parent-symlink-6.patch'] as $patch) {
        $patch_command = sprintf('patch --forward --batch --silent -p1 -d %s -i %s', escapeshellarg('build/vendor/phpunit/php-file-iterator'), escapeshellarg(self::locationsRealpath(self::toolingDir() . '/src') . '/../patches/phpunit/php-file-iterator/' . $patch));
        $passthru_responses[] = ['cmd' => $patch_command . ' --dry-run', 'result_code' => $config['patch_dry_run']];

        if ($config['patch_dry_run'] === 0) {
          $passthru_responses[] = ['cmd' => $patch_command];
        }
      }
    }

    if (in_array($config['failing_call'], ['copy', 'symlink'], TRUE)) {
      $this->mockPassthruMultiple($passthru_responses);

      return $config;
    }

    if ($config['has_package_lock'] && !$config['has_skip_npm_build']) {
      $nvm = $config['has_nvmrc'] && $config['has_nvm'] ? '. "$NVM_DIR/nvm.sh"; { nvm use || nvm install; } && ' : '';
      if (!$config['has_node_modules']) {
        $passthru_responses[] = ['cmd' => $nvm . 'npm --prefix build ci --ignore-scripts'];
      }
      $passthru_responses[] = ['cmd' => $nvm . 'npm --prefix build run build'];
    }

    $this->mockPassthruMultiple($passthru_responses);

    return $config;
  }

  #[DataProvider('dataProviderAssembleSuccess')]
  public function testAssembleSuccess(array $env, array $config): void {
    self::envSetMultiple($env);

    // An explicit empty value overrides GITHUB_TOKEN and COMPOSER_AUTH
    // inherited from the environment.
    self::envSet('GITHUB_TOKEN', $config['github_token'] ?? '');
    self::envSet('COMPOSER_AUTH', '');

    if ($config['has_deprecations_disabled'] ?? FALSE) {
      self::envSet('SYMFONY_DEPRECATIONS_HELPER', 'disabled');
    }
    else {
      self::envSet('SYMFONY_DEPRECATIONS_HELPER', '');
    }

    $config = $this->setupAssembleMocks($config);

    // Create a real 'patches' directory for copy_dir(), which uses
    // RecursiveDirectoryIterator and cannot be mocked.
    $temp_dirs = [];
    if ($config['has_patches'] ?? FALSE) {
      File::mkdir('patches', 0755);
      $temp_dirs[] = 'patches';
    }

    try {
      $output = $this->runCommand('eddy-assemble');
    }
    finally {
      foreach ($temp_dirs as $temp_dir) {
        File::rmdirIfEmpty($temp_dir);
      }
    }

    $this->assertStringContainsString('ASSEMBLE', $output);
    $this->assertStringContainsString('Scaffold is valid', $output);
    $this->assertStringContainsString('Tools are valid', $output);
    $this->assertStringContainsString('Composer configuration is valid', $output);
    $this->assertStringContainsString('Drupal project created', $output);
    $this->assertStringContainsString('Dependencies installed', $output);
    $this->assertStringContainsString("Extension's code symlinked", $output);
    $this->assertSame(['src', 'composer.json'], $this->symlinkedItems, 'The build and vendor directories are not symlinked into the extension.');
    $this->assertStringContainsString('ASSEMBLE COMPLETE', $output);

    $this->assertStringContainsString('Test dependencies configured', $output);
    $this->assertNotSame([], $this->capturedBuildComposerJson, 'Expected at least one write to build/composer.json');
    $this->assertStringNotContainsString('drupal/core-dev', (string) end($this->capturedBuildComposerJson), 'The build leaves out the core development packages.');

    $drupal_version = $env['DRUPAL_VERSION'] ?? '11';
    $this->assertStringContainsString('Resolved Drupal ' . $drupal_version . ' to ' . $config['drupal_release'] . '.', $output);
    $this->assertStringContainsString(sprintf('Drupal %s supports PHP %s.', $config['drupal_release'], self::phpVersion()), $output);
    $this->assertStringContainsString('Creating Drupal ' . $drupal_version . ' project', $output);
    $this->assertStringContainsString('PHP platform set to ' . self::phpVersion() . '.', $output);

    if ($config['has_build_dir']) {
      $this->assertStringContainsString('Removing existing build directory', $output);
    }

    if ($config['has_patches']) {
      $this->assertStringContainsString('Copying patches', $output);
    }

    if (($config['github_token'] ?? '') !== '') {
      $this->assertStringContainsString('GitHub token passed to Composer.', $output);
      $this->assertContains('COMPOSER_AUTH={"github-oauth":{"github.com":"' . $config['github_token'] . '"}}', $this->putenvCalls);
    }

    $settings_files = ['build/web/sites/default/default.settings.php', 'build/web/core/assets/scaffold/files/default.settings.php'];

    foreach ($settings_files as $settings_file) {
      $expected = ($config['has_deprecations_disabled'] ?? FALSE) ? "error_reporting(E_ALL & ~E_DEPRECATED);\n" : NULL;
      $this->assertSame($expected, $this->appendedContent[$settings_file] ?? NULL, sprintf('%s gets the deprecation suppression only when deprecations are disabled.', $settings_file));
    }

    if ($config['has_deprecations_disabled'] ?? FALSE) {
      $this->assertStringContainsString('Disabling deprecation notices', $output);
    }

    if ($config['has_package_lock'] && !($config['has_skip_npm_build'] ?? FALSE)) {
      $this->assertStringContainsString('Processing front-end dependencies', $output);
      $this->assertStringContainsString('Front-end dependencies processed', $output);
    }

    if ($config['has_package_lock'] && !($config['has_skip_npm_build'] ?? FALSE) && $config['has_nvmrc']) {
      $expected_note = $config['has_nvm'] ? 'Using the Node.js version in .nvmrc with nvm from %s.' : 'nvm is not installed in %s; using the Node.js on PATH, not the version in .nvmrc.';
      $this->assertStringContainsString(sprintf($expected_note, $config['nvm_dir']), $output);
      $this->assertSame($config['has_nvm'], in_array('NVM_DIR=' . $config['nvm_dir'], $this->putenvCalls, TRUE), 'NVM_DIR is exported only when nvm is installed.');
    }

    $extension_require = $config['extension_require'] ?? [];
    $extension_require_dev = $config['extension_require_dev'] ?? [];
    foreach (array_keys($config['suggestions'] ?? []) as $suggest) {
      if (isset($extension_require[$suggest]) || isset($extension_require_dev[$suggest])) {
        $this->assertStringContainsString(sprintf('Skipping %s (already in require or require-dev)', $suggest), $output);
      }
      elseif (str_starts_with((string) $suggest, 'ext-') || $suggest === 'php') {
        $this->assertStringContainsString(sprintf('Skipping %s (a platform package, which Composer cannot install)', $suggest), $output);
      }
    }
    $this->assertStringContainsString('Suggested dependencies installed', $output);
  }

  public static function dataProviderAssembleSuccess(): \Iterator {
    yield 'default Drupal 11 module' => [
      'env' => [],
      'config' => [
        'extension_type' => 'module',
        'github_token' => '',
        'suggestions' => [],
        'has_build_dir' => FALSE,
        'has_patches' => FALSE,
        'has_package_lock' => FALSE,
        'has_skip_npm_build' => FALSE,
        'tool_files' => ['phpcs.xml', 'phpunit.xml'],
      ],
    ];
    yield 'Drupal 11 theme with existing build dir' => [
      'env' => ['DRUPAL_VERSION' => '11'],
      'config' => [
        'drupal_version' => '11',
        'drupal_release' => '11.4.8',
        'extension_type' => 'theme',
        'github_token' => '',
        'suggestions' => [],
        'has_build_dir' => TRUE,
        'has_patches' => FALSE,
        'has_package_lock' => FALSE,
        'has_skip_npm_build' => FALSE,
        'tool_files' => ['phpcs.xml', 'phpunit.xml'],
      ],
    ];
    yield 'with patches and GitHub token' => [
      'env' => [],
      'config' => [
        'extension_type' => 'module',
        'github_token' => 'ghp_test123',
        'suggestions' => [],
        'has_build_dir' => FALSE,
        'has_patches' => TRUE,
        'has_package_lock' => FALSE,
        'has_skip_npm_build' => FALSE,
        'tool_files' => ['phpcs.xml', 'phpunit.xml'],
      ],
    ];
    yield 'with suggested dependencies' => [
      'env' => [],
      'config' => [
        'extension_type' => 'module',
        'github_token' => '',
        'suggestions' => ['drupal/token' => 'Token support', 'drupal/pathauto' => 'Pathauto'],
        'has_build_dir' => FALSE,
        'has_patches' => FALSE,
        'has_package_lock' => FALSE,
        'has_skip_npm_build' => FALSE,
        'tool_files' => ['phpcs.xml', 'phpunit.xml'],
      ],
    ];
    yield 'suggested platform packages are skipped' => [
      'env' => [],
      'config' => [
        'extension_type' => 'module',
        'github_token' => '',
        'suggestions' => ['ext-zip' => 'Unpacks archives', 'drupal/token' => 'Token support', 'php' => 'PHP 8.3 or later'],
        'has_build_dir' => FALSE,
        'has_patches' => FALSE,
        'has_package_lock' => FALSE,
        'has_skip_npm_build' => FALSE,
        'tool_files' => ['phpcs.xml', 'phpunit.xml'],
      ],
    ];
    yield 'suggested dependency overlaps with require-dev' => [
      'env' => [],
      'config' => [
        'extension_type' => 'module',
        'github_token' => '',
        'extension_require_dev' => ['drupal/token' => '^1.17'],
        'suggestions' => ['drupal/token' => 'Token support', 'drupal/pathauto' => 'Pathauto'],
        'has_build_dir' => FALSE,
        'has_patches' => FALSE,
        'has_package_lock' => FALSE,
        'has_skip_npm_build' => FALSE,
        'tool_files' => ['phpcs.xml', 'phpunit.xml'],
      ],
    ];
    yield 'suggested dependency overlaps with require' => [
      'env' => [],
      'config' => [
        'extension_type' => 'module',
        'github_token' => '',
        'extension_require' => ['drupal/pathauto' => '^1.13'],
        'suggestions' => ['drupal/token' => 'Token support', 'drupal/pathauto' => 'Pathauto'],
        'has_build_dir' => FALSE,
        'has_patches' => FALSE,
        'has_package_lock' => FALSE,
        'has_skip_npm_build' => FALSE,
        'tool_files' => ['phpcs.xml', 'phpunit.xml'],
      ],
    ];
    yield 'all suggested dependencies overlap and are skipped' => [
      'env' => [],
      'config' => [
        'extension_type' => 'module',
        'github_token' => '',
        'extension_require' => ['drupal/pathauto' => '^1.13'],
        'extension_require_dev' => ['drupal/token' => '^1.17'],
        'suggestions' => ['drupal/token' => 'Token support', 'drupal/pathauto' => 'Pathauto'],
        'has_build_dir' => FALSE,
        'has_patches' => FALSE,
        'has_package_lock' => FALSE,
        'has_skip_npm_build' => FALSE,
        'tool_files' => ['phpcs.xml', 'phpunit.xml'],
      ],
    ];
    yield 'with NPM build' => [
      'env' => [],
      'config' => [
        'extension_type' => 'module',
        'github_token' => '',
        'suggestions' => [],
        'has_build_dir' => FALSE,
        'has_patches' => FALSE,
        'has_package_lock' => TRUE,
        'has_skip_npm_build' => FALSE,
        'has_nvmrc' => FALSE,
        'tool_files' => ['phpcs.xml', 'phpunit.xml'],
      ],
    ];
    yield 'with NPM build and nvmrc' => [
      'env' => [],
      'config' => [
        'extension_type' => 'module',
        'github_token' => '',
        'suggestions' => [],
        'has_build_dir' => FALSE,
        'has_patches' => FALSE,
        'has_package_lock' => TRUE,
        'has_skip_npm_build' => FALSE,
        'has_nvmrc' => TRUE,
        'has_nvm' => TRUE,
        'tool_files' => ['phpcs.xml', 'phpunit.xml'],
      ],
    ];
    yield 'with NPM build and nvmrc without nvm' => [
      'env' => [],
      'config' => [
        'extension_type' => 'module',
        'github_token' => '',
        'suggestions' => [],
        'has_build_dir' => FALSE,
        'has_patches' => FALSE,
        'has_package_lock' => TRUE,
        'has_skip_npm_build' => FALSE,
        'has_nvmrc' => TRUE,
        'has_nvm' => FALSE,
        'tool_files' => ['phpcs.xml', 'phpunit.xml'],
      ],
    ];
    yield 'with NPM build and existing node_modules' => [
      'env' => [],
      'config' => [
        'extension_type' => 'module',
        'github_token' => '',
        'suggestions' => [],
        'has_build_dir' => FALSE,
        'has_patches' => FALSE,
        'has_package_lock' => TRUE,
        'has_skip_npm_build' => FALSE,
        'has_node_modules' => TRUE,
        'tool_files' => ['phpcs.xml', 'phpunit.xml'],
      ],
    ];
    yield 'with skip NPM build' => [
      'env' => [],
      'config' => [
        'extension_type' => 'module',
        'github_token' => '',
        'suggestions' => [],
        'has_build_dir' => FALSE,
        'has_patches' => FALSE,
        'has_package_lock' => TRUE,
        'has_skip_npm_build' => TRUE,
        'tool_files' => ['phpcs.xml', 'phpunit.xml'],
      ],
    ];
    yield 'Drupal version with stability modifier' => [
      'env' => ['DRUPAL_VERSION' => '11@beta'],
      'config' => [
        'drupal_version' => '11@beta',
        'drupal_release' => '11.5.0-beta1',
        'extension_type' => 'module',
        'github_token' => '',
        'suggestions' => [],
        'has_build_dir' => FALSE,
        'has_patches' => FALSE,
        'has_package_lock' => FALSE,
        'has_skip_npm_build' => FALSE,
        'tool_files' => ['phpcs.xml', 'phpunit.xml'],
      ],
    ];
    yield 'with deprecation notices disabled' => [
      'env' => [],
      'config' => [
        'extension_type' => 'module',
        'github_token' => '',
        'suggestions' => [],
        'has_build_dir' => FALSE,
        'has_patches' => FALSE,
        'has_package_lock' => FALSE,
        'has_skip_npm_build' => FALSE,
        'has_deprecations_disabled' => TRUE,
        'has_polyfill_bootstrap' => FALSE,
        'tool_files' => ['phpcs.xml', 'phpunit.xml'],
      ],
    ];
    yield 'with deprecation notices disabled and polyfill bootstrap' => [
      'env' => [],
      'config' => [
        'extension_type' => 'module',
        'github_token' => '',
        'suggestions' => [],
        'has_build_dir' => FALSE,
        'has_patches' => FALSE,
        'has_package_lock' => FALSE,
        'has_skip_npm_build' => FALSE,
        'has_deprecations_disabled' => TRUE,
        'has_polyfill_bootstrap' => TRUE,
        'tool_files' => ['phpcs.xml', 'phpunit.xml'],
      ],
    ];
    yield 'with all tool files' => [
      'env' => [],
      'config' => [
        'extension_type' => 'module',
        'github_token' => '',
        'suggestions' => [],
        'has_build_dir' => FALSE,
        'has_patches' => FALSE,
        'has_package_lock' => FALSE,
        'has_skip_npm_build' => FALSE,
        'tool_files' => ['phpcs.xml', 'phpstan.neon', 'phpmd.xml', 'rector.php', '.twig-cs-fixer.php', 'phpunit.xml'],
      ],
    ];
    yield 'with version-specific phpunit' => [
      'env' => ['DRUPAL_VERSION' => '11'],
      'config' => [
        'drupal_version' => '11',
        'drupal_release' => '11.4.8',
        'extension_type' => 'module',
        'github_token' => '',
        'suggestions' => [],
        'has_build_dir' => FALSE,
        'has_patches' => FALSE,
        'has_package_lock' => FALSE,
        'has_skip_npm_build' => FALSE,
        'has_version_specific_phpunit' => TRUE,
        'tool_files' => ['phpcs.xml', 'phpunit.xml'],
      ],
    ];
    yield 'full complexity: all features enabled' => [
      'env' => ['DRUPAL_VERSION' => '11'],
      'config' => [
        'drupal_version' => '11',
        'drupal_release' => '11.4.8',
        'extension_type' => 'theme',
        'github_token' => 'ghp_fulltest',
        'suggestions' => ['drupal/token' => 'Token'],
        'has_build_dir' => TRUE,
        'has_patches' => TRUE,
        'has_package_lock' => TRUE,
        'has_skip_npm_build' => FALSE,
        'has_nvmrc' => TRUE,
        'has_nvm' => TRUE,
        'has_deprecations_disabled' => TRUE,
        'has_polyfill_bootstrap' => TRUE,
        'has_version_specific_phpunit' => TRUE,
        'tool_files' => ['phpcs.xml', 'phpstan.neon', 'phpmd.xml', 'rector.php', '.twig-cs-fixer.php', 'phpunit.xml'],
      ],
    ];
  }

  /**
   * @param array<int, string> $releases
   */
  #[DataProvider('dataProviderAssembleDependencyResolution')]
  public function testAssembleDependencyResolution(string $drupal_version, array $releases, string $expected_release, ?string $expected_phpunit, ?array $expected_preferred_install): void {
    self::envSet('DRUPAL_VERSION', $drupal_version);
    self::envSet('GITHUB_TOKEN', '');
    self::envSet('SYMFONY_DEPRECATIONS_HELPER', '');

    $this->setupAssembleMocks(['drupal_version' => $drupal_version, 'drupal_release' => $expected_release, 'releases' => $releases]);

    $output = $this->runCommand('eddy-assemble');

    $this->assertStringContainsString('Resolved Drupal ' . $drupal_version . ' to ' . $expected_release . '.', $output);

    $last_write = end($this->capturedBuildComposerJson);
    $this->assertIsString($last_write);

    $build_json = json_decode($last_write, TRUE);
    $this->assertIsArray($build_json);
    /** @var array{'minimum-stability': string, 'prefer-stable': bool, require: array<string, string>, 'require-dev': array<string, string>, config: array<string, mixed>} $build_json */

    $this->assertSame('dev', $build_json['minimum-stability']);
    $this->assertTrue($build_json['prefer-stable']);
    $this->assertSame($expected_release, $build_json['require']['drupal/core-recommended']);
    $this->assertSame($expected_release, $build_json['require']['drupal/core-composer-scaffold']);
    $this->assertSame($expected_phpunit, $build_json['require-dev']['phpunit/phpunit'] ?? NULL);
    $this->assertArrayNotHasKey('phpstan/phpstan', $build_json['require-dev']);
    $this->assertArrayNotHasKey('rector/rector', $build_json['require-dev']);
    $this->assertSame($expected_preferred_install, $build_json['config']['preferred-install'] ?? NULL);
  }

  public static function dataProviderAssembleDependencyResolution(): \Iterator {
    $d12_source = ['drupal/core' => 'source'];
    // Drupal 12.0 is stable and Drupal 12.1 has a pre-release.
    $d12_later = ['12.1.0-beta1', '12.0.2', '12.0.0', '12.0.0-beta1'];

    // The tooling's base manifest supplies the PHPUnit constraint below 12.
    $phpunit = '^11.5.58';

    yield 'Drupal 11' => ['11', self::RELEASES, '11.4.8', $phpunit, NULL];
    yield 'Drupal 11 legacy minor' => ['11.4.0', self::RELEASES, '11.4.8', $phpunit, NULL];
    yield 'Drupal 11 canary' => ['11@beta', self::RELEASES, '11.5.0-beta1', $phpunit, NULL];
    yield 'Drupal 11 minor without a stable release' => ['11.5.0', self::RELEASES, '11.5.0-beta1', $phpunit, NULL];
    yield 'Drupal 12 without a stable release' => ['12', self::RELEASES, '12.0.0-beta1', '^12', $d12_source];
    yield 'Drupal 12 legacy minor without a stable release' => ['12.0.0', self::RELEASES, '12.0.0-beta1', '^12', $d12_source];
    yield 'Drupal 12 canary without a stable release' => ['12@beta', self::RELEASES, '12.0.0-beta1', '^12', $d12_source];
    yield 'Drupal 12 with a stable release' => ['12', $d12_later, '12.0.2', '^12', $d12_source];
    yield 'Drupal 12 legacy minor with a stable release' => ['12.0.0', $d12_later, '12.0.2', '^12', $d12_source];
    yield 'Drupal 12 canary with a stable release' => ['12@beta', $d12_later, '12.1.0-beta1', '^12', $d12_source];
  }

  /**
   * @param array<string, string> $installed_packages
   */
  #[DataProvider('dataProviderAssemblePatchesDependencies')]
  public function testAssemblePatchesDependencies(?int $patch_dry_run, array $installed_packages, string $expected_note): void {
    self::envSet('DRUPAL_VERSION', '11');
    self::envSet('GITHUB_TOKEN', '');
    self::envSet('SYMFONY_DEPRECATIONS_HELPER', '');

    $this->setupAssembleMocks(['drupal_version' => '11', 'drupal_release' => '11.4.8', 'patch_dry_run' => $patch_dry_run, 'installed_packages' => $installed_packages]);

    $output = $this->runCommand('eddy-assemble');

    $this->assertStringContainsString($expected_note, $output);
    $this->assertStringContainsString('Dependencies patched.', $output);
  }

  public static function dataProviderAssemblePatchesDependencies(): \Iterator {
    yield 'release with the defect' => [0, ['phpunit/php-file-iterator' => '5.1.0'], 'Applied hidden-parent-symlink-5.patch to phpunit/php-file-iterator 5.1.0.'];
    yield 'release the patch does not apply to' => [1, ['phpunit/php-file-iterator' => '5.1.1'], 'Skipped hidden-parent-symlink-5.patch: it does not apply to phpunit/php-file-iterator 5.1.1.'];
    yield 'package not installed' => [NULL, [], 'Skipped hidden-parent-symlink-5.patch: phpunit/php-file-iterator is not installed.'];
  }

  public function testAssembleConfiguresDependencyPatches(): void {
    self::envSet('DRUPAL_VERSION', '11');
    self::envSet('GITHUB_TOKEN', '');
    self::envSet('SYMFONY_DEPRECATIONS_HELPER', '');

    $dev_composer_json = json_decode(File::read(self::toolingDir() . '/assets/composer.dev.json'), TRUE);
    $this->assertIsArray($dev_composer_json);
    /** @var array{extra: array<string, mixed>} $dev_composer_json */
    $dev_composer_json['extra']['patches'] = ['drupal/core' => ['Patch from composer.dev.json' => 'patches/dev.patch']];

    $this->setupAssembleMocks([
      'dev_composer_json' => $dev_composer_json,
      'extension_extra' => ['patches' => ['drupal/core' => ['Patch from composer.json' => 'patches/extension.patch']]],
    ]);

    $this->runCommand('eddy-assemble');

    $last_write = end($this->capturedBuildComposerJson);
    $this->assertIsString($last_write);

    $build_json = json_decode($last_write, TRUE);
    $this->assertIsArray($build_json);
    /** @var array{'require-dev': array<string, string>, config: array{'allow-plugins': array<string, bool>}, extra: array{patches: array<string, array<string, string>>}} $build_json */

    $this->assertArrayHasKey('cweagans/composer-patches', $build_json['require-dev']);
    $this->assertTrue($build_json['config']['allow-plugins']['cweagans/composer-patches'] ?? FALSE);
    $this->assertSame(['Patch from composer.json' => 'patches/extension.patch', 'Patch from composer.dev.json' => 'patches/dev.patch'], $build_json['extra']['patches']['drupal/core']);
  }

  /**
   * @param array<string, string> $installed_packages
   * @param array<int, string> $expected_lines
   */
  #[DataProvider('dataProviderAssembleListsDevelopmentBranches')]
  public function testAssembleListsDevelopmentBranches(array $installed_packages, array $expected_lines): void {
    self::envSet('DRUPAL_VERSION', '12');
    self::envSet('GITHUB_TOKEN', '');
    self::envSet('SYMFONY_DEPRECATIONS_HELPER', '');

    $this->setupAssembleMocks(['drupal_version' => '12', 'drupal_release' => '12.0.0-beta1', 'installed_packages' => $installed_packages]);

    $output = $this->runCommand('eddy-assemble');

    if ($expected_lines === []) {
      $this->assertStringNotContainsString('Dependencies installed from development branches', $output);

      return;
    }

    $this->assertStringContainsString('Dependencies installed from development branches:', $output);
    foreach ($expected_lines as $expected_line) {
      $this->assertStringContainsString($expected_line, $output);
    }
  }

  public static function dataProviderAssembleListsDevelopmentBranches(): \Iterator {
    yield 'development branches' => [
      ['drupal/core' => '12.0.0-beta1', 'drush/drush' => '14.x-dev', 'grasmash/yaml-cli' => '4.x-dev'],
      ['drush/drush 14.x-dev', 'grasmash/yaml-cli 4.x-dev'],
    ];
    yield 'releases only' => [['drupal/core' => '12.0.0-beta1', 'drush/drush' => '14.0.0'], []];
  }

  #[DataProvider('dataProviderAssembleReplacesCustomDirectory')]
  public function testAssembleReplacesCustomDirectory(string $type, string $replaced, string $kept): void {
    self::envSet('DRUPAL_VERSION', '11');
    self::envSet('GITHUB_TOKEN', '');
    self::envSet('COMPOSER_AUTH', '');
    self::envSet('SYMFONY_DEPRECATIONS_HELPER', '');
    chdir(self::$sut);
    // The mocked unlink() removes no file, so the leftovers are directories.
    File::mkdir($replaced . '/other_extension');
    File::mkdir($kept . '/other_extension');

    $this->setupAssembleMocks(['extension_type' => $type]);

    $output = $this->runCommand('eddy-assemble');

    $this->assertStringContainsString("Extension's code symlinked.", $output);
    $this->assertDirectoryDoesNotExist($replaced, 'The custom directory of the extension type is removed with its leftovers.');
    $this->assertDirectoryExists($kept . '/other_extension', 'The custom directory of the other type is left as it is.');
  }

  public static function dataProviderAssembleReplacesCustomDirectory(): \Iterator {
    yield 'module' => ['module', 'build/web/modules/custom', 'build/web/themes/custom'];
    yield 'theme' => ['theme', 'build/web/themes/custom', 'build/web/modules/custom'];
  }

  /**
   * @param array<int, string> $tool_files
   *   The tool files that the project root holds.
   */
  #[DataProvider('dataProviderAssembleWritesPhpstanBaselineInclude')]
  public function testAssembleWritesPhpstanBaselineInclude(string $type, array $tool_files, string $expected): void {
    self::envSet('DRUPAL_VERSION', '11');
    self::envSet('GITHUB_TOKEN', '');
    self::envSet('COMPOSER_AUTH', '');
    self::envSet('SYMFONY_DEPRECATIONS_HELPER', '');

    $this->setupAssembleMocks(['extension_type' => $type, 'tool_files' => $tool_files, 'dev_composer_json' => ['require-dev' => ['drupal/coder' => '^8']]]);

    $this->runCommand('eddy-assemble');

    $this->assertSame($expected, $this->writtenContent['build/phpstan-baseline.neon'] ?? NULL);
  }

  public static function dataProviderAssembleWritesPhpstanBaselineInclude(): \Iterator {
    yield 'module with a baseline' => ['module', ['phpstan.neon', 'phpstan-baseline.neon'], "includes:\n  - web/modules/custom/test_extension/phpstan-baseline.neon\n"];
    yield 'theme with a baseline' => ['theme', ['phpstan.neon', 'phpstan-baseline.neon'], "includes:\n  - web/themes/custom/test_extension/phpstan-baseline.neon\n"];
    yield 'without a baseline' => ['module', ['phpstan.neon'], ''];
    yield 'tooling phpstan.neon with a baseline' => ['module', ['phpstan-baseline.neon'], "includes:\n  - web/modules/custom/test_extension/phpstan-baseline.neon\n"];
    yield 'tooling phpstan.neon without a baseline' => ['module', [], ''];
  }

  /**
   * @param array<string, string> $extension_require
   *   The 'require' of the extension's composer.json.
   */
  #[DataProvider('dataProviderAssembleRendersPhpVersion')]
  public function testAssembleRendersPhpVersion(array $extension_require, string $expected_test_version, string $expected_php_set): void {
    self::envSet('DRUPAL_VERSION', '11');
    self::envSet('GITHUB_TOKEN', '');
    self::envSet('COMPOSER_AUTH', '');
    self::envSet('SYMFONY_DEPRECATIONS_HELPER', '');

    $this->setupAssembleMocks(['extension_require' => $extension_require, 'tool_files' => []]);

    $this->runCommand('eddy-assemble');

    $this->assertStringContainsString('<config name="testVersion" value="' . $expected_test_version . '"/>', $this->writtenContent['build/phpcs.xml'] ?? '');
    $this->assertStringContainsString('->withPhpSets(' . $expected_php_set . ': TRUE)', $this->writtenContent['build/rector.php'] ?? '');
  }

  public static function dataProviderAssembleRendersPhpVersion(): \Iterator {
    yield 'no PHP requirement' => [[], '8.3', 'php83'];
    yield 'PHP requirement at the floor' => [['php' => '>=8.3'], '8.3', 'php83'];
    yield 'PHP requirement below the floor' => [['php' => '>=8.1'], '8.3', 'php83'];
    yield 'PHP 8.4 requirement' => [['php' => '>=8.4'], '8.4', 'php84'];
    yield 'PHP 8.5 requirement with a caret' => [['php' => '^8.5'], '8.5', 'php85'];
  }

  public function testAssembleLeavesToolingOutOfBuild(): void {
    self::envSet('DRUPAL_VERSION', '11');
    self::envSet('GITHUB_TOKEN', '');
    self::envSet('SYMFONY_DEPRECATIONS_HELPER', '');

    $patch = ['Fix' => 'patches/fix.patch'];
    $this->setupAssembleMocks([
      'dev_composer_json' => [
        'require-dev' => ['drupal/coder' => '^8', 'drevops/eddy-tooling' => '~1.0.0'],
        'extra' => [
          'eddy' => ['drupal-version' => '11'],
          'patches' => ['drupal/coder' => $patch, 'drevops/eddy-tooling' => $patch],
        ],
      ],
    ]);

    $this->runCommand('eddy-assemble');

    $last_write = end($this->capturedBuildComposerJson);
    $this->assertIsString($last_write);
    $build_json = json_decode($last_write, TRUE);
    $this->assertIsArray($build_json);
    /** @var array{'require-dev': array<string, string>, extra: array<string, mixed>} $build_json */

    $this->assertArrayHasKey('drupal/coder', $build_json['require-dev']);
    $this->assertArrayNotHasKey('drevops/eddy-tooling', $build_json['require-dev']);
    $this->assertSame(['drupal/coder' => $patch], $build_json['extra']['patches']);
    $this->assertArrayNotHasKey('eddy', $build_json['extra']);
  }

  #[DataProvider('dataProviderAssembleUsesToolingDefaults')]
  public function testAssembleUsesToolingDefaults(string $type, string $custom_dir, string $other_dir): void {
    self::envSet('DRUPAL_VERSION', '11');
    self::envSet('GITHUB_TOKEN', '');
    self::envSet('SYMFONY_DEPRECATIONS_HELPER', '');

    $this->setupAssembleMocks([
      'extension_type' => $type,
      'dev_composer_json' => [
        'require-dev' => ['drevops/eddy-tooling' => '~1.4.0', 'drupal/coder' => '^9', 'drush/drush' => FALSE],
      ],
      // The project's own 'phpunit.xml' replaces the tooling copy.
      'tool_files' => ['phpunit.xml'],
    ]);

    $output = $this->runCommand('eddy-assemble');

    $this->assertStringContainsString('Used the project copy of phpunit.xml.', $output);

    $last_write = end($this->capturedBuildComposerJson);
    $this->assertIsString($last_write);
    $build_json = json_decode($last_write, TRUE);
    $this->assertIsArray($build_json);
    /** @var array{'require-dev': array<string, string>, config: array{'allow-plugins': array<string, bool>}, extra: array<string, mixed>} $build_json */

    $this->assertSame('^9', $build_json['require-dev']['drupal/coder'], 'The project constraint replaces the base one.');
    $this->assertArrayHasKey('phpunit/phpunit', $build_json['require-dev'], 'The base supplies the packages of every tool.');
    $this->assertArrayHasKey('mglaman/phpstan-drupal', $build_json['require-dev'], 'The base supplies the packages of every tool.');
    $this->assertArrayNotHasKey('drush/drush', $build_json['require-dev'], 'A package set to false stays out.');
    $this->assertStringContainsString('Removed drush/drush.', $output);
    $this->assertArrayNotHasKey('drevops/eddy-tooling', $build_json['require-dev']);
    $this->assertTrue($build_json['config']['allow-plugins']['phpstan/extension-installer']);
    $this->assertSame(10, $build_json['extra']['phpcodesniffer-search-depth']);
    $this->assertArrayNotHasKey('eddy', $build_json['extra']);

    $this->assertArrayHasKey('build/phpcs.xml', $this->writtenContent);
    $phpcs = $this->writtenContent['build/phpcs.xml'];
    $this->assertStringContainsString('<file>' . $custom_dir . '</file>', $phpcs);
    $this->assertStringNotContainsString($other_dir, $phpcs);
    $this->assertStringNotContainsString('#;', $phpcs);
    $this->assertSame('phpunit.xml', $this->copiedFiles['build/phpunit.xml'] ?? NULL, 'The project file replaces the tooling copy.');
    $this->assertArrayNotHasKey('build/phpunit.xml', $this->writtenContent);
    $this->assertArrayHasKey('build/phpstan.neon', $this->writtenContent, 'The tooling copy serves a file that the project does not have.');
    $this->assertArrayHasKey('build/.npmrc', $this->writtenContent, 'The tooling copy of the npm configuration serves the build.');
    $this->assertArrayHasKey('build/package-lock.json', $this->writtenContent, 'The tooling npm pair serves the build.');
  }

  public function testAssembleRemovesBuildConstraintSetToFalse(): void {
    self::envSet('DRUPAL_VERSION', '12');
    self::envSet('GITHUB_TOKEN', '');
    self::envSet('SYMFONY_DEPRECATIONS_HELPER', '');

    $this->setupAssembleMocks([
      'drupal_version' => '12',
      'drupal_release' => '12.0.0-beta1',
      'dev_composer_json' => ['require-dev' => ['drupal/coder' => '^8', 'phpunit/phpunit' => FALSE]],
    ]);

    $output = $this->runCommand('eddy-assemble');

    $last_write = end($this->capturedBuildComposerJson);
    $this->assertIsString($last_write);
    $build_json = json_decode($last_write, TRUE);
    $this->assertIsArray($build_json);
    /** @var array{'require-dev': array<string, string>, config: array<string, mixed>} $build_json */

    $this->assertArrayNotHasKey('phpunit/phpunit', $build_json['require-dev'], 'The Drupal 12 constraint goes with the package that the project removes.');
    $this->assertSame(['drupal/core' => 'source'], $build_json['config']['preferred-install'] ?? NULL, 'The other Drupal 12 build settings stay.');
    $this->assertStringContainsString('Removed phpunit/phpunit.', $output);
  }

  public static function dataProviderAssembleUsesToolingDefaults(): \Iterator {
    yield 'module' => ['module', 'web/modules/custom', 'web/themes/custom'];
    yield 'theme' => ['theme', 'web/themes/custom', 'web/modules/custom'];
  }

  #[DataProvider('dataProviderAssembleDrupalVersionDefault')]
  public function testAssembleDrupalVersionDefault(?string $env_version, ?string $dotenv, string $requirement, string $expected_version, string $expected_release): void {
    if ($env_version === NULL) {
      self::envUnset('DRUPAL_VERSION');
    }
    else {
      self::envSet('DRUPAL_VERSION', $env_version);
    }

    self::envSet('GITHUB_TOKEN', '');
    self::envSet('SYMFONY_DEPRECATIONS_HELPER', '');

    $this->setupAssembleMocks([
      'drupal_version' => $expected_version,
      'drupal_release' => $expected_release,
      'core_version_requirement' => $requirement,
      'dotenv' => $dotenv,
    ]);

    $output = $this->runCommand('eddy-assemble');

    $this->assertStringContainsString('Resolved Drupal ' . $expected_version . ' to ' . $expected_release . '.', $output);
    $this->assertStringContainsString('Creating Drupal ' . $expected_version . ' project', $output);
  }

  public static function dataProviderAssembleDrupalVersionDefault(): \Iterator {
    yield 'highest major of the extension' => [NULL, NULL, '^11.4 || ^12', '12', '12.0.0-beta1'];
    yield 'single major of the extension' => [NULL, NULL, '^11.4', '11', '11.4.8'];
    yield 'newest stable major' => [NULL, NULL, '^12 || ^13', '12', '12.0.0-beta1'];
    yield 'environment overrides the extension' => ['12', NULL, '^11.4', '12', '12.0.0-beta1'];
    yield '.env overrides the extension' => [NULL, "DRUPAL_VERSION=11\n", '^11.4 || ^12', '11', '11.4.8'];
    yield 'environment overrides .env' => ['12', "DRUPAL_VERSION=11\n", '^11.4', '12', '12.0.0-beta1'];
  }

  /**
   * @param array<string, mixed> $config
   *   The configuration that setupAssembleMocks() applies.
   * @param array<int, string> $expected_absent
   *   The strings the output does not contain.
   */
  #[DataProvider('dataProviderAssembleFailure')]
  public function testAssembleFailure(string $drupal_version, array $config, string $expected_message, array $expected_absent): void {
    self::envSet('DRUPAL_VERSION', $drupal_version);
    self::envSet('GITHUB_TOKEN', '');
    self::envSet('SYMFONY_DEPRECATIONS_HELPER', '');

    $this->setupAssembleMocks($config);

    $this->mockQuit(1);

    $output = $this->runCommand('eddy-assemble', 1);

    $this->assertStringContainsString($expected_message, $output);

    foreach ($expected_absent as $unexpected) {
      $this->assertStringNotContainsString($unexpected, $output);
    }
  }

  public static function dataProviderAssembleFailure(): \Iterator {
    // The project's webserver listens while a check fails, and the passthru()
    // sequence holds no kill for it, so a stop fails the test.
    $running = [1234 => self::webserverCommandLine(self::PROJECT_ROOT)];
    $build_steps = ['Stopping the running environment', 'Services stopped', 'Removing existing build directory', 'Creating Drupal'];

    yield 'releases cannot be listed' => [
      '11',
      ['drupal_version' => '11', 'drupal_release' => NULL, 'releases_result_code' => 1, 'has_build_dir' => TRUE, 'listeners' => $running],
      'Unable to list the Drupal releases.',
      $build_steps,
    ];
    yield 'no release matches' => [
      '13',
      ['drupal_version' => '13', 'drupal_release' => NULL, 'releases_result_code' => 0, 'has_build_dir' => TRUE, 'listeners' => $running],
      'No Drupal release matches 13.',
      $build_steps,
    ];
    yield 'create-project fails' => ['11', ['create_project_result_code' => 1], 'Unable to create the Drupal 11.4.8 project.', ['Drupal project created']];
    yield 'PHP requirement not met' => [
      '12',
      ['drupal_version' => '12', 'drupal_release' => '12.0.0-beta1', 'php_requirement' => '>=99', 'expect_php_failure' => TRUE, 'has_build_dir' => TRUE, 'listeners' => $running],
      sprintf('Drupal 12.0.0-beta1 requires PHP >=99, but the build runs on PHP %1$s. Run the build on a PHP version that meets the requirement, or set DRUPAL_VERSION to a Drupal version that supports PHP %1$s.', self::phpVersion()),
      $build_steps,
    ];
    yield 'platform PHP not met' => [
      '11',
      ['extension_config' => ['platform' => ['php' => '8.1.0']], 'php_requirement' => '>=8.3', 'expect_php_failure' => TRUE, 'has_build_dir' => TRUE, 'listeners' => $running],
      'Drupal 11.4.8 requires PHP >=8.3, but config.platform.php in composer.dev.json or composer.json resolves the build for PHP 8.1.0. Raise or remove that setting, or set DRUPAL_VERSION to a Drupal version that supports PHP 8.1.0.',
      $build_steps,
    ];
    yield 'lock file cannot be removed' => ['11', ['failing_call' => 'unlink'], 'Unable to remove build/composer.lock.', ['Drupal project created']];
    yield 'build/composer.json cannot be written' => ['11', ['failing_call' => 'file_put_contents'], 'Unable to write build/composer.json.', ['Insecure package blocking disabled']];
    yield 'custom directory cannot be created' => ['11', ['failing_call' => 'mkdir'], 'Unable to create directory build/web/modules/custom.', ['Custom directories created']];
    yield 'tool configuration cannot be copied' => ['11', ['failing_call' => 'copy'], 'Unable to copy phpcs.xml to build/phpcs.xml.', ['Tools configuration files copied']];
    yield 'extension code cannot be symlinked' => [
      '11',
      ['failing_call' => 'symlink'],
      'Unable to create symlink build/web/modules/custom/test_extension/src to ' . self::PROJECT_ROOT . '/src.',
      ["Extension's code symlinked"],
    ];
  }

  public function testAssembleFailsWhenBuildDirectoryRemains(): void {
    self::envSet('DRUPAL_VERSION', '11');
    self::envSet('GITHUB_TOKEN', '');
    self::envSet('SYMFONY_DEPRECATIONS_HELPER', '');

    // remove_dir() walks the real directory, and the mocked unlink() leaves its
    // file in place, so rmdir() fails on a directory that is not empty.
    $project_dir = self::$tmp . '/assemble_' . uniqid();
    File::dump($project_dir . '/build/composer.json', '{}');
    chdir($project_dir);

    $this->setupAssembleMocks(['build_dir_remains' => TRUE]);
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-assemble', 1);

    $this->assertStringContainsString('Unable to remove directory build.', $output);
    $this->assertStringNotContainsString('Existing build directory removed', $output);
    $this->assertStringNotContainsString('Creating Drupal', $output);
  }

  public function testAssembleKeepsEmptiedBuildDirectory(): void {
    self::envSet('DRUPAL_VERSION', '11');
    self::envSet('GITHUB_TOKEN', '');
    self::envSet('SYMFONY_DEPRECATIONS_HELPER', '');

    // A volume mounted on 'build', as in the dev container, lets remove_dir()
    // empty the directory but not remove it. The mocked unlink() removes no
    // file, so the directory starts empty.
    $project_dir = self::$tmp . '/assemble_' . uniqid();
    File::mkdir($project_dir . '/build');
    chdir($project_dir);

    // The assembly goes on into the emptied directory, and a failing
    // 'create-project' ends it there.
    $this->setupAssembleMocks(['build_dir_remains' => TRUE, 'build_dir_emptied' => TRUE, 'create_project_result_code' => 1]);
    $this->mockFunction('rmdir', fn(string $dir): bool => $dir !== 'build' && \rmdir($dir));
    $modes = [];
    $this->mockFunction('chmod', function (string $path, int $mode) use (&$modes): bool {
      $modes[] = [$path, $mode];

      return TRUE;
    });
    $this->mockQuit(1);

    $output = $this->runCommand('eddy-assemble', 1);

    $this->assertStringContainsString('Existing build directory emptied.', $output);
    $this->assertStringNotContainsString('Unable to remove directory build.', $output);
    $this->assertDirectoryExists($project_dir . '/build');
    $this->assertSame([['build', 0700], ['build', 0755]], $modes, 'No other user can write to the directory while it is emptied or after it.');
    $this->assertStringContainsString('Creating Drupal 11 project.', $output);
  }

  /**
   * @param array<int, string> $listeners
   *   The command line of each process listening on the port, keyed by
   *   process ID.
   * @param array<int, int> $expected_killed
   *   The process IDs that are killed.
   * @param array<int, string> $expected_left
   *   The processes reported as left running, as '<pid> <command line>'.
   */
  #[DataProvider('dataProviderAssembleStopsRunningEnvironment')]
  public function testAssembleStopsRunningEnvironment(array $listeners, array $expected_killed, array $expected_left): void {
    self::envSet('DRUPAL_VERSION', '11');
    self::envSet('GITHUB_TOKEN', '');
    self::envSet('SYMFONY_DEPRECATIONS_HELPER', '');

    $this->setupAssembleMocks(['has_build_dir' => TRUE, 'listeners' => $listeners, 'killed' => $expected_killed]);

    $output = $this->runCommand('eddy-assemble');

    $this->assertStringContainsString('ASSEMBLE COMPLETE', $output);

    if ($expected_killed === []) {
      $this->assertStringNotContainsString('Stopping the running environment', $output);
      $this->assertStringNotContainsString('Services stopped', $output);
    }
    else {
      $this->assertMatchesRegularExpression('/supports PHP .*Stopping the running environment before replacing the build directory\..*Services stopped on port 8000\..*Removing existing build directory/s', $output, 'The environment stops after the checks and before the build directory is removed.');
    }

    if ($expected_left === []) {
      $this->assertStringNotContainsString('left running', $output);
    }
    else {
      $this->assertStringContainsString('Port 8000 is still in use by another process, which was left running:', $output);
    }

    foreach ($expected_left as $process) {
      $this->assertStringContainsString($process, $output);
    }
  }

  public static function dataProviderAssembleStopsRunningEnvironment(): \Iterator {
    $own = self::webserverCommandLine(self::PROJECT_ROOT);
    $other = self::webserverCommandLine('/www/other');

    yield 'nothing listens' => [[], [], []];
    yield 'the project server' => [[1234 => $own], [1234], []];
    yield 'the project server with a worker' => [[1234 => $own, 1235 => $own], [1234, 1235], []];
    yield 'a process whose command line cannot be read' => [[1234 => ''], [1234], []];
    yield 'the server of another project' => [[5678 => $other], [], []];
    yield 'the project server and another' => [[1234 => $own, 5678 => $other], [1234], ['5678 ' . $other]];
  }

  #[DataProvider('dataProviderAssembleWebserverPort')]
  public function testAssembleWebserverPort(?string $env_port, ?string $dotenv, string $expected_port, bool $running): void {
    self::envSet('DRUPAL_VERSION', '11');
    self::envSet('GITHUB_TOKEN', '');
    self::envSet('SYMFONY_DEPRECATIONS_HELPER', '');

    if ($env_port !== NULL) {
      self::envSet('WEBSERVER_PORT', $env_port);
    }

    $this->setupAssembleMocks([
      'dotenv' => $dotenv,
      'webserver_port' => $expected_port,
      'listeners' => $running ? [1234 => self::webserverCommandLine(self::PROJECT_ROOT, $expected_port)] : [],
      'killed' => $running ? [1234] : [],
    ]);

    $output = $this->runCommand('eddy-assemble');

    $this->assertSame($running, str_contains($output, 'Services stopped on port ' . $expected_port . '.'));
    $this->assertStringNotContainsString('Invalid WEBSERVER_PORT', $output);
    $this->assertStringContainsString('ASSEMBLE COMPLETE', $output);
  }

  public static function dataProviderAssembleWebserverPort(): \Iterator {
    yield 'default port' => [NULL, NULL, '8000', TRUE];
    yield 'port from the environment' => ['9000', NULL, '9000', TRUE];
    yield 'port from .env' => [NULL, "WEBSERVER_PORT=8123\n", '8123', TRUE];
    yield 'environment over .env' => ['9000', "WEBSERVER_PORT=8123\n", '9000', TRUE];
    yield 'malformed port' => ['abc', NULL, 'abc', FALSE];
  }

  /**
   * @param string|null $dotenv
   *   The content of '.env', or NULL for no file.
   * @param string|null $expected_auth
   *   The COMPOSER_AUTH that the command exports, or NULL for none.
   */
  #[DataProvider('dataProviderAssembleComposerAuth')]
  public function testAssembleComposerAuth(string $github_token, string $composer_auth, ?string $dotenv, ?string $expected_auth, bool $expected_token_passed): void {
    self::envSet('DRUPAL_VERSION', '11');
    self::envSet('GITHUB_TOKEN', $github_token);
    self::envSet('COMPOSER_AUTH', $composer_auth);
    self::envSet('SYMFONY_DEPRECATIONS_HELPER', '');

    $this->setupAssembleMocks(['github_token' => $github_token, 'dotenv' => $dotenv]);

    $output = $this->runCommand('eddy-assemble');

    $auth_calls = array_values(array_filter($this->putenvCalls, static fn(string $assignment): bool => str_starts_with($assignment, 'COMPOSER_AUTH=')));
    $this->assertSame($expected_auth === NULL ? [] : ['COMPOSER_AUTH=' . $expected_auth], $auth_calls);
    $this->assertSame($expected_token_passed, str_contains($output, 'GitHub token passed to Composer.'));
  }

  public static function dataProviderAssembleComposerAuth(): \Iterator {
    $own = '{"github-oauth":{"github.com":"own"}}';
    $dotenv_auth = '{"github-oauth":{"github.com":"dotenv"}}';

    yield 'token' => ['ghp_test123', '', NULL, '{"github-oauth":{"github.com":"ghp_test123"}}', TRUE];
    yield "token next to the caller's COMPOSER_AUTH" => ['ghp_test123', $own, NULL, NULL, FALSE];
    yield 'no token' => ['', '', NULL, NULL, FALSE];
    yield 'token from .env' => ['', '', "GITHUB_TOKEN=ghp_dotenv\n", '{"github-oauth":{"github.com":"ghp_dotenv"}}', TRUE];
    yield 'COMPOSER_AUTH from .env' => ['ghp_test123', '', 'COMPOSER_AUTH=' . $dotenv_auth . "\n", $dotenv_auth, FALSE];
    yield 'COMPOSER_AUTH loaded from .env into the environment' => ['ghp_test123', $dotenv_auth, 'COMPOSER_AUTH=' . $dotenv_auth . "\n", $dotenv_auth, FALSE];
    yield "the caller's COMPOSER_AUTH over .env" => ['', $own, 'COMPOSER_AUTH=' . $dotenv_auth . "\n", NULL, FALSE];
  }

  #[DataProvider('dataProviderAssemblePhpRequirement')]
  public function testAssemblePhpRequirement(?string $php_requirement, string $expected_message): void {
    self::envSet('DRUPAL_VERSION', '11');
    self::envSet('GITHUB_TOKEN', '');
    self::envSet('SYMFONY_DEPRECATIONS_HELPER', '');

    $this->setupAssembleMocks(['php_requirement' => $php_requirement]);

    $output = $this->runCommand('eddy-assemble');

    $this->assertStringContainsString('Checking PHP ' . self::phpVersion() . ' against Drupal 11.4.8.', $output);
    $this->assertStringContainsString(sprintf($expected_message, self::phpVersion()), $output);
    $this->assertStringContainsString('ASSEMBLE COMPLETE', $output);
  }

  public static function dataProviderAssemblePhpRequirement(): \Iterator {
    $supported = 'Drupal 11.4.8 supports PHP %s.';
    $skipped = 'Skipped the check: the PHP requirement of Drupal 11.4.8 is unknown. Composer checks it during the install.';

    yield 'supported' => ['>=8.1', $supported];
    yield 'supported by 1 of the alternatives' => ['<8.1 || >=8.1', $supported];
    yield 'core lookup fails' => [NULL, $skipped];
    yield 'constraint the check does not read' => ['^8.1', $skipped];
  }

  #[DataProvider('dataProviderAssemblePinsPhpPlatform')]
  public function testAssemblePinsPhpPlatform(array $extension_config, array $dev_composer_json, ?string $expected_platform): void {
    self::envSet('DRUPAL_VERSION', '11');
    self::envSet('GITHUB_TOKEN', '');
    self::envSet('SYMFONY_DEPRECATIONS_HELPER', '');

    $this->setupAssembleMocks(['extension_config' => $extension_config, 'dev_composer_json' => $dev_composer_json]);

    $output = $this->runCommand('eddy-assemble');

    $expected_check = $expected_platform === NULL ? sprintf('Drupal 11.4.8 supports PHP %s.', self::phpVersion()) : sprintf('Drupal 11.4.8 supports PHP %s and the platform PHP %s.', self::phpVersion(), $expected_platform);
    $this->assertStringContainsString($expected_check, $output);

    $expected_platform ??= self::phpVersion();
    $this->assertStringContainsString('PHP platform set to ' . $expected_platform . '.', $output);

    $last_write = end($this->capturedBuildComposerJson);
    $this->assertIsString($last_write);
    $build_json = json_decode($last_write, TRUE);
    $this->assertIsArray($build_json);
    /** @var array{config: array{platform: array{php: string}}} $build_json */

    $this->assertSame($expected_platform, $build_json['config']['platform']['php']);
  }

  public static function dataProviderAssemblePinsPhpPlatform(): \Iterator {
    $dev = ['require-dev' => ['drupal/coder' => '^8']];

    yield 'running PHP' => [[], $dev, NULL];
    yield 'platform from composer.json' => [['platform' => ['php' => '8.3.0']], $dev, '8.3.0'];
    yield 'platform from composer.dev.json' => [[], $dev + ['config' => ['platform' => ['php' => '8.4.0']]], '8.4.0'];
    yield 'composer.dev.json over composer.json' => [['platform' => ['php' => '8.3.0']], $dev + ['config' => ['platform' => ['php' => '8.4.0']]], '8.4.0'];
    yield 'empty platform' => [['platform' => ['php' => '']], $dev, NULL];
  }

  public function testAssembleMissingComposerJson(): void {
    self::envUnset('GITHUB_TOKEN');
    self::envUnset('SYMFONY_DEPRECATIONS_HELPER');

    $this->mockFunction('is_file', fn(): false => FALSE);

    $this->mockQuit(1);

    $output = $this->runCommand('eddy-assemble', 1);

    $this->assertStringContainsString('ASSEMBLE', $output);
    $this->assertStringContainsString('Missing composer.json file', $output);
  }

  /**
   * Get the PHP version that runs the tests, as the build reports it.
   */
  protected static function phpVersion(): string {
    return sprintf('%d.%d.%d', PHP_MAJOR_VERSION, PHP_MINOR_VERSION, PHP_RELEASE_VERSION);
  }

}
