<?php

/**
 * @file
 * The error handler and the entrypoint.
 */

declare(strict_types=1);

/**
 * Turn a reported error into an exception.
 *
 * Deprecations go to the PHP error handler, so a deprecation raised by a newer
 * PHP prints a notice and does not stop the run.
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
function handle_error(int $severity, string $message, string $file, int $line): bool {
  if ((error_reporting() & $severity) === 0 || in_array($severity, [E_DEPRECATED, E_USER_DEPRECATED], TRUE)) {
    return FALSE;
  }

  throw new \ErrorException($message, 0, $severity, $file, $line);
}

// Entrypoint.
//
// @codeCoverageIgnoreStart
ini_set('display_errors', 1);

if (PHP_SAPI !== 'cli' || !empty($_SERVER['REMOTE_ADDR'])) {
  die('This script can be only ran from the command line.');
}

// Allow to skip the script run.
if (getenv('SCRIPT_RUN_SKIP') != 1) {
  set_error_handler(handle_error(...));

  try {
    $argv = is_array($_SERVER['argv'] ?? NULL) ? array_filter($_SERVER['argv'], is_string(...)) : [];
    exit(main($argv));
  }
  catch (\ErrorException $exception) {
    print "\n" . 'RUNTIME ERROR: ' . $exception->getMessage() . "\n";
    exit($exception->getCode() === 0 ? 1 : $exception->getCode());
  }
  catch (\Exception $exception) {
    print "\n" . 'ERROR: ' . $exception->getMessage() . "\n";
    exit($exception->getCode() == 0 ? 1 : $exception->getCode());
  }
}
// @codeCoverageIgnoreEnd
