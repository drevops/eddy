<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Tests\Traits;

/**
 * Reads the variables and their options from the help of the installer.
 */
trait InstallerHelpTrait {

  /**
   * List the 'INSTALL_*' variables that the help describes.
   *
   * @param string $help
   *   The output of 'install.php --help'.
   *
   * @return array<int, string>
   *   The variable names, in order of appearance.
   */
  protected static function installerHelpVariables(string $help): array {
    preg_match_all('/^ {2}(INSTALL_\w+)/m', $help, $matches);

    self::assertNotSame([], $matches[1], 'The help of install.php lists no variables.');

    return $matches[1];
  }

  /**
   * List the options that the help names after 'One or more of:'.
   *
   * @param string $help
   *   The output of 'install.php --help'.
   * @param string $variable
   *   The variable, such as 'INSTALL_TOOLS'.
   *
   * @return array<int, string>
   *   The options, in order of appearance.
   */
  protected static function installerHelpOptions(string $help, string $variable): array {
    // An entry runs up to the next line that is indented by 2 spaces only.
    preg_match('/^ {2}' . preg_quote($variable, '/') . '\s.*?(?=^ {2}\S|^$|\z)/ms', $help, $entry);
    $text = (string) preg_replace('/\s+/', ' ', $entry[0] ?? '');
    preg_match('/One or more of: ([\w, ]+)\./', $text, $matches);
    $options = $matches[1] ?? '';

    self::assertNotSame('', $options, sprintf('The help of install.php lists no options of %s.', $variable));

    return explode(', ', $options);
  }

}
