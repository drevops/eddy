<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Options;

/**
 * The email address that a security policy names.
 */
class SecurityEmail {

  /**
   * The address that the template's 'SECURITY.dist.md' holds.
   */
  public const PLACEHOLDER = 'security@example.com';

  /**
   * Check a security contact email.
   *
   * @param string $email
   *   The email address, or an empty string for none.
   *
   * @return string|null
   *   The reason the address is not valid, or NULL when it is.
   */
  public static function error(string $email): ?string {
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) !== FALSE) {
      return NULL;
    }

    return 'Security contact email must be an email address, such as ' . self::PLACEHOLDER . '.';
  }

}
