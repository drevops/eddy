<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Utils;

/**
 * Turns PHP errors into exceptions.
 */
class ErrorHandler {

  /**
   * Turn a reported error into an exception.
   *
   * Deprecations go to the PHP error handler, so a deprecation raised by a
   * newer PHP prints a notice and does not stop the run.
   *
   * @param int $severity
   *   The level of the error.
   * @param string $message
   *   The error message.
   * @param string $file
   *   The file the error was raised in.
   * @param int $line
   *   The line the error was raised on.
   *
   * @return bool
   *   FALSE for a deprecation or an error that 'error_reporting()' excludes.
   *
   * @throws \ErrorException
   *   For every other error.
   */
  public static function handle(int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0 || in_array($severity, [E_DEPRECATED, E_USER_DEPRECATED], TRUE)) {
      return FALSE;
    }

    throw new \ErrorException($message, 0, $severity, $file, $line);
  }

}
