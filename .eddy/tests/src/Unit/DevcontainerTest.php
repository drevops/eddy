<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use Opis\JsonSchema\Errors\ValidationError;
use AlexSkrypnyk\File\File;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

use function drupal_version_php_versions;
use function process;
use function sort_php_versions;

/**
 * Tests the dev container against the files that it has to agree with.
 *
 * The '.devcontainer/devcontainer.json' of a project names the image of a PHP
 * version, forwards the ports that 'start' picks from, installs the tooling and
 * keeps the build on a volume. The image comes from '.eddy/devcontainer/',
 * which the 'eddy-devcontainer.yml' workflow builds for each PHP version. Each
 * of these files stays valid when another changes, so the test reads them
 * together.
 *
 * The file is validated against the dev container schema from the
 * 'devcontainers/spec' repository, at commit
 * d424cc157e9a110f3bf67d311b46c7306d5a465d, kept in
 * 'fixtures/devcontainer/' so the test needs no network.
 *
 * 'remove_self' is always passed as FALSE, as in 'InstallProcessTest'.
 */
#[Group('p0')]
final class DevcontainerTest extends UnitTestCase {

  protected const string IMAGE = 'ghcr.io/drevops/eddy-devcontainer';

  public static function setUpBeforeClass(): void {
    self::envSet('SCRIPT_RUN_SKIP', '1');
    require_once self::rootDir() . '/install.php';
    parent::setUpBeforeClass();
  }

  protected function setUp(): void {
    parent::setUp();
    self::locationsCopy(self::rootDir(), self::$sut, [], [
      '.idea',
      '.logs',
      '.phpunit.cache',
      '.artifacts',
      'build',
      '.eddy',
    ]);
    chdir(self::$sut);
  }

  /**
   * @param array<int, string> $drupal_versions
   */
  #[DataProvider('dataProviderPhpVersion')]
  public function testPhpVersion(array $drupal_versions): void {
    $this->install($drupal_versions, ['ahoy']);

    $legs = self::value(Yaml::parse(File::read(self::$sut . '/.github/workflows/test.yml')), 'jobs', 'test', 'strategy', 'matrix', 'include');
    $this->assertIsArray($legs);

    $versions = [];

    foreach ($legs as $leg) {
      $name = self::value($leg, 'name');
      $php_version = self::value($leg, 'php-version');
      $this->assertIsString($name);
      $this->assertIsScalar($php_version);

      if (str_starts_with($name, 'test-php-min-')) {
        $versions[] = (string) $php_version;
      }
    }

    $this->assertNotSame([], $versions, 'test.yml has no test-php-min-* job.');
    $lowest = sort_php_versions(array_unique($versions))[0];

    $this->assertSame(self::IMAGE . ':' . $lowest, self::devcontainer()['image'] ?? NULL, 'The dev container must start the image of the PHP version that the test-php-min-* jobs run.');
  }

  public static function dataProviderPhpVersion(): \Iterator {
    yield 'd10' => [['10']];
    yield 'd11' => [['11']];
    yield 'd12' => [['12']];
    yield 'd10, d11' => [['10', '11']];
    yield 'd11, d12' => [['11', '12']];
    yield 'd10, d11, d12' => [['10', '11', '12']];
  }

  public function testWorkflowBuildsEveryPhpVersion(): void {
    $workflow = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/eddy-devcontainer.yml'));

    $this->assertSame(self::IMAGE, self::value($workflow, 'env', 'IMAGE'), 'The workflow must publish the image that the dev container names.');

    $php_versions = sort_php_versions(array_values(array_unique(array_merge(...array_values(drupal_version_php_versions())))));

    foreach (['eddy-devcontainer-build', 'eddy-devcontainer-publish'] as $job) {
      $this->assertSame($php_versions, self::value($workflow, 'jobs', $job, 'strategy', 'matrix', 'php'), sprintf('The %s job must cover every PHP version that a Drupal major supports.', $job));
    }

    $this->assertSame(['amd64', 'arm64'], self::value($workflow, 'jobs', 'eddy-devcontainer-build', 'strategy', 'matrix', 'arch'));
  }

