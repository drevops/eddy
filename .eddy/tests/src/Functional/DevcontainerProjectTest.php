<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Functional;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Tests\Traits\ComposerHomeTrait;
use DrevOps\Eddy\Tests\Traits\InstallerTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;

/**
 * Tests a generated project inside its dev container.
 *
 * The test generates a module with the dev container and starts it with the
 * Dev Containers CLI, as Codespaces, DevPod and VS Code would. The image that
 * the project names must already be in the local Docker, as the
 * 'eddy-publish-devcontainer.yml' workflow builds it, so nothing is pulled.
 *
 * Each dataset is named after the PHP version of its image, so a workflow leg
 * runs the dataset of its image with a filter such as
 * 'testDevcontainerProject@php8.3'.
 */
#[Group('devcontainer')]
#[Group('posix')]
final class DevcontainerProjectTest extends ToolingTestCase {

  use ComposerHomeTrait;
  use InstallerTrait;

  protected int $longTimeout = 1800;

  protected int $defaultIdleTimeout = 900;

  #[DataProvider('dataProviderDevcontainerProject')]
  public function testDevcontainerProject(string $drupal_version, string $php_version): void {
    $this->installerRun([
      'INSTALL_NAME' => 'Force Crystal',
      'INSTALL_MACHINE_NAME' => 'force_crystal',
      'INSTALL_TYPE' => 'module',
      'INSTALL_DRUPAL_VERSION' => $drupal_version,
      'INSTALL_COMMAND_WRAPPER' => 'ahoy,makefile',
      'INSTALL_TOOLS' => 'phpcs,phpstan,rector,twigcs,twigstan,sdc_devel,composer_normalize,eslint,stylelint,cspell,jest,phpunit,functional_javascript,renovate',
      'INSTALL_EXAMPLES' => 'false',
      'INSTALL_DEVCONTAINER' => 'true',
      'INSTALL_REMOVE_SELF' => 'true',
      'INSTALL_PROCEED' => 'true',
    ]);
    $this->assertProcessSuccessful();

    // A checkout has no template version, so the project names the release
    // that the template names.
    $devcontainer = File::read(self::$sut . '/.devcontainer/devcontainer.json');
    $this->assertMatchesRegularExpression('#"image": "ghcr\.io/drevops/eddy-devcontainer-php' . preg_quote($php_version, '#') . ':\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?(@sha256:[0-9a-f]{64})?"#', $devcontainer);

    // The digest names the released image, and the tag names the local build.
    File::dump(self::$sut . '/.devcontainer/devcontainer.json', (string) preg_replace('/@sha256:[0-9a-f]{64}"/', '"', $devcontainer));

    $tooling_version = $this->composerHomeServeTooling();

    $this->devcontainerUp($tooling_version);

    $this->devcontainerExec(['php', '-r', 'echo "PHP " . PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;']);
    $this->assertProcessAnyOutputContains('PHP ' . $php_version);

    $this->devcontainerExec(['ahoy', '--version']);

    // The 'postCreateCommand' hands the build volume to the container user
    // and installs the tooling.
    $this->devcontainerExec(['mountpoint', '-q', 'build']);
    $this->devcontainerExec(['test', '-O', 'build']);
    $this->devcontainerExec(['test', '-x', 'vendor/bin/eddy-assemble']);

    // 'assemble' links the top-level items of the project into the build, so
    // the 'components' directory exists before it runs.
    File::dump(self::$sut . '/components/card/card.component.yml', self::COMPONENT_DEFINITION);
    File::dump(self::$sut . '/components/card/card.twig', "<div{{ attributes }}>{{ title }}</div>\n");

    $this->devcontainerExec(['make', 'build'], $this->longTimeout);
    $this->assertProcessAnyOutputContains('PROVISION COMPLETE');

    // The front page of Drupal 12 is '/admin/welcome', which answers 403 to
    // an anonymous request.
    $this->devcontainerExec(['bash', '-c', 'curl -fsS -o /dev/null "$(vendor/bin/eddy-info site-url)/user/login"']);

    // The build volume can't be removed, so the next build empties it.
    $this->devcontainerExec(['make', 'build'], $this->longTimeout);
    $this->assertProcessAnyOutputContains('PROVISION COMPLETE');
    $this->devcontainerExec(['mountpoint', '-q', 'build']);

    $this->devcontainerExec(['make', 'lint-sdc']);
    $this->assertProcessAnyOutputContains('Findings at or above "warning": 0 of 0.');

    $this->devcontainerExec(['make', 'lint'], $this->longTimeout);

    $this->devcontainerExec(['make', 'test'], $this->longTimeout);
    $this->assertProcessAnyOutputContains('OK (');
  }

