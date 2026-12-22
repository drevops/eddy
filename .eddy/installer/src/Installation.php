<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer;

use DrevOps\Eddy\Installer\Options\DrupalVersions;
use DrevOps\Eddy\Installer\Options\ExtensionTypes;
use DrevOps\Eddy\Installer\Options\MachineName;
use DrevOps\Eddy\Installer\Step\AgentsStep;
use DrevOps\Eddy\Installer\Step\CleanupStep;
use DrevOps\Eddy\Installer\Step\CommandWrapperStep;
use DrevOps\Eddy\Installer\Step\DevcontainerStep;
use DrevOps\Eddy\Installer\Step\DrupalVersionsStep;
use DrevOps\Eddy\Installer\Step\ExtensionStep;
use DrevOps\Eddy\Installer\Step\ToolingDefaultsStep;
use DrevOps\Eddy\Installer\Step\ToolsStep;
use DrevOps\Eddy\Installer\Step\WorkflowBranchesStep;

/**
 * The steps that turn the template into the project.
 */
class Installation {

  /**
   * Check the settings and run every step in the current directory.
   *
   * @param \DrevOps\Eddy\Installer\InstallSettings $settings
   *   The settings of the installation.
   *
   * @throws \Exception
   *   When a setting is missing or not supported.
   */
  public static function run(InstallSettings $settings): void {
    self::validate($settings);

    foreach (self::steps() as $step) {
      $step->run($settings);
    }
  }

  /**
   * Define the steps that turn the template into the extension, in order.
   *
   * @return array<string, \DrevOps\Eddy\Installer\Step\StepInterface>
   *   Map of step key to its step.
   */
  public static function steps(): array {
    return [
      'install_agents' => new AgentsStep(),
      'install_drupal_versions' => new DrupalVersionsStep(),
      'install_command_wrapper' => new CommandWrapperStep(),
      'install_tools' => new ToolsStep(),
      'install_tooling_defaults' => new ToolingDefaultsStep(),
      'install_devcontainer' => new DevcontainerStep(),
      'install_extension' => new ExtensionStep(),
      'install_workflow_branches' => new WorkflowBranchesStep(),
      'install_cleanup' => new CleanupStep(),
    ];
  }

  /**
   * Check that the settings describe a supported extension.
   *
   * @param \DrevOps\Eddy\Installer\InstallSettings $settings
   *   The settings of the installation.
   *
   * @throws \Exception
   *   When a setting is missing or not supported.
   */
  protected static function validate(InstallSettings $settings): void {
    if ($settings->name === '') {
      throw new \Exception('Name is required.');
    }

    $machine_name_error = MachineName::error($settings->machineName);

    if ($machine_name_error !== NULL) {
      throw new \Exception($machine_name_error);
    }

    if ($settings->type === '') {
      throw new \Exception('Type is required.');
    }

    if (!array_key_exists($settings->type, ExtensionTypes::specs())) {
      throw new \Exception(sprintf('Unsupported extension type: %s.', $settings->type));
    }

    if ($settings->drupalVersions === []) {
      throw new \Exception('At least one Drupal version is required.');
    }

    // Normalize both sides to strings: PHP casts numeric-string array keys to
    // integers, so 'array_keys()' returns ints that would never strictly match
    // the string selection.
    $supported_majors = array_map(strval(...), array_keys(DrupalVersions::options()));
    $unsupported_majors = array_diff(array_map(strval(...), $settings->drupalVersions), $supported_majors);

    if ($unsupported_majors !== []) {
      throw new \Exception(sprintf('Unsupported Drupal version: %s.', implode(', ', $unsupported_majors)));
    }
  }

}