  public function testPortsCoverFreePortRange(): void {
    $this->install(['10', '11'], ['ahoy']);

    $defaults = [];

    foreach ((new \ReflectionFunction('DrevOps\Eddy\Tooling\find_free_port'))->getParameters() as $parameter) {
      $defaults[$parameter->getName()] = $parameter->getDefaultValue();
    }

    $this->assertIsInt($defaults['start'] ?? NULL);
    $this->assertIsInt($defaults['max_attempts'] ?? NULL);
    $range = sprintf('%d-%d', $defaults['start'], $defaults['start'] + $defaults['max_attempts'] - 1);

    $this->assertSame([$range], array_keys((array) (self::devcontainer()['portsAttributes'] ?? [])), 'The dev container must forward every port that start picks from.');
  }

  public function testPostCreateCommandInstallsTooling(): void {
    $this->install(['10', '11'], []);

    $command = self::devcontainer()['postCreateCommand'] ?? NULL;
    $this->assertIsString($command);
    $this->assertStringEndsWith('&& scripts/eddy-tooling', $command, 'The dev container must install the tooling commands once it starts.');
    $this->assertFileExists(self::$sut . '/scripts/eddy-tooling');
    $this->assertStringStartsWith('sudo chown vscode:vscode build ', $command, 'The build volume, which Docker creates as root, must belong to the container user.');
  }

  /**
   * @param array<int, string> $command_wrapper
   */
  #[DataProvider('dataProviderAhoy')]
  public function testAhoy(array $command_wrapper, bool $expected): void {
    $this->install(['10', '11'], $command_wrapper);

    $repositories = array_column((array) (self::devcontainer()['features'] ?? []), 'repo');

    $this->assertSame($expected, in_array('ahoy-cli/ahoy', $repositories, TRUE), $expected ? 'The dev container must install Ahoy when Ahoy is the command wrapper.' : 'The dev container must not install Ahoy without the Ahoy wrapper.');
    $this->assertSame($expected, File::exists(self::$sut . '/.ahoy.yml'));
  }

  public static function dataProviderAhoy(): \Iterator {
    yield 'ahoy' => [['ahoy'], TRUE];
    yield 'makefile' => [['makefile'], FALSE];
    yield 'both wrappers' => [['ahoy', 'makefile'], TRUE];
    yield 'no wrapper' => [[], FALSE];
  }

  public function testBuildOnVolume(): void {
    $this->install(['10', '11'], ['ahoy']);

    $this->assertContains('source=eddy-build-${devcontainerId},target=${containerWorkspaceFolder}/build,type=volume', (array) (self::devcontainer()['mounts'] ?? []), 'The build must sit on a volume, where file locks work.');

    // The Rector cache sits in the build, so the build volume holds it.
    $this->assertStringContainsString("\$cache_dir = __DIR__ . '/.rector';", File::read(self::$sut . '/rector.php'));
    $this->assertMatchesRegularExpression("/^\\s+'rector\\.php',\$/m", File::read(self::toolingDir() . '/src/eddy-assemble'), 'eddy-assemble must copy rector.php into the build.');
  }

  public function testImage(): void {
    $dir = self::rootDir() . '/.eddy/devcontainer';
    $check = File::read($dir . '/check.sh');
    $install = File::read($dir . '/install.sh');

    preg_match('/^for extension in (.+); do$/m', $check, $matches);
    $extensions = explode(' ', $matches[1] ?? '');

    foreach (['sodium', 'pcov', 'xdebug'] as $extension) {
      $this->assertContains($extension, $extensions, sprintf('The image check must find the %s extension.', $extension));
    }

    $this->assertStringContainsString("xdebug.mode=off\\n' > /usr/local/etc/php/conf.d/", $install, 'The image must turn Xdebug off in an ini file.');
    $this->assertStringNotContainsString('XDEBUG_MODE=', $install, 'XDEBUG_MODE would override the flag that XDEBUG=1 passes.');
    $this->assertStringContainsString('tools+=(node npm)', $check, 'The image check must find Node.js and npm.');

    $definition = self::jsonc(File::read($dir . '/devcontainer.json'));
    $this->assertArrayHasKey('ghcr.io/devcontainers/features/node:1', (array) ($definition['features'] ?? []), 'The image must have Node.js.');
    $this->assertSame('127.0.0.1', self::value($definition, 'containerEnv', 'WEBSERVER_HOST'), 'start must listen where a port forward connects.');
    $this->assertSame('vscode', $definition['remoteUser'] ?? NULL, 'The postCreateCommand hands the build volume to the vscode user.');
  }

