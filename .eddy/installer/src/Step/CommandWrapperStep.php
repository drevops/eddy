<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Step;

use DrevOps\Eddy\Installer\Config\ClaudeSettings;
use DrevOps\Eddy\Installer\InstallSettings;
use DrevOps\Eddy\Installer\Options\CommandWrappers;
use DrevOps\Eddy\Installer\Template\Files;
use DrevOps\Eddy\Installer\Utils\Strings;

/**
 * Keeps the selected command wrappers.
 */
class CommandWrapperStep implements StepInterface {

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return 'Setting up the command wrappers';
  }

  /**
   * Keep the selected command wrappers and remove the others.
   *
   * @param \DrevOps\Eddy\Installer\InstallSettings $settings
   *   The settings of the installation.
   *
   * @return string
   *   The kept command wrappers.
   */
  public function run(InstallSettings $settings): string {
    $command_wrapper = $settings->commandWrapper;

    // Remove unwanted command wrappers and their wrapper-specific documentation
    // blocks (marked with '#;< DEV_AHOY' / '#;< DEV_MAKEFILE').
    if (!in_array('ahoy', $command_wrapper, TRUE)) {
      @unlink('.ahoy.yml');
      Files::removeBlocks('DEV_AHOY');
    }

    if (!in_array('makefile', $command_wrapper, TRUE)) {
      @unlink('Makefile');
      Files::removeBlocks('DEV_MAKEFILE');
    }

    // '#;< DEV_COMMAND_WRAPPER' marks documentation for any kept wrapper.
    // '#;< DEV_NO_COMMAND_WRAPPER' marks the direct commands that replace it
    // when no wrapper is kept.
    if ($command_wrapper === []) {
      Files::removeBlocks('DEV_COMMAND_WRAPPER');
    }
    else {
      Files::removeBlocks('DEV_NO_COMMAND_WRAPPER');
    }

    self::processText($command_wrapper);

    ClaudeSettings::trimCommandWrappers($command_wrapper);

    $kept = array_intersect_key(CommandWrappers::options(), array_flip($command_wrapper));

    return $kept === [] ? 'No command wrapper, so the commands run directly' : 'Kept ' . Strings::joinList($kept);
  }

  /**
   * Render the text that names the selected command wrappers.
   *
   * The template names both wrappers in phrases such as "`make build` or
   * `ahoy build`". Each is replaced with the same phrase for the selected
   * wrappers. Without a wrapper, these phrases sit in 'DEV_COMMAND_WRAPPER'
   * blocks instead, so only the 'AGENTS.md' note on what runs the tooling
   * installer changes.
   *
   * The Ahoy prerequisite in 'CONTRIBUTING.md' is optional only next to `make`,
   * so it loses that note when `make` is not kept.
   *
   * @param array<string> $command_wrapper
   *   The selected command wrappers.
   */
  public static function processText(array $command_wrapper): void {
    if ($command_wrapper === []) {
      Files::replace('The command wrappers and CI run it', 'CI runs it');

      return;
    }

    $wrappers = array_keys(CommandWrappers::binaries());

    foreach (['', 'build', 'eject <file>', 'info', 'lint', 'test'] as $command) {
      Files::replace(CommandWrappers::text($wrappers, $command), CommandWrappers::text($command_wrapper, $command));
    }

    if (!in_array('makefile', $command_wrapper, TRUE)) {
      Files::replace(', optional, as an alternative to `make`', '');
    }
  }

}
