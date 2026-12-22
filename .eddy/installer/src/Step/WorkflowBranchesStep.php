<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Step;

use DrevOps\Eddy\Installer\InstallSettings;
use DrevOps\Eddy\Installer\Utils\Strings;
use DrevOps\Eddy\Installer\Workflow\WorkflowBranches;

/**
 * Sets the branches of the shipped workflows.
 */
class WorkflowBranchesStep implements StepInterface {

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return 'Setting the workflow branches';
  }

  /**
   * Set the branches that the shipped workflows run on.
   *
   * @param \DrevOps\Eddy\Installer\InstallSettings $settings
   *   The settings of the installation.
   *
   * @return string
   *   The branches.
   */
  public function run(InstallSettings $settings): string {
    return 'Set to ' . Strings::joinList(WorkflowBranches::apply($settings->branches, $settings->defaultBranch !== NULL));
  }

}