  /**
   * @param array<int, string> $command_wrapper
   */
  #[DataProvider('dataProviderSchema')]
  public function testSchema(string $file, array $command_wrapper): void {
    if ($file === '') {
      $this->install(['10', '11'], $command_wrapper);
      $file = self::$sut . '/.devcontainer/devcontainer.json';
    }
    else {
      $file = self::rootDir() . '/' . $file;
    }

    $data = json_decode((string) json_encode(self::jsonc(File::read($file))));
    $result = (new Validator())->validate($data, File::read(self::fixturesDir() . '/devcontainer/devContainer.base.schema.json'));
    $error = $result->error();

    $this->assertTrue($result->isValid(), $error instanceof ValidationError ? (string) json_encode((new ErrorFormatter())->format($error), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : '');
  }

  public static function dataProviderSchema(): \Iterator {
    yield 'project, ahoy' => ['', ['ahoy']];
    yield 'project, makefile' => ['', ['makefile']];
    yield 'template' => ['.devcontainer/devcontainer.json', []];
    yield 'image' => ['.eddy/devcontainer/devcontainer.json', []];
  }

  #[DataProvider('dataProviderOptIn')]
  public function testOptIn(bool $remove): void {
    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], [], FALSE, FALSE, remove_devcontainer: $remove);

    $renovate = json_decode(File::read(self::$sut . '/renovate.json'), TRUE);
    $this->assertIsArray($renovate);

    $this->assertSame(!$remove, File::exists(self::$sut . '/.devcontainer/devcontainer.json'));
    $this->assertSame(!$remove, in_array('devcontainer', (array) $renovate['enabledManagers'], TRUE), 'Renovate updates the image and the features of a dev container only.');
    $this->assertSame(!$remove, str_contains(File::read(self::$sut . '/.gitattributes'), "\n.devcontainer      export-ignore\n"), 'Drupal.org packages leave the dev container out.');
    $this->assertSame(!$remove, str_contains(File::read(self::$sut . '/CONTRIBUTING.md'), '[dev container]'));

    if (!$remove) {
      $content = File::read(self::$sut . '/.devcontainer/devcontainer.json');
      $this->assertStringNotContainsString('#;', $content, 'The dev container keeps a marker line.');
      $this->assertStringNotContainsString("\n\n", $content, 'The dev container holds a blank line.');
      $this->assertStringContainsString('"name": "My Extension"', $content, 'The dev container is named after the extension.');
    }
  }

  public static function dataProviderOptIn(): \Iterator {
    yield 'added' => [FALSE];
    yield 'left out' => [TRUE];
  }

  /**
   * Install the template with the dev container.
   *
   * @param array<int, string> $drupal_versions
   *   The Drupal majors.
   * @param array<int, string> $command_wrapper
   *   The command wrappers.
   */
  protected function install(array $drupal_versions, array $command_wrapper): void {
    process('My Extension', 'my_extension', 'module', $drupal_versions, $command_wrapper, [], FALSE, FALSE, remove_devcontainer: FALSE);
  }

  /**
   * Read the dev container of the installed project.
   *
   * @return array<mixed>
   *   The configuration.
   */
  protected static function devcontainer(): array {
    return self::jsonc(File::read(self::$sut . '/.devcontainer/devcontainer.json'));
  }

  /**
   * Read a nested value.
   *
   * @param mixed $data
   *   The decoded data.
   * @param string ...$keys
   *   The keys from the outermost to the innermost.
   *
   * @return mixed
   *   The value, or NULL when a key is missing.
   */
  protected static function value(mixed $data, string ...$keys): mixed {
    foreach ($keys as $key) {
      if (!is_array($data) || !array_key_exists($key, $data)) {
        return NULL;
      }

      $data = $data[$key];
    }

    return $data;
  }

  /**
   * Decode a 'devcontainer.json', whose comments each fill a line.
   *
   * @return array<mixed>
   *   The configuration.
   */
  protected static function jsonc(string $content): array {
    $json = (string) preg_replace('#^\s*//.*\n#m', '', $content);
    $decoded = json_decode($json, TRUE);

    if (!is_array($decoded)) {
      self::fail('The dev container configuration does not parse: ' . json_last_error_msg());
    }

    return $decoded;
  }

}