  public static function dataProviderDevcontainerProject(): \Iterator {
    yield 'php8.3' => ['11', '8.3'];
    yield 'php8.5' => ['12', '8.5'];
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $container = self::container();

    if ($container !== '') {
      $volumes = self::docker(['inspect', '--format', '{{range .Mounts}}{{if eq .Type "volume"}}{{.Name}} {{end}}{{end}}', $container]);
      self::docker(['rm', '--force', $container]);

      foreach (array_filter(explode(' ', $volumes)) as $volume) {
        self::docker(['volume', 'rm', '--force', $volume]);
      }
    }

    parent::tearDown();
  }

  /**
   * Write a Composer home that serves the in-tree tooling as the release.
   *
   * The container mounts the tooling and the Composer home at their host
   * paths, which the Composer home names.
   *
   * @return string
   *   The version that the Composer home serves the tooling as.
   */
  protected function composerHomeServeTooling(): string {
    $constraint = self::toolingConstraint();

    if (preg_match('/\d+(?:\.\d+)*/', $constraint, $matches) !== 1) {
      $this->fail(sprintf('The tooling constraint "%s" names no version.', $constraint));
    }

    self::composerHomeWrite($matches[0], FALSE);

    return $matches[0];
  }

  /**
   * Start the dev container of the project.
   *
   * Its 'postCreateCommand' installs the tooling with the Composer home of
   * 'composerHomeServeTooling()', so it installs the tooling of this commit.
   *
   * @param string $tooling_version
   *   The version that the Composer home serves the tooling as.
   */
  protected function devcontainerUp(string $tooling_version): void {
    $mounts = [];

    foreach (array_filter([self::locationsRealpath(self::toolingDir()), self::composerHomeDir(), self::composerCacheDir()]) as $dir) {
      $mounts[] = '--mount';
      $mounts[] = sprintf('type=bind,source=%s,target=%s', $dir, $dir);
    }

    $this->processRun('npx', ['--yes', self::cli(), 'up', '--workspace-folder', self::$sut, '--remote-env', 'COMPOSER_HOME=' . self::composerHomeDir(), ...self::composerCacheArguments(), ...$mounts], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('Installed drevops/eddy-tooling ' . $tooling_version . '.');
  }

  /**
   * Run a command in the dev container of the project.
   *
   * @param array<int, string> $command
   *   The command and its arguments.
   * @param int|null $timeout
   *   The timeout in seconds, or NULL for the default.
   */
  protected function devcontainerExec(array $command, ?int $timeout = NULL): void {
    $this->processRun('npx', ['--yes', self::cli(), 'exec', '--workspace-folder', self::$sut, ...self::composerCacheArguments(), ...$command], [], [], $timeout ?? $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
  }

  /**
   * Get the Composer cache of the host that the container shares.
   *
   * @return string
   *   The directory, or an empty string when the environment names none.
   */
  protected static function composerCacheDir(): string {
    $dir = self::envGet('COMPOSER_CACHE_DIR');

    return is_string($dir) ? $dir : '';
  }

  /**
   * Build the CLI arguments that point Composer at the shared cache.
   *
   * @return array<int, string>
   *   The arguments, empty when the container shares no cache.
   */
  protected static function composerCacheArguments(): array {
    $dir = self::composerCacheDir();

    return $dir === '' ? [] : ['--remote-env', 'COMPOSER_CACHE_DIR=' . $dir];
  }

  /**
   * Name the Dev Containers CLI package at the version the workflow pins.
   */
  protected static function cli(): string {
    $version = self::envGet('DEVCONTAINERS_CLI_VERSION');

    return '@devcontainers/cli' . (is_string($version) && $version !== '' ? '@' . $version : '');
  }

  /**
   * Find the container that the Dev Containers CLI started for the project.
   *
   * @return string
   *   The container ID, or an empty string when there is none.
   */
  protected static function container(): string {
    return trim(self::docker(['ps', '--all', '--quiet', '--filter', 'label=devcontainer.local_folder=' . self::$sut]));
  }

  /**
   * Run a Docker command.
   *
   * @param array<int, string> $arguments
   *   The arguments.
   *
   * @return string
   *   The output.
   */
  protected static function docker(array $arguments): string {
    $process = new Process(['docker', ...$arguments]);
    $process->run();

    return $process->getOutput();
  }

}
