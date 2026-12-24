<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Tests\Traits\InstallerTrait;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests the dev container against the files that it has to agree with.
 *
 * The '.devcontainer/devcontainer.json' of a project names the image of a PHP
 * version, forwards the ports that 'start' picks from, installs the tooling and
 * keeps the build on a volume. The image comes from the Dockerfile in
 * '.eddy/devcontainer/', which the 'eddy-publish-devcontainer.yml' workflow
 * builds for each PHP version and tests with its 'goss.yaml'. Each of these
 * files stays valid when another changes, so the test reads them together.
 *
 * The file is validated against the dev container schema from the
 * 'devcontainers/spec' repository, at commit
 * d424cc157e9a110f3bf67d311b46c7306d5a465d, kept in
 * 'fixtures/devcontainer/' so the test needs no network.
 *
 * The projects come from the built installer, and so do the Drupal majors and
 * the PHP versions that the image files have to cover.
 */
#[Group('p0')]
final class DevcontainerTest extends UnitTestCase {

  use InstallerTrait;

  protected const string IMAGE_PREFIX = 'ghcr.io/drevops/eddy-devcontainer-php';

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
    $lowest = self::sortVersions($versions)[0];

    // A checkout has no template version, so its project names the release
    // that the template names.
    $this->assertSame(self::IMAGE_PREFIX . $lowest . ':' . self::templateTag(), self::projectImage(), 'The dev container must start the image of the PHP version that the test-php-min-* jobs run.');
  }

  /**
   * The template names an image that a release published.
   *
   * 'canary' moves on every push to 'main', so a project that names it gets
   * a different image each time its container is created. A digest can follow
   * the tag.
   */
  public function testTemplateNamesRelease(): void {
    $image = self::jsonc(File::read(self::rootDir() . '/.devcontainer/devcontainer.json'))['image'] ?? NULL;
    $this->assertIsString($image);

    $this->assertMatchesRegularExpression('#^' . preg_quote(self::IMAGE_PREFIX, '#') . '8\.3:\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?(@sha256:[0-9a-f]{64})?$#', $image, 'The template must name the image of a release.');
  }

  /**
   * A project names the tag of the template, and its digest.
   *
   * A patch release can name the images of an earlier release of its minor,
   * and its own version has no image then. The project runs the image of the
   * template, so the digest pins the same image.
   */
  public function testProjectKeepsTemplateTag(): void {
    $this->install(['11'], ['ahoy']);

    $this->assertSame(self::jsonc(File::read(self::rootDir() . '/.devcontainer/devcontainer.json'))['image'] ?? NULL, self::devcontainer()['image'] ?? NULL);
  }

  public static function dataProviderPhpVersion(): \Iterator {
    yield 'd11' => [['11']];
    yield 'd12' => [['12']];
    yield 'd11, d12' => [['11', '12']];
  }

  public function testWorkflowBuildsEveryPhpVersion(): void {
    $workflow = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/eddy-publish-devcontainer.yml'));

    $this->assertSame(self::IMAGE_PREFIX, self::value($workflow, 'env', 'IMAGE_PREFIX'), 'The workflow must publish the images that the dev container names.');

    $php_versions = $this->supportedPhpVersions();

    foreach (['eddy-publish-devcontainer-push-digest', 'eddy-publish-devcontainer-build-image', 'eddy-publish-devcontainer-push-image'] as $job) {
      $this->assertSame($php_versions, self::value($workflow, 'jobs', $job, 'strategy', 'matrix', 'php'), sprintf('The %s job must cover every PHP version that a Drupal major supports.', $job));
    }

    foreach (['eddy-publish-devcontainer-push-digest', 'eddy-publish-devcontainer-build-image'] as $job) {
      $this->assertSame(['amd64', 'arm64'], self::value($workflow, 'jobs', $job, 'strategy', 'matrix', 'arch'));
    }

    $step = self::releaseStep('Check dev container images');
    $this->assertSame(self::IMAGE_PREFIX, self::value($step, 'env', 'IMAGE_PREFIX'), 'The release must check the images that the dev container names.');
    $this->assertSame(implode(' ', $php_versions), self::value($step, 'env', 'PHP_VERSIONS'), 'The release must check the image of every PHP version that a Drupal major supports.');
  }

  /**
   * The images of a version are released before its tag, which checks them.
   *
   * A tag push starts the release, so an image that the tag pushed itself
   * could still be building when the installer that names it is published.
   */
  public function testWorkflowReleasesImagesBeforeTag(): void {
    $workflow = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/eddy-publish-devcontainer.yml'));

    $this->assertSame(['branches' => ['main']], self::value($workflow, 'on', 'push'), 'Only a push to main and a release run push images, never a tag.');
    $this->assertNotNull(self::value($workflow, 'on', 'workflow_dispatch', 'inputs', 'version'), 'A manual run must take the version to release.');
    $this->assertFalse(self::value($workflow, 'on', 'workflow_dispatch', 'inputs', 'version', 'required'), 'A manual run without a version builds and tests only.');

    $check = 'eddy-publish-devcontainer-check-version';
    $this->assertSame($check, self::value($workflow, 'jobs', 'eddy-publish-devcontainer-lint-dockerfile', 'needs'), 'The version must be checked before the builds start.');
    $this->assertSame([$check, 'eddy-publish-devcontainer-push-digest', 'eddy-publish-devcontainer-build-image'], self::value($workflow, 'jobs', 'eddy-publish-devcontainer-push-image', 'needs'));

    $environment = self::value($workflow, 'jobs', 'eddy-publish-devcontainer-push-image', 'environment');
    $this->assertIsString($environment);
    $this->assertStringContainsString("inputs.version != '' && 'devcontainer-release'", $environment, 'The push job of a release run must wait for the approval of the devcontainer-release environment.');

    $push_steps = (array) self::value($workflow, 'jobs', 'eddy-publish-devcontainer-push-image', 'steps');
    $recheck = array_values(array_filter($push_steps, static fn(mixed $step): bool => is_array($step) && ($step['id'] ?? NULL) === 'version'));
    $this->assertCount(1, $recheck, 'The push job must check the version again after the approval.');
    $recheck_run = self::value($recheck[0], 'run');
    $this->assertIsString($recheck_run);
    $this->assertSame('.eddy/ci/recheck-devcontainer-version.sh', $recheck_run, "The push job must stop on a version that was published while it waited, and keep 'latest' on a newer image.");

    $group = self::value($workflow, 'jobs', 'eddy-publish-devcontainer-push-image', 'concurrency', 'group');
    $this->assertIsString($group);
    $this->assertStringContainsString("inputs.version != ''", $group, 'Release runs must tag each image one after another.');

    $release = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/eddy-release.yml'));
    $this->assertSame(['tags' => ['[0-9]+.[0-9]+.[0-9]+', '[0-9]+.[0-9]+.[0-9]+-*']], self::value($release, 'on', 'push'));
    $this->assertSame('eddy-release-check-tag-and-tooling', self::value($release, 'jobs', 'eddy-release-build-installer', 'needs'), 'The images must be checked before the installer is built.');

    $steps = array_column((array) self::value($release, 'jobs', 'eddy-release-check-tag-and-tooling', 'steps'), 'name');
    $tag_index = array_search('Check dev container tag', $steps, TRUE);
    $this->assertIsInt($tag_index);
    $this->assertSame('Check dev container images', $steps[$tag_index + 1] ?? NULL, 'The tag must be picked right before the images are checked.');

    $tag_step = self::releaseStep('Check dev container tag');
    $this->assertSame('devcontainer-tag', self::value($tag_step, 'id'));

    $image_step = self::releaseStep('Check dev container images');
    $this->assertSame('${{ steps.devcontainer-tag.outputs.tag }}', self::value($image_step, 'env', 'IMAGE_TAG'), 'The release must check the images of the tag that the template names.');

    $this->assertSame('.eddy/ci/check-devcontainer-tag.sh', self::value($tag_step, 'run'), 'The release must pick the tag with the script that its bats tests cover.');
    $this->assertSame('.eddy/ci/check-devcontainer-images.sh', self::value($image_step, 'run'), 'The release must check the images with the script that its bats tests cover.');
  }

  /**
   * The job that tests the images can't push them.
   *
   * The tests run Composer packages and the code of a pull request, and the
   * token of a job reaches every process in it.
   */
  public function testWorkflowTestsWithoutPushToken(): void {
    $workflow = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/eddy-publish-devcontainer.yml'));
    $push = 'eddy-publish-devcontainer-push-digest';
    $test = 'eddy-publish-devcontainer-build-image';

    $this->assertSame(['contents' => 'read', 'packages' => 'read'], self::value($workflow, 'jobs', $test, 'permissions'));
    $this->assertSame(['contents' => 'read', 'packages' => 'write'], self::value($workflow, 'jobs', $push, 'permissions'));
    $this->assertSame(self::value($workflow, 'jobs', 'eddy-publish-devcontainer-push-image', 'if'), self::value($workflow, 'jobs', $push, 'if'), 'Both jobs that write packages must skip the same runs.');

    $steps = (array) self::value($workflow, 'jobs', $push, 'steps');

    foreach ($steps as $step) {
      $run = self::value($step, 'run') ?? '';
      $this->assertIsString($run);
      $this->assertDoesNotMatchRegularExpression('/\b(composer|npm|npx|php)\b/', $run, 'The job that pushes the images must run no package.');
    }

    $builds = array_values(array_filter($steps, static fn(mixed $step): bool => self::value($step, 'id') === 'push'));
    $this->assertCount(1, $builds);
    $this->assertSame("\${{ inputs.version != '' }}", self::value($builds[0], 'with', 'no-cache'), 'A release run must build without the cache that other jobs can write.');

    foreach (['cache-from', 'cache-to'] as $input) {
      $cache = self::value($builds[0], 'with', $input);
      $this->assertIsString($cache);
      $this->assertStringStartsWith("\${{ inputs.version == '' && ", $cache, 'A release run must not use the cache that other jobs can write.');
    }
  }

  /**
   * The workflow labels the images and their indexes as the Dockerfile does.
   *
   * 'docker/metadata-action' fills the labels and the annotations from the
   * repository, which describes the template, so the workflow lists the labels
   * of the Dockerfile in their place. The repository's source URL is the same.
   */
  public function testWorkflowKeepsDockerfileLabels(): void {
    preg_match_all('/(org\.opencontainers\.image\.[a-z]+)="([^"]*)"/', File::read(self::rootDir() . '/.eddy/devcontainer/Dockerfile'), $matches);
    $labels = array_combine($matches[1], $matches[2]);
    $this->assertSame('https://github.com/drevops/eddy', $labels['org.opencontainers.image.source'] ?? NULL);
    unset($labels['org.opencontainers.image.source']);
    ksort($labels);

    $workflow = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/eddy-publish-devcontainer.yml'));

    foreach (['eddy-publish-devcontainer-push-digest' => 'labels', 'eddy-publish-devcontainer-build-image' => 'labels', 'eddy-publish-devcontainer-push-image' => 'annotations'] as $job => $input) {
      $steps = array_values(array_filter((array) self::value($workflow, 'jobs', $job, 'steps'), static fn(mixed $step): bool => is_array($step) && ($step['id'] ?? NULL) === 'meta'));
      $this->assertCount(1, $steps, sprintf('The %s job must have 1 metadata step.', $job));
      $lines = self::value($steps[0], 'with', $input);
      $this->assertIsString($lines);

      $listed = [];

      foreach (array_filter(explode("\n", $lines)) as $line) {
        [$key, $value] = explode('=', $line, 2) + ['', ''];
        $listed[$key] = $value;
      }

      ksort($listed);
      $this->assertSame($labels, $listed, sprintf('The %s of the %s job must match the labels of the Dockerfile.', $input, $job));
    }
  }

  /**
   * Every image that a project can name gets a generated project tested in it.
   */
  public function testWorkflowTestsEveryProjectImage(): void {
    $workflow = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/eddy-publish-devcontainer.yml'));
    $include = self::value($workflow, 'jobs', 'eddy-publish-devcontainer-build-image', 'strategy', 'matrix', 'include');
    $this->assertIsArray($include);

    $tested = [];

    foreach ($include as $leg) {
      if (self::value($leg, 'project') === TRUE) {
        $this->assertSame('amd64', self::value($leg, 'arch'), 'The project test runs on an amd64 leg.');
        $php = self::value($leg, 'php');
        $this->assertIsString($php);
        $tested[] = $php;
      }
    }

    $named = [];

    foreach (self::installerHelpOptions(self::installerHelp(), 'INSTALL_DRUPAL_VERSION') as $major) {
      $dir = self::$tmp . '/drupal-' . $major;
      self::locationsCopy(self::$sut, $dir);
      $this->install([$major], [], dir: $dir);

      $image = self::devcontainer($dir)['image'] ?? NULL;
      $this->assertIsString($image);
      $this->assertSame(1, preg_match('/-php([\d.]+):/', $image, $matches), 'The dev container must name the PHP version of its image.');
      $named[] = $matches[1] ?? '';
    }

    $this->assertSame(self::sortVersions($named), self::sortVersions($tested), 'Each image that a project can name needs a leg that tests a project in it.');
  }

  public function testDockerfileHasStageOfEveryPhpVersion(): void {
    $dockerfile = File::read(self::rootDir() . '/.eddy/devcontainer/Dockerfile');
    $php_versions = $this->supportedPhpVersions();

    foreach ($php_versions as $php_version) {
      $this->assertMatchesRegularExpression('#^FROM mcr\.microsoft\.com/devcontainers/php:' . preg_quote($php_version, '#') . '-trixie@sha256:[0-9a-f]{64} AS php' . preg_quote($php_version, '#') . '$#m', $dockerfile, sprintf('The Dockerfile must have a digest-pinned stage for PHP %s.', $php_version));
    }

    $this->assertStringContainsString("\nFROM php\${PHP_VERSION}\n", $dockerfile, 'The image must build from the stage of its PHP version.');
  }

  /**
   * Renovate finds every version and checksum that a 'renovate:' comment marks.
   *
   * A checksum pinned next to a version is captured as the digest of that
   * version, so a version update also updates the checksum.
   *
   * @param string $file
   *   The file, relative to the repository root.
   * @param int $expected_digests
   *   The number of pinned checksums and image digests in the file that
   *   Renovate updates.
   */
  #[DataProvider('dataProviderRenovateTracksEveryVersion')]
  public function testRenovateTracksEveryVersion(string $file, int $expected_digests): void {
    $manager = self::renovateCommentManager();

    $file_patterns = array_filter((array) ($manager['managerFilePatterns'] ?? []), static fn(mixed $pattern): bool => is_string($pattern) && preg_match('#' . str_replace('#', '\#', trim($pattern, '/')) . '#', $file) === 1);
    $this->assertNotSame([], $file_patterns, sprintf('The regex custom manager must read %s.', $file));

    $content = File::read(self::rootDir() . '/' . $file);
    $comments = preg_match_all('#^\s*(?:\#|//) renovate: #m', $content);
    $this->assertIsInt($comments);
    $this->assertGreaterThan(0, $comments);

    $values = [];
    $digests = [];

    foreach ((array) ($manager['matchStrings'] ?? []) as $match_string) {
      $this->assertIsString($match_string);
      preg_match_all('~' . str_replace('~', '\~', $match_string) . '~', $content, $matches);
      $values = array_merge($values, $matches['currentValue']);
      $digests = array_merge($digests, array_filter($matches['currentDigest'] ?? [], static fn(string $digest): bool => $digest !== ''));
    }

    $this->assertCount($comments, $values, sprintf('Every "# renovate:" comment in %s must mark a version that the custom manager finds.', $file));

    foreach ($values as $value) {
      $this->assertMatchesRegularExpression('/^(v?\d+(\.\d+)*|latest)$/', $value, 'The custom manager must read a version.');
    }

    preg_match_all('/^\s*(?:sha256=|[A-Z0-9_]+_SHA256:\s*|[A-Z0-9_]+_IMAGE:\s*\S+@sha256:|const [A-Z0-9_]+_IMAGE = \'\S+@sha256:)[0-9a-f]{64}\b/m', $content, $matches);
    $pins = count($matches[0]);
    $this->assertSame($expected_digests, $pins, sprintf('%s must pin %d checksums and image digests that Renovate updates.', $file, $expected_digests));
    $this->assertCount($pins, $digests, sprintf('Every checksum and image digest pinned in %s must follow a version that a "# renovate:" comment marks.', $file));

    foreach ($digests as $digest) {
      $this->assertMatchesRegularExpression('/^(sha256:)?[0-9a-f]{64}$/', $digest, 'The custom manager must read a SHA-256 digest.');
    }
  }

  public static function dataProviderRenovateTracksEveryVersion(): \Iterator {
    yield 'Dockerfile' => ['.eddy/devcontainer/Dockerfile', 2];
    yield 'audit workflow' => ['.github/workflows/audit.yml', 1];
    yield 'workflow' => ['.github/workflows/eddy-publish-devcontainer.yml', 2];
    yield 'test workflow' => ['.github/workflows/eddy-test.yml', 3];
    yield 'browser start' => ['.eddy/tooling/src/eddy-browser-start', 1];
  }

  /**
   * Renovate moves the commit of the Node.js release keys of the image.
   */
  public function testRenovateTracksNodeReleaseKeys(): void {
    $renovate = json_decode(File::read(self::rootDir() . '/renovate.json'), TRUE);
    $this->assertIsArray($renovate);
    $managers = array_values(array_filter((array) ($renovate['customManagers'] ?? []), static fn(mixed $manager): bool => is_array($manager) && ($manager['depNameTemplate'] ?? NULL) === 'nodejs/release-keys'));
    $this->assertCount(1, $managers, 'renovate.json must hold 1 regex custom manager for the Node.js release keys.');
    $manager = $managers[0];

    $this->assertSame('git-refs', $manager['datasourceTemplate'] ?? NULL);
    $this->assertSame('https://github.com/nodejs/release-keys', $manager['packageNameTemplate'] ?? NULL);
    $this->assertSame('main', $manager['currentValueTemplate'] ?? NULL);
    $this->assertSame(['/^\.eddy/devcontainer/Dockerfile$/'], $manager['managerFilePatterns'] ?? NULL);

    $dockerfile = File::read(self::rootDir() . '/.eddy/devcontainer/Dockerfile');
    $match_strings = (array) ($manager['matchStrings'] ?? []);
    $this->assertCount(1, $match_strings);
    $this->assertIsString($match_strings[0]);
    preg_match_all('~' . str_replace('~', '\~', $match_strings[0]) . '~', $dockerfile, $matches);
    $this->assertCount(1, $matches['currentDigest'], 'The manager must find the release keys commit once.');
    $this->assertStringContainsString('/nodejs/release-keys/${keys}/', $dockerfile, 'The image must download the keyring of the pinned commit.');
  }

  public function testTestWorkflowInstallsImageAhoy(): void {
    $found = preg_match('#depName=ahoy-cli/ahoy\n(?:\#.*\n)*RUN version=(v\d+\.\d+\.\d+) && \\\\\n\s+sha256=([0-9a-f]{64}) #', File::read(self::rootDir() . '/.eddy/devcontainer/Dockerfile'), $matches);
    $this->assertSame(1, $found, 'The image must install a pinned Ahoy release.');
    $image_release = [$matches[1] ?? '', $matches[2] ?? ''];

    $workflow = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/eddy-test.yml'));
    $steps = self::value($workflow, 'jobs', 'eddy-test-tooling', 'steps');
    $this->assertIsArray($steps);
    $releases = [];

    foreach ($steps as $step) {
      if (self::value($step, 'name') === 'Install Ahoy') {
        $releases[] = [self::value($step, 'env', 'AHOY_VERSION'), self::value($step, 'env', 'AHOY_CHECKSUMS_SHA256')];
      }
    }

    $this->assertSame([$image_release], $releases, 'CI must install the Ahoy release that the dev container image ships, in 1 step.');
  }

  public function testPortsCoverFreePortRange(): void {
    $this->install(['11', '12'], ['ahoy']);

    // 'start' passes its own scan start, and the scan runs for as many ports
    // as 'find_free_port()' tries by default.
    $start = preg_match("/resolve_port_value\\('WEBSERVER_PORT', '\\d+', \\\$auto_discover, (\\d+),/", File::read(self::toolingDir() . '/src/helpers.php'), $matches) === 1 ? (int) $matches[1] : NULL;
    $this->assertIsInt($start, 'The tooling resolves the webserver port with no scan start.');

    $max_attempts = NULL;

    foreach ((new \ReflectionFunction('DrevOps\Eddy\Tooling\find_free_port'))->getParameters() as $parameter) {
      if ($parameter->getName() === 'max_attempts') {
        $max_attempts = $parameter->getDefaultValue();
      }
    }

    $this->assertIsInt($max_attempts);
    $range = sprintf('%d-%d', $start, $start + $max_attempts - 1);

    $this->assertSame([$range], array_keys((array) (self::devcontainer()['portsAttributes'] ?? [])), 'The dev container must forward every port that start picks from.');
  }

  public function testPostCreateCommandInstallsTooling(): void {
    $this->install(['11', '12'], []);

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
  public function testAhoy(array $command_wrapper): void {
    $this->install(['11', '12'], $command_wrapper);

    // A feature installs its tool each time a container is created, which a
    // feature that calls the GitHub API can't do once the rate limit is hit.
    $this->assertArrayNotHasKey('features', self::devcontainer(), 'The image must install Ahoy, so the dev container needs no feature.');

    $dir = self::rootDir() . '/.eddy/devcontainer';
    $this->assertMatchesRegularExpression('#depName=ahoy-cli/ahoy\nRUN version=v\d+\.\d+\.\d+ #', File::read($dir . '/Dockerfile'), 'The image must install a Renovate-tracked Ahoy release.');
    $this->assertStringContainsString('for tool in ahoy ', File::read($dir . '/goss.yaml'), 'The image test must find Ahoy.');
  }

  public static function dataProviderAhoy(): \Iterator {
    yield 'ahoy' => [['ahoy']];
    yield 'makefile' => [['makefile']];
    yield 'both wrappers' => [['ahoy', 'makefile']];
    yield 'no wrapper' => [[]];
  }

  public function testBuildOnVolume(): void {
    $this->install(['11', '12'], ['ahoy']);

    $this->assertContains('source=eddy-build-${devcontainerId},target=${containerWorkspaceFolder}/build,type=volume', (array) (self::devcontainer()['mounts'] ?? []), 'The build must sit on a volume, where file locks work.');

    // The Rector cache sits in the build, so the build volume holds it.
    $this->assertStringContainsString("\$cache_dir = __DIR__ . '/.rector';", File::read(self::toolingDir() . '/assets/rector.php'));
    $this->assertContains('rector.php', constant('DrevOps\Eddy\Tooling\TOOL_CONFIG_FILES'), 'eddy-assemble must copy rector.php into the build.');
  }

  /**
   * The image generates the host locales that a terminal can set.
   *
   * A terminal can set the host's locale before 'LC_ALL' applies, so the
   * locale has to exist, and an environment that the file sets can't stop it.
   */
  public function testLocale(): void {
    $this->install(['11', '12'], ['ahoy']);

    $this->assertArrayNotHasKey('remoteEnv', self::devcontainer(), 'The locale must come from the image, as remoteEnv does not reach a terminal.');

    $dir = self::rootDir() . '/.eddy/devcontainer';
    $dockerfile = File::read($dir . '/Dockerfile');
    $goss = self::value(Yaml::parse(File::read($dir . '/goss.yaml')), 'command', 'locale', 'exec');
    $this->assertIsString($goss, 'The image test must check the locales.');

    $this->assertSame(1, preg_match('/^RUN sed .+en_\(([A-Z|]+)\).+ \/etc\/locale\.gen && \\\\$/m', $dockerfile, $matches), 'The image must enable the English locales.');
    $this->assertStringContainsString("\n    locale-gen > /dev/null\n", $dockerfile, 'The image must generate the locales it enables.');
    $locales = array_map(static fn(string $region): string => 'en_' . $region, explode('|', $matches[1] ?? ''));
    $this->assertStringContainsString('for name in ' . implode(' ', $locales) . '; do', $goss, 'The image test must check every locale that the image generates.');
    $this->assertStringStartsWith('env -u LC_ALL ', $goss, 'Bash warns about a missing locale only while LC_ALL is unset.');
  }

  public function testImage(): void {
    $dir = self::rootDir() . '/.eddy/devcontainer';
    $dockerfile = File::read($dir . '/Dockerfile');
    $goss = Yaml::parse(File::read($dir . '/goss.yaml'));

    $extensions = (array) self::value($goss, 'command', 'php extensions', 'stdout');

    foreach (['sodium', 'pcov', 'xdebug', 'zip'] as $extension) {
      $this->assertContains('/^' . $extension . '$/', $extensions, sprintf('The image test must find the %s extension.', $extension));
    }

    $this->assertStringContainsString("printf 'xdebug.mode=off\\nmemory_limit=-1\\n' > \"\${PHP_INI_DIR}/conf.d/", $dockerfile, 'The image must turn Xdebug off and lift the memory limit, as CI does, in an ini file.');
    $this->assertSame(['/^-1$/'], self::value($goss, 'command', 'php memory limit', 'stdout'));
    $this->assertStringNotContainsString('XDEBUG_MODE=', $dockerfile, 'XDEBUG_MODE would override the flag that XDEBUG=1 passes.');
    $this->assertStringContainsString("\nENV WEBSERVER_HOST=127.0.0.1\n", $dockerfile, 'start must listen where a port forward connects.');
    $this->assertSame(['/^127\.0\.0\.1$/'], self::value($goss, 'command', 'webserver host', 'stdout'));
    $this->assertStringContainsString('Defaults env_keep += "PHP_INI_DIR"', $dockerfile, 'sudo must keep PHP_INI_DIR, which docker-php-ext-install needs.');
    $this->assertNotNull(self::value($goss, 'command', 'sudo keeps PHP_INI_DIR'));
    $this->assertStringContainsString("\nENV LC_ALL=C.UTF-8\n", $dockerfile, 'A host locale that the image lacks must print no warning.');
    $this->assertNotNull(self::value($goss, 'command', 'locale fallback'));

    // The image runs the Node.js major of the CI of a project.
    $ci_major = preg_match('/^\s+node-version: (\d+)$/m', File::read(self::rootDir() . '/.github/workflows/test.yml'), $ci) === 1 ? $ci[1] : NULL;
    $image_major = preg_match('/depName=node versioning=node\nRUN version=(\d+)\./', $dockerfile, $image) === 1 ? $image[1] : NULL;
    $this->assertIsString($ci_major, 'test.yml names no Node.js version.');
    $this->assertSame($ci_major, $image_major, 'The image must install the Node.js major that the CI of a project runs.');
    $this->assertSame(['/^v' . $ci_major . '\./'], self::value($goss, 'command', 'node version', 'stdout'));
  }

  /**
   * @param array<int, string> $command_wrapper
   */
  #[DataProvider('dataProviderSchema')]
  public function testSchema(string $file, array $command_wrapper): void {
    if ($file === '') {
      $this->install(['11', '12'], $command_wrapper);
      $file = self::$sut . '/.devcontainer/devcontainer.json';
    }
    else {
      $file = self::rootDir() . '/' . $file;
    }

    // Decoded to objects, so an empty object stays an object for the schema.
    $data = json_decode(self::jsoncStrip(File::read($file)));
    $this->assertIsObject($data, 'The dev container configuration does not parse: ' . json_last_error_msg());
    $result = (new Validator())->validate($data, File::read(self::fixturesDir() . '/devcontainer/devContainer.base.schema.json'));
    $error = $result->error();

    $this->assertTrue($result->isValid(), $error instanceof ValidationError ? (string) json_encode((new ErrorFormatter())->format($error), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : '');
  }

  public static function dataProviderSchema(): \Iterator {
    yield 'project, ahoy' => ['', ['ahoy']];
    yield 'project, makefile' => ['', ['makefile']];
    yield 'template' => ['.devcontainer/devcontainer.json', []];
  }

  #[DataProvider('dataProviderOptIn')]
  public function testOptIn(bool $remove): void {
    $this->install(['11', '12'], ['ahoy'], ['INSTALL_DEVCONTAINER' => $remove ? 'false' : 'true']);

    $renovate = json_decode(File::read(self::$sut . '/renovate.json'), TRUE);
    $this->assertIsArray($renovate);

    $this->assertSame(!$remove, File::exists(self::$sut . '/.devcontainer/devcontainer.json'));
    $this->assertSame(!$remove, in_array('devcontainer', (array) $renovate['enabledManagers'], TRUE), 'Renovate updates the image and the features of a dev container only.');
    $this->assertNotContains('dockerfile', (array) $renovate['enabledManagers'], 'A project has no managers for the image of the template.');
    $this->assertStringNotContainsString('devcontainer/Dockerfile', (string) json_encode($renovate['customManagers'] ?? [], JSON_UNESCAPED_SLASHES), 'A project has no custom managers for the image of the template.');
    $this->assertStringNotContainsString('nodejs/release-keys', (string) json_encode($renovate, JSON_UNESCAPED_SLASHES), 'A project has no custom managers for the image of the template.');
    $this->assertSame(!$remove, str_contains(File::read(self::$sut . '/.gitattributes'), "\n.devcontainer      export-ignore\n"), 'Drupal.org packages leave the dev container out.');
    $this->assertSame(!$remove, str_contains(File::read(self::$sut . '/CONTRIBUTING.md'), '[dev container]'));

    if (!$remove) {
      $content = File::read(self::$sut . '/.devcontainer/devcontainer.json');
      $this->assertStringNotContainsString('#;', $content, 'The dev container keeps a marker line.');
      $this->assertStringNotContainsString("\n\n", $content, 'The dev container holds a blank line.');
      $this->assertStringContainsString('"name": "My Extension"', $content, 'The dev container is named after the extension.');
    }
  }

  #[DataProvider('dataProviderName')]
  public function testName(string $name): void {
    $this->install(['11', '12'], ['ahoy'], ['INSTALL_NAME' => $name]);

    $this->assertSame($name, self::devcontainer()['name'] ?? NULL, 'The dev container names the extension.');
  }

  public static function dataProviderName(): \Iterator {
    yield 'plain' => ['My Extension'];
    yield 'quotes' => ['My "Quoted" Extension'];
    yield 'backslash' => ['My \\ Extension'];
    yield 'template name and quotes' => ['Your Extension "Helper"'];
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
   * @param array<string, string> $answers
   *   The variables of other answers, which take precedence.
   * @param string|null $dir
   *   The copy of the template, or NULL for the SUT.
   */
  protected function install(array $drupal_versions, array $command_wrapper, array $answers = [], ?string $dir = NULL): void {
    $this->installerRun($answers + [
      'INSTALL_NAME' => 'My Extension',
      'INSTALL_MACHINE_NAME' => 'my_extension',
      'INSTALL_DRUPAL_VERSION' => implode(',', $drupal_versions),
      'INSTALL_COMMAND_WRAPPER' => implode(',', $command_wrapper),
      'INSTALL_DEVCONTAINER' => 'true',
    ], $dir);
    $this->assertProcessSuccessful();
  }

  /**
   * List the PHP versions that the Drupal majors of the installer support.
   *
   * The README of a project has a badge for each PHP version that its majors
   * support, so a project of every major names them all.
   *
   * @return array<int, string>
   *   The versions, in ascending order.
   */
  protected function supportedPhpVersions(): array {
    $this->install(self::installerHelpOptions(self::installerHelp(), 'INSTALL_DRUPAL_VERSION'), []);

    preg_match_all('/^!\[PHP ([\d.]+)\]/m', File::read(self::$sut . '/README.md'), $matches);
    $this->assertNotSame([], $matches[1], 'The README of the project has no PHP badge.');

    return self::sortVersions($matches[1]);
  }

  /**
   * Sort versions in ascending order and drop duplicates.
   *
   * @param array<int, string> $versions
   *   The versions, such as '8.3'.
   *
   * @return array<int, string>
   *   The sorted versions.
   */
  protected static function sortVersions(array $versions): array {
    $versions = array_unique($versions);
    sort($versions, SORT_NATURAL);

    return $versions;
  }

  /**
   * Read the dev container of the installed project.
   *
   * @param string|null $dir
   *   The root of the project, or NULL for the SUT.
   *
   * @return array<mixed>
   *   The configuration.
   */
  protected static function devcontainer(?string $dir = NULL): array {
    return self::jsonc(File::read(($dir ?? self::$sut) . '/.devcontainer/devcontainer.json'));
  }

  /**
   * Read the regex custom manager that reads the '# renovate:' comments.
   *
   * The other regex managers name their dependency with templates.
   *
   * @return array<mixed>
   *   The manager.
   */
  protected static function renovateCommentManager(): array {
    $renovate = json_decode(File::read(self::rootDir() . '/renovate.json'), TRUE);

    if (!is_array($renovate)) {
      self::fail('renovate.json does not parse to an object.');
    }

    $managers = array_values(array_filter((array) ($renovate['customManagers'] ?? []), static fn(mixed $manager): bool => is_array($manager) && ($manager['customType'] ?? NULL) === 'regex' && !array_key_exists('datasourceTemplate', $manager)));

    if (count($managers) !== 1) {
      self::fail('renovate.json must hold 1 regex custom manager that reads the datasource from a "# renovate:" comment.');
    }

    return $managers[0];
  }

  /**
   * Read the image tag that the template names.
   *
   * @return string
   *   The tag, such as '5.3.0'.
   */
  protected static function templateTag(): string {
    if (preg_match('#' . preg_quote(self::IMAGE_PREFIX, '#') . '[\d.]+:([^"@\s]+)#', File::read(self::rootDir() . '/.devcontainer/devcontainer.json'), $matches) !== 1) {
      self::fail('The template names no dev container image.');
    }

    return $matches[1];
  }

  /**
   * Read the image that the project names, without its digest.
   *
   * @return string
   *   The image, with its tag.
   */
  protected static function projectImage(): string {
    $image = self::devcontainer()['image'] ?? NULL;

    return is_string($image) ? explode('@', $image)[0] : '';
  }

  /**
   * Read a step of the release job that checks the tag and the tooling.
   *
   * @param string $name
   *   The name of the step.
   *
   * @return array<mixed>
   *   The step.
   */
  protected static function releaseStep(string $name): array {
    $release = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/eddy-release.yml'));
    $steps = array_values(array_filter((array) self::value($release, 'jobs', 'eddy-release-check-tag-and-tooling', 'steps'), static fn(mixed $step): bool => is_array($step) && ($step['name'] ?? NULL) === $name));

    if (count($steps) !== 1) {
      self::fail(sprintf('The eddy-release-check-tag-and-tooling job must have 1 "%s" step.', $name));
    }

    return $steps[0];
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
    $decoded = json_decode(self::jsoncStrip($content), TRUE);

    if (!is_array($decoded)) {
      self::fail('The dev container configuration does not parse: ' . json_last_error_msg());
    }

    return $decoded;
  }

  /**
   * Remove the comments of a 'devcontainer.json'.
   *
   * Each comment of the file fills a line of its own.
   *
   * @return string
   *   The JSON.
   */
  protected static function jsoncStrip(string $content): string {
    return (string) preg_replace('#^\s*//.*\n#m', '', $content);
  }

}
