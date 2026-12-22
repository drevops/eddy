<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Step;

use DrevOps\Eddy\Installer\InstallSettings;

/**
 * A step that turns a part of the template into the project.
 */
interface StepInterface {

  /**
   * Describe the step while it runs.
   *
   * @return string
   *   The label.
   */
  public function label(): string;

  /**
   * Run the step in the current directory.
   *
   * @param \DrevOps\Eddy\Installer\InstallSettings $settings
   *   The settings of the installation.
   *
   * @return string
   *   What the step did, or an empty string for nothing to report.
   */
  public function run(InstallSettings $settings): string;

}
