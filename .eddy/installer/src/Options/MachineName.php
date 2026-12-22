<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Options;

/**
 * The machine name of an extension.
 */
class MachineName {

  /**
   * Check a machine name.
   *
   * @param string $machine_name
   *   The machine name.
   *
   * @return string|null
   *   The reason the machine name is not valid, or NULL when it is.
   */
  public static function error(string $machine_name): ?string {
    if ($machine_name === '') {
      return 'Machine name is required.';
    }

    if (!preg_match('/^[a-z][a-z0-9_]*$/', $machine_name)) {
      return 'Machine name must start with a lowercase letter and contain only lowercase letters, digits, and underscores.';
    }

    return NULL;
  }

}
