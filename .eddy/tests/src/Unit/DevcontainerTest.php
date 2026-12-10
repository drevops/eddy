<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use Opis\JsonSchema\Errors\ValidationError;
use AlexSkrypnyk\File\File;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

use function devcontainer_image;
use function drupal_version_php_versions;
use function process;
use function replace_devcontainer_image;
use function sort_php_versions;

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
 * 'remove_self' is always passed as FALSE, as in 'InstallProcessTest'.
 */
#[Group('p0')]
final class DevcontainerTest extends UnitTestCase {

  protected const string IMAGE_PREFIX = 'ghcr.io/drevops/eddy-devcontainer-php';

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

    // A checkout has no template version, so its project names the release
    // that the template names.
    $this->assertSame(self::IMAGE_PREFIX . $lowest . ':' . self::templateTag(), self::devcontainer()['image'] ?? NULL, 'The dev container must start the image of the PHP version that the test-php-min-* jobs run.');
  }

  /**
   * The template names an image that a release published.
   *
   * 'canary' moves on every push to 'main', so a project that names it gets
   * a different image each time its container is created. Renovate may pin a
   * digest after the tag, which 'replace_devcontainer_image()' drops.
   */
  public function testTemplateNamesRelease(): void {
    $image = self::jsonc(File::read(self::rootDir() . '/.devcontainer/devcontainer.json'))['image'] ?? NULL;
    $this->assertIsString($image);

    $this->assertMatchesRegularExpression('#^' . preg_quote(self::IMAGE_PREFIX, '#') . '8\.3:\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?(@sha256:[0-9a-f]{64})?$#', $image, 'The template must name the image of a release.');
    $this->assertMatchesRegularExpression(DEVCONTAINER_IMAGE_PATTERN, $image);
  }

  /**
   * @param array<int, string> $majors
   */
  #[DataProvider('dataProviderReplaceImage')]
  public function testReplaceImage(string $template, array $majors, string $expected): void {
    File::dump(self::$sut . '/.devcontainer/devcontainer.json', '{' . "\n" . '  "image": "' . $template . '"' . "\n" . '}' . "\n");

    replace_devcontainer_image($majors);

    $this->assertSame($expected, self::devcontainer()['image'] ?? NULL);
  }

  public static function dataProviderReplaceImage(): \Iterator {
    $digest = '@sha256:' . str_repeat('a1', 32);

    yield 'Drupal 10 and 11' => ['ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0', ['10', '11'], 'ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0'];
    yield 'Drupal 12' => ['ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0', ['12'], 'ghcr.io/drevops/eddy-devcontainer-php8.5:5.3.0'];
    yield 'pre-release' => ['ghcr.io/drevops/eddy-devcontainer-php8.3:5.4.0-rc.1', ['11', '12'], 'ghcr.io/drevops/eddy-devcontainer-php8.3:5.4.0-rc.1'];
    yield 'pinned digest' => ['ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0' . $digest, ['12'], 'ghcr.io/drevops/eddy-devcontainer-php8.5:5.3.0'];
    yield 'pinned digest, Drupal 10' => ['ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0' . $digest, ['10'], 'ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0'];
  }

  /**
   * A project names the tag of the template, whatever its release version.
   *
   * A patch release can name the images of an earlier release of its minor,
   * and its own version has no image then.
   */
  #[DataProvider('dataProviderReleaseKeepsTemplateTag')]
  public function testReleaseKeepsTemplateTag(?string $version): void {
    process('My Extension', 'my_extension', 'module', ['11'], ['ahoy'], [], FALSE, FALSE, version: $version, remove_devcontainer: FALSE);

    $this->assertSame(self::IMAGE_PREFIX . '8.3:' . self::templateTag(), self::devcontainer()['image'] ?? NULL);
  }

  public static function dataProviderReleaseKeepsTemplateTag(): \Iterator {
    yield 'no version' => [NULL];
    yield 'patch release' => ['99.0.1'];
    yield 'pre-release' => ['99.1.0-rc.1'];
    yield 'commit after a release' => ['99.0.1-3-g1a2b3c4'];
  }

  public function testReplaceImageWithoutDevcontainer(): void {
    File::remove(self::$sut . '/.devcontainer/devcontainer.json');

    replace_devcontainer_image(['10']);

    $this->assertFileDoesNotExist(self::$sut . '/.devcontainer/devcontainer.json');
  }

  public static function dataProviderPhpVersion(): \Iterator {
    yield 'd10' => [['10']];
    yield 'd11' => [['11']];
    yield 'd12' => [['12']];
    yield 'd10, d11' => [['10', '11']];
    yield 'd11, d12' => [['11', '12']];
    yield 'd10, d11, d12' => [['10', '11', '12']];
  }

  /**
   * @param array<int, string> $majors
   */
  #[DataProvider('dataProviderImageName')]
  public function testImageName(array $majors, string $tag, string $expected): void {
    $this->assertSame($expected, devcontainer_image($majors, $tag));
  }

  public static function dataProviderImageName(): \Iterator {
    yield 'Drupal 10 and 11' => [['10', '11'], '5.3.0', 'ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0'];
    yield 'Drupal 12' => [['12'], '5.3.0-rc.1', 'ghcr.io/drevops/eddy-devcontainer-php8.5:5.3.0-rc.1'];
    yield 'majors in any order' => [['12', '10'], '5.3.0', 'ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0'];
  }

  /**
   * A patch version can use the images of an earlier release of its minor.
   *
   * A minor or a major version, pre-releases included, names images of its
   * own. The image check then verifies the images under the picked tag.
   */
  #[DataProvider('dataProviderReleaseTag')]
  public function testReleaseTag(string $version, string $image, ?string $expected_tag, string $expected_error): void {
    $process = self::runReleaseTagStep($version, $image);

    if ($expected_tag === NULL) {
      $this->assertFalse($process->isSuccessful(), sprintf('The release of %s must not use %s.', $version, $image));
      $this->assertStringContainsString($expected_error, $process->getOutput());
      $this->assertSame('', File::read(self::$tmp . '/release-tag/output'));

      return;
    }

    $this->assertTrue($process->isSuccessful(), $process->getOutput() . $process->getErrorOutput());
    $this->assertSame('tag=' . $expected_tag . "\n", File::read(self::$tmp . '/release-tag/output'));
  }

  public static function dataProviderReleaseTag(): \Iterator {
    $image = 'ghcr.io/drevops/eddy-devcontainer-php8.3:';
    $digest = '@sha256:' . str_repeat('a1', 32);

    yield 'minor, own images' => ['5.5.0', $image . '5.5.0', '5.5.0', ''];
    yield 'minor, own images with a digest' => ['5.5.0', $image . '5.5.0' . $digest, '5.5.0', ''];
    yield 'minor, images of the previous minor' => ['5.5.0', $image . '5.4.3', NULL, 'A minor or major version releases images of its own'];
    yield 'major, images of the previous major' => ['6.0.0', $image . '5.4.0', NULL, 'A minor or major version releases images of its own'];
    yield 'minor pre-release, own images' => ['5.5.0-rc.1', $image . '5.5.0-rc.1', '5.5.0-rc.1', ''];
    yield 'minor pre-release, images of the previous minor' => ['5.5.0-rc.1', $image . '5.4.0', NULL, 'A minor or major version releases images of its own'];
    yield 'patch, own images' => ['5.4.2', $image . '5.4.2', '5.4.2', ''];
    yield 'patch, images of the minor' => ['5.4.2', $image . '5.4.0', '5.4.0', ''];
    yield 'patch, images of an earlier patch with a digest' => ['5.4.2', $image . '5.4.1' . $digest, '5.4.1', ''];
    yield 'patch pre-release, images of the minor' => ['5.4.2-rc.1', $image . '5.4.0', '5.4.0', ''];
    yield 'patch, images of a later patch' => ['5.4.2', $image . '5.4.3', NULL, "isn't '5.4.2' or an earlier 5.4.x release"];
    yield 'patch, images of the previous minor' => ['5.4.2', $image . '5.3.0', NULL, "isn't '5.4.2' or an earlier 5.4.x release"];
    yield 'patch, images of a later minor' => ['5.4.2', $image . '5.5.0', NULL, "isn't '5.4.2' or an earlier 5.4.x release"];
    yield 'patch, images of a pre-release' => ['5.4.2', $image . '5.4.0-rc.1', NULL, "isn't '5.4.2' or an earlier 5.4.x release"];
    yield 'patch, minor that only looks alike' => ['5.4.2', $image . '514.0', NULL, "isn't '5.4.2' or an earlier 5.4.x release"];
    yield 'patch, images of a patch past the integer range' => ['5.4.2', $image . '5.4.9223372036854775808', NULL, "isn't '5.4.2' or an earlier 5.4.x release"];
    yield 'patch, images of a patch with a leading zero' => ['5.4.2', $image . '5.4.01', NULL, "isn't '5.4.2' or an earlier 5.4.x release"];
    yield 'patch, canary' => ['5.4.2', $image . 'canary', NULL, "isn't '5.4.2' or an earlier 5.4.x release"];
  }

  public function testWorkflowBuildsEveryPhpVersion(): void {
    $workflow = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/eddy-publish-devcontainer.yml'));

    $this->assertSame(self::IMAGE_PREFIX, self::value($workflow, 'env', 'IMAGE_PREFIX'), 'The workflow must publish the images that the dev container names.');

    $php_versions = sort_php_versions(array_values(array_unique(array_merge(...array_values(drupal_version_php_versions())))));

    foreach (['eddy-publish-devcontainer-build-image', 'eddy-publish-devcontainer-push-image'] as $job) {
      $this->assertSame($php_versions, self::value($workflow, 'jobs', $job, 'strategy', 'matrix', 'php'), sprintf('The %s job must cover every PHP version that a Drupal major supports.', $job));
    }

    $this->assertSame(['amd64', 'arm64'], self::value($workflow, 'jobs', 'eddy-publish-devcontainer-build-image', 'strategy', 'matrix', 'arch'));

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
    $this->assertSame([$check, 'eddy-publish-devcontainer-build-image'], self::value($workflow, 'jobs', 'eddy-publish-devcontainer-push-image', 'needs'));

    $environment = self::value($workflow, 'jobs', 'eddy-publish-devcontainer-push-image', 'environment');
    $this->assertIsString($environment);
    $this->assertStringContainsString("inputs.version != '' && 'devcontainer-release'", $environment, 'The push job of a release run must wait for the approval of the devcontainer-release environment.');

    $push_steps = (array) self::value($workflow, 'jobs', 'eddy-publish-devcontainer-push-image', 'steps');
    $recheck = array_values(array_filter($push_steps, static fn(mixed $step): bool => is_array($step) && ($step['id'] ?? NULL) === 'version'));
    $this->assertCount(1, $recheck, 'The push job must check the version again after the approval.');
    $recheck_run = self::value($recheck[0], 'run');
    $this->assertIsString($recheck_run);
    $this->assertStringContainsString('gh release list', $recheck_run, 'The push job must stop on a version that was published while it waited.');
    $this->assertStringContainsString('/tags/list', $recheck_run, "The push job must keep 'latest' on a newer image.");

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

    $run = self::value($image_step, 'run');
    $this->assertIsString($run);
    $this->assertStringContainsString('image="${IMAGE_PREFIX}${php}:${IMAGE_TAG}"', $run, 'The release must check the images of the tag that the template names.');
    $this->assertStringContainsString('gh release view "${IMAGE_TAG}"', $run, 'A reused tag must belong to a published release, whose images the image release refuses to push again.');
    $this->assertStringContainsString('--signer-workflow "${signer}" --source-ref refs/heads/main', $run, 'The release must verify the provenance of each image.');
    $this->assertStringContainsString('gh attestation verify "oci://${IMAGE_PREFIX}${php}@${digest}"', $run, 'The release must verify the digest it read, which a moved tag cannot change.');
    $this->assertStringContainsString('signer="${GITHUB_REPOSITORY}/.github/workflows/eddy-publish-devcontainer.yml"', $run);
    $this->assertStringContainsString(':.eddy/devcontainer', $run, 'The release must check that the images come from the definition of the tag.');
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

    foreach (['eddy-publish-devcontainer-build-image' => 'labels', 'eddy-publish-devcontainer-push-image' => 'annotations'] as $job => $input) {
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

    foreach (array_keys(drupal_version_php_versions()) as $major) {
      preg_match('/-php([\d.]+):/', devcontainer_image([(string) $major], self::templateTag()), $matches);
      $named[] = $matches[1] ?? '';
    }

    $this->assertSame(sort_php_versions(array_values(array_unique($named))), sort_php_versions($tested), 'Each image that a project can name needs a leg that tests a project in it.');
  }

  public function testDockerfileHasStageOfEveryPhpVersion(): void {
    $dockerfile = File::read(self::rootDir() . '/.eddy/devcontainer/Dockerfile');
    $php_versions = sort_php_versions(array_values(array_unique(array_merge(...array_values(drupal_version_php_versions())))));

    foreach ($php_versions as $php_version) {
      $this->assertMatchesRegularExpression('#^FROM mcr\.microsoft\.com/devcontainers/php:' . preg_quote($php_version, '#') . '-trixie@sha256:[0-9a-f]{64} AS php' . preg_quote($php_version, '#') . '$#m', $dockerfile, sprintf('The Dockerfile must have a digest-pinned stage for PHP %s.', $php_version));
    }

    $this->assertStringContainsString("\nFROM php\${PHP_VERSION}\n", $dockerfile, 'The image must build from the stage of its PHP version.');
  }

  /**
   * Renovate finds every version that a '# renovate:' comment marks.
   *
   * @param string $file
   *   The file, relative to the repository root.
   */
  #[DataProvider('dataProviderRenovateTracksEveryVersion')]
  public function testRenovateTracksEveryVersion(string $file): void {
    $renovate = json_decode(File::read(self::rootDir() . '/renovate.json'), TRUE);
    $this->assertIsArray($renovate);
    $managers = array_values(array_filter((array) ($renovate['customManagers'] ?? []), static fn(mixed $manager): bool => is_array($manager) && ($manager['customType'] ?? NULL) === 'regex'));
    $this->assertCount(1, $managers, 'renovate.json must hold 1 regex custom manager.');
    $manager = $managers[0];

    $file_patterns = array_filter((array) ($manager['managerFilePatterns'] ?? []), static fn(mixed $pattern): bool => is_string($pattern) && preg_match('#' . str_replace('#', '\#', trim($pattern, '/')) . '#', $file) === 1);
    $this->assertNotSame([], $file_patterns, sprintf('The regex custom manager must read %s.', $file));

    $content = File::read(self::rootDir() . '/' . $file);
    $comments = preg_match_all('/^\s*# renovate: /m', $content);
    $this->assertIsInt($comments);
    $this->assertGreaterThan(0, $comments);

    $values = [];

    foreach ((array) ($manager['matchStrings'] ?? []) as $match_string) {
      $this->assertIsString($match_string);
      preg_match_all('~' . str_replace('~', '\~', $match_string) . '~', $content, $matches);
      $values = array_merge($values, $matches['currentValue']);
    }

    $this->assertCount($comments, $values, sprintf('Every "# renovate:" comment in %s must mark a version that the custom manager finds.', $file));

    foreach ($values as $value) {
      $this->assertMatchesRegularExpression('/^v?\d+(\.\d+)*$/', $value, 'The custom manager must read a version.');
    }
  }

  public static function dataProviderRenovateTracksEveryVersion(): \Iterator {
    yield 'Dockerfile' => ['.eddy/devcontainer/Dockerfile'];
    yield 'workflow' => ['.github/workflows/eddy-publish-devcontainer.yml'];
    yield 'test workflow' => ['.github/workflows/eddy-test.yml'];
  }

  public function testTestWorkflowInstallsImageAhoy(): void {
    $found = preg_match('#depName=ahoy-cli/ahoy .*\nRUN version=(\d+\.\d+\.\d+) #', File::read(self::rootDir() . '/.eddy/devcontainer/Dockerfile'), $matches);
    $this->assertSame(1, $found, 'The image must install a pinned Ahoy release.');
    $image_version = $matches[1];

    $workflow = Yaml::parse(File::read(self::rootDir() . '/.github/workflows/eddy-test.yml'));
    $steps = self::value($workflow, 'jobs', 'eddy-test-tooling', 'steps');
    $this->assertIsArray($steps);
    $versions = [];

    foreach ($steps as $step) {
      if (self::value($step, 'name') === 'Install Ahoy') {
        $versions[] = self::value($step, 'env', 'AHOY_VERSION');
      }
    }

    $this->assertSame([$image_version], $versions, 'CI must install the Ahoy release that the dev container image ships, in 1 step.');
  }

  public function testPortsCoverFreePortRange(): void {
    $this->install(['10', '11'], ['ahoy']);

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
  public function testAhoy(array $command_wrapper): void {
    $this->install(['10', '11'], $command_wrapper);

    // A feature installs its tool each time a container is created, which a
    // feature that calls the GitHub API can't do once the rate limit is hit.
    $this->assertArrayNotHasKey('features', self::devcontainer(), 'The image must install Ahoy, so the dev container needs no feature.');

    $dir = self::rootDir() . '/.eddy/devcontainer';
    $this->assertMatchesRegularExpression('#depName=ahoy-cli/ahoy .*\nRUN version=\d+\.\d+\.\d+ #', File::read($dir . '/Dockerfile'), 'The image must install a Renovate-tracked Ahoy release.');
    $this->assertStringContainsString('for tool in ahoy ', File::read($dir . '/goss.yaml'), 'The image test must find Ahoy.');
  }

  public static function dataProviderAhoy(): \Iterator {
    yield 'ahoy' => [['ahoy']];
    yield 'makefile' => [['makefile']];
    yield 'both wrappers' => [['ahoy', 'makefile']];
    yield 'no wrapper' => [[]];
  }

  public function testBuildOnVolume(): void {
    $this->install(['10', '11'], ['ahoy']);

    $this->assertContains('source=eddy-build-${devcontainerId},target=${containerWorkspaceFolder}/build,type=volume', (array) (self::devcontainer()['mounts'] ?? []), 'The build must sit on a volume, where file locks work.');

    // The Rector cache sits in the build, so the build volume holds it.
    $this->assertStringContainsString("\$cache_dir = __DIR__ . '/.rector';", File::read(self::$sut . '/rector.php'));
    $this->assertMatchesRegularExpression("/^\\s+'rector\\.php',\$/m", File::read(self::toolingDir() . '/src/eddy-assemble'), 'eddy-assemble must copy rector.php into the build.');
  }

  /**
   * The image generates the host locales that a terminal can set.
   *
   * A terminal can set the host's locale before 'LC_ALL' applies, so the
   * locale has to exist, and an environment that the file sets can't stop it.
   */
  public function testLocale(): void {
    $this->install(['10', '11'], ['ahoy']);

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
      $this->install(['10', '11'], $command_wrapper);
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
    process('My Extension', 'my_extension', 'module', ['10', '11'], ['ahoy'], [], FALSE, FALSE, remove_devcontainer: $remove);

    $renovate = json_decode(File::read(self::$sut . '/renovate.json'), TRUE);
    $this->assertIsArray($renovate);

    $this->assertSame(!$remove, File::exists(self::$sut . '/.devcontainer/devcontainer.json'));
    $this->assertSame(!$remove, in_array('devcontainer', (array) $renovate['enabledManagers'], TRUE), 'Renovate updates the image and the features of a dev container only.');
    $this->assertNotContains('dockerfile', (array) $renovate['enabledManagers'], 'A project has no managers for the image of the template.');
    $this->assertNotContains('custom.regex', (array) $renovate['enabledManagers'], 'A project has no managers for the image of the template.');
    $this->assertArrayNotHasKey('customManagers', $renovate);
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
    process($name, 'my_extension', 'module', ['10', '11'], ['ahoy'], [], FALSE, FALSE, remove_devcontainer: FALSE);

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
   * Read the image tag that the template names.
   *
   * @return string
   *   The tag, such as '5.3.0'.
   */
  protected static function templateTag(): string {
    if (preg_match(DEVCONTAINER_IMAGE_PATTERN, File::read(self::rootDir() . '/.devcontainer/devcontainer.json'), $matches) !== 1) {
      self::fail('The template names no dev container image.');
    }

    return $matches['tag'];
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
   * Run the release step that picks the dev container tag.
   *
   * GitHub Actions runs a 'run' block as 'bash -e {0}', so the step runs the
   * same way, in a directory that holds only the template's dev container.
   *
   * @param string $version
   *   The release version.
   * @param string $image
   *   The image that the template names.
   *
   * @return \Symfony\Component\Process\Process
   *   The finished step.
   */
  protected static function runReleaseTagStep(string $version, string $image): Process {
    $script = self::value(self::releaseStep('Check dev container tag'), 'run');

    if (!is_string($script)) {
      self::fail('The "Check dev container tag" step runs no script.');
    }

    $dir = self::$tmp . '/release-tag';
    File::dump($dir . '/step.sh', $script);
    File::dump($dir . '/.devcontainer/devcontainer.json', '{' . "\n" . '  "image": "' . $image . '"' . "\n" . '}' . "\n");
    File::dump($dir . '/output', '');

    $process = new Process(['bash', '-e', $dir . '/step.sh'], $dir, ['RELEASE_VERSION' => $version, 'GITHUB_OUTPUT' => $dir . '/output']);
    $process->run();

    return $process;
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
