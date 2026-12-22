<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Options;

use DrevOps\Eddy\Installer\Utils\Strings;

/**
 * The command wrappers that a project can keep.
 */
class CommandWrappers {

  /**
   * Define the selectable command wrappers.
   *
   * @return array<string, string>
   *   Map of command wrapper to its label.
   */
  public static function options(): array {
    return [
      'ahoy' => 'Ahoy',
      'makefile' => 'Makefile',
    ];
  }

  /**
   * Define the hints shown under the focused command wrapper.
   *
   * @return array<string, string>
   *   Map of command wrapper to its hint.
   */
  public static function hints(): array {
    return [
      'ahoy' => 'Adds .ahoy.yml for commands such as "ahoy build" and "ahoy test". Contributors install Ahoy to run them.',
      'makefile' => 'Adds a Makefile for commands such as "make build" and "make test". Most macOS and Linux systems already have Make.',
    ];
  }

  /**
   * Map each command wrapper to the binary that runs it.
   *
   * @return array<string, string>
   *   The binaries, keyed by wrapper, in the order the template names them.
   */
  public static function binaries(): array {
    return [
      'makefile' => 'make',
      'ahoy' => 'ahoy',
    ];
  }

  /**
   * Map each command wrapper to the file that defines its commands.
   *
   * @return array<string, string>
   *   The files, keyed by wrapper.
   */
  public static function files(): array {
    return [
      'ahoy' => '.ahoy.yml',
      'makefile' => 'Makefile',
    ];
  }

  /**
   * Render a command for each of the given command wrappers.
   *
   * @param array<string> $command_wrapper
   *   The command wrappers.
   * @param string $command
   *   The command, or an empty string for the binaries alone.
   *
   * @return string
   *   The commands, such as "`make build` or `ahoy build`".
   */
  public static function text(array $command_wrapper, string $command = ''): string {
    $commands = [];

    foreach (self::binaries() as $wrapper => $binary) {
      if (in_array($wrapper, $command_wrapper, TRUE)) {
        $commands[] = '`' . ($command === '' ? $binary : $binary . ' ' . $command) . '`';
      }
    }

    return Strings::joinList($commands, 'or');
  }

}
