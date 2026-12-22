<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Step;

use DrevOps\Eddy\Installer\InstallSettings;
use DrevOps\Eddy\Installer\Template\Files;

/**
 * Keeps the agent files, or removes them.
 */
class AgentsStep implements StepInterface {

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return 'Setting up the agent files';
  }

  /**
   * Keep the agent files, or remove them.
   *
   * This step runs first, so the later steps find no 'AGENTS.md' to render and
   * no '.claude/settings.json' to trim.
   *
   * @param \DrevOps\Eddy\Installer\InstallSettings $settings
   *   The settings of the installation.
   *
   * @return string
   *   Whether the project has the agent files.
   */
  public function run(InstallSettings $settings): string {
    if (!$settings->removeAgents) {
      return 'Kept the agent files';
    }

    @unlink('AGENTS.md');
    @unlink('CLAUDE.md');
    @unlink('.claude/settings.json');
    // 'rmdir()' leaves a '.claude' that holds the project's own files.
    @rmdir('.claude');
    Files::removeBlocks('DEV_AGENTS');

    return 'No agent files';
  }

}
