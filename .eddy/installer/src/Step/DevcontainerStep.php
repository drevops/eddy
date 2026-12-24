<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Step;

use DrevOps\Eddy\Installer\Config\RenovateConfig;
use DrevOps\Eddy\Installer\InstallSettings;
use DrevOps\Eddy\Installer\Options\DrupalVersions;
use DrevOps\Eddy\Installer\Template\Files;
use DrevOps\Eddy\Installer\Utils\Filesystem;

/**
 * Keeps the dev container, or removes it.
 */
class DevcontainerStep implements StepInterface {

  /**
   * The name that the dev container holds between 2 install steps.
   *
   * 'run()' writes it in place of the template name, and
   * 'ExtensionStep::run()' replaces it after the generic replacements.
   */
  public const NAME_TOKEN = '__EDDY_DEVCONTAINER_NAME__';

  /**
   * The image that the dev container names, with its tag and any digest.
   */
  public const IMAGE_PATTERN = '#ghcr\.io/drevops/eddy-devcontainer-php[\d.]+:(?<tag>[^"@\s]+)(?:@sha256:[0-9a-f]{64})?#';

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return 'Setting up the dev container';
  }

  /**
   * Keep the dev container, or remove it.
   *
   * Its '#;< DEV_DEVCONTAINER' blocks must go before
   * 'ExtensionStep::processInternal()' removes the marker lines of the blocks
   * that stay, so this step runs before the template is renamed.
   *
   * @param \DrevOps\Eddy\Installer\InstallSettings $settings
   *   The settings of the installation.
   *
   * @return string
   *   Whether the project has the dev container.
   */
  public function run(InstallSettings $settings): string {
    if (!$settings->removeDevcontainer) {
      self::replaceImage(array_map(strval(...), $settings->drupalVersions));
      // 'ExtensionStep::run()' writes the name after the bulk replacements of
      // 'ExtensionStep::processInternal()', which would rewrite a name that
      // holds 'Your Extension'.
      self::replaceName('Your Extension', self::NAME_TOKEN);

      return 'Added the dev container';
    }

    Filesystem::removeDir('.devcontainer');
    Files::removeBlocks('DEV_DEVCONTAINER');
    RenovateConfig::removeManager('devcontainer');

    return 'No dev container';
  }

  /**
   * Point the dev container at the image of the selected majors.
   *
   * The template names the image of the lowest PHP version of every supported
   * major, at the tag of an Eddy release, which the project keeps. A patch
   * release can name the images of an earlier release of its minor, so the tag
   * is not always the template version. The digest after the tag belongs to the
   * image of the template only, so the image of another PHP version has none.
   *
   * @param array<int|string> $majors
   *   The selected Drupal majors.
   */
  public static function replaceImage(array $majors): void {
    $file = '.devcontainer/devcontainer.json';
    $content = @file_get_contents($file);

    if ($content === FALSE) {
      return;
    }

    $content = (string) preg_replace_callback(self::IMAGE_PATTERN, static function (array $matches) use ($majors): string {
      $image = DrupalVersions::devcontainerImage($majors, $matches['tag']);

      return str_starts_with($matches[0], $image . '@') ? $matches[0] : $image;
    }, $content);
    file_put_contents($file, $content);
  }

  /**
   * Replace the name in the dev container, written as a JSON string.
   *
   * The generic replacements insert a name as it is, so a quote or a backslash
   * in it would break the JSON.
   *
   * @param string $from
   *   The name to replace.
   * @param string $to
   *   The name that replaces it.
   */
  public static function replaceName(string $from, string $to): void {
    $file = '.devcontainer/devcontainer.json';
    $content = @file_get_contents($file);

    if ($content === FALSE) {
      return;
    }

    $encode = static fn(string $name): string => json_encode($name, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    file_put_contents($file, str_replace('"name": ' . $encode($from), '"name": ' . $encode($to), $content));
  }

}
