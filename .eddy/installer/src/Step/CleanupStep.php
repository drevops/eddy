<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Step;

use DrevOps\Eddy\Installer\InstallSettings;
use DrevOps\Eddy\Installer\Installer;
use DrevOps\Eddy\Installer\Utils\Filesystem;
use DrevOps\Eddy\Installer\Utils\Strings;

/**
 * Removes the example scripts and the installer.
 */
class CleanupStep implements StepInterface {

  /**
   * The example lifecycle scripts of the template.
   */
  public const EXAMPLE_SCRIPTS = [
    'scripts/assemble-example.sh',
    'scripts/provision-example.sh',
    'scripts/start-example.sh',
    'scripts/stop-example.sh',
  ];

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return 'Cleaning up';
  }

  /**
   * Remove the example scripts and the installer, and the unused CSpell words.
   *
   * @param \DrevOps\Eddy\Installer\InstallSettings $settings
   *   The settings of the installation.
   *
   * @return string
   *   What was removed, or an empty string for nothing.
   */
  public function run(InstallSettings $settings): string {
    $removed = [];

    // Remove the sample lifecycle hooks. They demonstrate the naming convention
    // and print a marker line, so they carry no project behaviour. The
    // 'scripts' directory itself stays as the home for project-local hooks.
    if ($settings->removeExamples) {
      foreach (self::EXAMPLE_SCRIPTS as $script) {
        @unlink($script);
      }

      $removed[] = 'the example scripts';
    }

    if ($settings->removeSelf) {
      // @codeCoverageIgnoreStart
      self::removeInstaller(Installer::file());
      $removed[] = 'this installer';
      // @codeCoverageIgnoreEnd
    }

    return $removed === [] ? '' : 'Removed ' . Strings::joinList($removed);
  }

  /**
   * Remove the running installer and the directories it leaves empty.
   *
   * Windows keeps the name of an open file until the process ends, so an
   * installer inside the project moves to the project root before it is
   * removed, and its directories can go at once.
   *
   * @param string $installer
   *   The path of the installer.
   */
  public static function removeInstaller(string $installer): void {
    $root = realpath((string) getcwd());
    $path = realpath($installer);

    if ($root === FALSE || $path === FALSE) {
      return;
    }

    $dir = dirname($path);

    if ($dir === $root || !Filesystem::isWithin($path, $root)) {
      @unlink($path);

      return;
    }

    $moved = $root . DIRECTORY_SEPARATOR . '.eddy-installer-' . getmypid() . '.php';

    if (!@rename($path, $moved)) {
      // @codeCoverageIgnoreStart
      $moved = $path;
      // @codeCoverageIgnoreEnd
    }

    @unlink($moved);

    while ($dir !== $root && Filesystem::isWithin($dir, $root) && @rmdir($dir)) {
      $dir = dirname($dir);
    }
  }

}
