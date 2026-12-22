<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Step;

use DrevOps\Eddy\Installer\Config\RenovateConfig;
use DrevOps\Eddy\Installer\InstallSettings;

/**
 * Leaves the tool configuration to the tooling.
 */
class ToolingDefaultsStep implements StepInterface {

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return 'Leaving the tool configuration to the tooling';
  }

  /**
   * Leave the dev dependencies and the tool configuration to the tooling.
   *
   * The tooling ships every tool configuration file and the npm manifest, and
   * 'eddy-assemble' places each in the build unless the project has its own.
   *
   * @param \DrevOps\Eddy\Installer\InstallSettings $settings
   *   The settings of the installation.
   *
   * @return string
   *   What the project leaves to the tooling.
   */
  public function run(InstallSettings $settings): string {
    // Without 'package.json', the project has no npm dependencies to update.
    RenovateConfig::removeManager('npm');

    return 'Left the dev dependencies and the tool configuration to the tooling';
  }

}
