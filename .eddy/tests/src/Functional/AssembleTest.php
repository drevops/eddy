<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Functional;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\Group;

#[Group('p5')]
final class AssembleTest extends ToolingTestCase {

  public function testAssemble(): void {
    $this->declareCorePatch('composer.json', 'add-composer-json-file.patch', self::coreFileAdditionDiff('eddy-composer-json.txt'));
    $this->declareCorePatch('composer.dev.json', 'add-composer-dev-json-file.patch', self::coreFileAdditionDiff('eddy-composer-dev-json.txt'));
    $this->declareCorePatch('composer.json', 'broken.patch', implode("\n", [
      'diff --git a/core/eddy-missing.txt b/core/eddy-missing.txt',
      '--- a/core/eddy-missing.txt',
      '+++ b/core/eddy-missing.txt',
      '@@ -1 +1 @@',
      '-Original line.',
      '+Patched line.',
      '',
    ]));

    $this->processRun('php', ['scripts/eddy-tooling'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();
    $this->assertProcessAnyOutputContains('Installed drevops/eddy-tooling dev-');

    $this->assertNotFalse(readlink(self::$sut . '/vendor/drevops/eddy-tooling'), 'The scaffold installs the package from .eddy/tooling as a link.');
    $this->assertSame(self::locationsRealpath(self::$sut . '/.eddy/tooling'), self::locationsRealpath(self::$sut . '/vendor/drevops/eddy-tooling'));

    $this->processRun('php', ['vendor/bin/eddy-assemble'], [], [], $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessFailed();
    $this->assertProcessAnyOutputContains('No available patcher was able to apply patch');
    $this->assertProcessAnyOutputContains('patches/broken.patch');
    $this->assertProcessAnyOutputNotContains('ASSEMBLE COMPLETE');

    $this->removeCorePatch('composer.json', 'broken.patch');

    $this->assertAssemble('', 'Creating Drupal 11 project', FALSE, TRUE);

    // The previous assembly stopped the webserver.
    $this->assertAssemble('11.4.0', 'Creating Drupal 11.4.0 project', TRUE, FALSE);
  }

  /**
   * Assemble the project and assert the build.
   *
   * @param string $drupal_version
   *   The Drupal major to build, or an empty string for the default.
   * @param string $init_message
   *   The message that names the Drupal project being created.
   * @param bool $nvmrc
   *   Whether the project pins Node.js in '.nvmrc', with a stub of nvm.
   * @param bool $running
   *   Whether to start the webserver of the project before the assembly.
   */
  protected function assertAssemble(string $drupal_version, string $init_message, bool $nvmrc, bool $running): void {
    $env = $drupal_version !== '' ? ['DRUPAL_VERSION' => $drupal_version] : [];

    if ($nvmrc) {
      File::dump(self::$sut . '/.nvmrc', "22\n");
      $env['NVM_DIR'] = self::createNvmStub();
    }

    if ($running) {
      self::webserverCreateDocroot(self::$sut);

      $this->processRun('php', ['vendor/bin/eddy-start'], [], $env, $this->defaultTimeout, $this->defaultIdleTimeout);
      $this->assertProcessSuccessful();
      $this->assertTrue(self::webserverPortAccepts(self::webserverPort()), 'The webserver of the project is running.');
    }

    $this->processRun('php', ['vendor/bin/eddy-assemble'], [], $env, $this->longTimeout, $this->defaultIdleTimeout);
    $this->assertProcessSuccessful();

    if ($running) {
      $this->assertProcessAnyOutputContains('Stopping the running environment before replacing the build directory.');
      $this->assertProcessAnyOutputContains('[example] pre-stop script ran.');
      $this->assertFalse(self::webserverPortAccepts(self::webserverPort()), 'The assembly stops the webserver of the project.');
    }
    else {
      $this->assertProcessAnyOutputNotContains('Stopping the running environment');
      $this->assertProcessAnyOutputNotContains('[example] pre-stop script ran.');
    }

    $this->assertProcessAnyOutputContains($init_message);
    $this->assertProcessAnyOutputContains('ASSEMBLE COMPLETE');
    $this->assertProcessAnyOutputContains('[example] post-assemble script ran.');
    $this->assertDirectoryExists(self::$sut . '/build/vendor');
    $this->assertFileExists(self::$sut . '/build/composer.json');
    $this->assertFileExists(self::$sut . '/build/composer.lock');
    $this->assertFileExists(self::$sut . '/build/web/core/eddy-composer-json.txt');
    $this->assertFileExists(self::$sut . '/build/web/core/eddy-composer-dev-json.txt');
    $this->assertDirectoryDoesNotExist(self::$sut . '/build/vendor/drevops/eddy-tooling', 'The site build leaves the tooling package out.');
    $this->assertFileDoesNotExist(self::$sut . '/build/web/modules/custom/your_extension/vendor', 'The project-root vendor directory is not symlinked into the extension.');
    $this->assertProcessAnyOutputContains('Would run build');

    if ($nvmrc && PHP_OS_FAMILY === 'Windows') {
      $this->assertProcessAnyOutputContains('nvm runs in a POSIX shell only; using the Node.js on PATH, not the version in .nvmrc.');
    }
    elseif ($nvmrc) {
      $this->assertProcessAnyOutputContains('Using the Node.js version in .nvmrc with nvm from ' . $env['NVM_DIR'] . '.');
      $this->assertSame("nvm use 22\nnvm use 22\n", File::read($env['NVM_DIR'] . '/calls.log'), 'Both npm commands run after nvm use in the project root.');
    }
    else {
      $this->assertProcessAnyOutputNotContains('.nvmrc');
    }

    // @see https://github.com/composer/composer/issues/12215
    $this->processRun('composer', ['--working-dir=' . self::$sut . '/build', 'require', '--dev', 'drupal/coder', '--with-all-dependencies', '--dry-run'], [], [], $this->defaultTimeout, $this->defaultIdleTimeout);
    $this->assertProcessAnyOutputNotContains('Upgrading');
  }

  /**
   * Create an nvm directory whose 'nvm' logs each call to 'calls.log'.
   *
   * Each log line holds the arguments and the '.nvmrc' of the directory that
   * the call runs in.
   *
   * @return string
   *   The directory.
   */
  protected static function createNvmStub(): string {
    $dir = self::$tmp . '/nvm';
    File::dump($dir . '/nvm.sh', 'nvm() { echo "nvm $* $(cat .nvmrc)" >> "$NVM_DIR/calls.log"; }' . "\n");

    return $dir;
  }

  /**
   * Declare a local 'drupal/core' patch in a manifest of the project.
   *
   * @param string $manifest
   *   The manifest file, relative to the project root.
   * @param string $name
   *   The patch file name in the 'patches' directory.
   * @param string $diff
   *   The patch content.
   */
  protected function declareCorePatch(string $manifest, string $name, string $diff): void {
    File::dump(self::$sut . '/patches/' . $name, $diff);

    $config = $this->readManifest($manifest);
    $config['extra']['patches']['drupal/core'][$name] = 'patches/' . $name;
    $this->writeManifest($manifest, $config);
  }

  /**
   * Remove a local 'drupal/core' patch from a manifest of the project.
   *
   * @param string $manifest
   *   The manifest file, relative to the project root.
   * @param string $name
   *   The patch file name in the 'patches' directory.
   */
  protected function removeCorePatch(string $manifest, string $name): void {
    File::remove(self::$sut . '/patches/' . $name);

    $config = $this->readManifest($manifest);
    unset($config['extra']['patches']['drupal/core'][$name]);
    $this->writeManifest($manifest, $config);
  }

  /**
   * Read a manifest of the project.
   *
   * @param string $manifest
   *   The manifest file, relative to the project root.
   *
   * @return array{extra: array{patches: array<string, array<string, string>>}}
   *   The manifest, with its 'extra.patches' key.
   */
  protected function readManifest(string $manifest): array {
    $config = File::exists(self::$sut . '/' . $manifest) ? json_decode(File::read(self::$sut . '/' . $manifest), TRUE) : [];
    $this->assertIsArray($config);
    /** @var array{extra?: array{patches?: array<string, array<string, string>>}} $config */
    $config['extra']['patches'] ??= [];

    return $config;
  }

  /**
   * Write a manifest of the project.
   *
   * @param string $manifest
   *   The manifest file, relative to the project root.
   * @param array<string, mixed> $config
   *   The manifest.
   */
  protected function writeManifest(string $manifest, array $config): void {
    File::dump(self::$sut . '/' . $manifest, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
  }

  /**
   * Build a 'drupal/core' patch that adds a file.
   *
   * Paths carry the 'core/' prefix of drupal.org patches, which
   * composer-patches strips for 'drupal/core'.
   */
  protected static function coreFileAdditionDiff(string $file): string {
    return implode("\n", [
      'diff --git a/core/' . $file . ' b/core/' . $file,
      'new file mode 100644',
      '--- /dev/null',
      '+++ b/core/' . $file,
      '@@ -0,0 +1 @@',
      '+Added by a patch.',
      '',
    ]);
  }

}
