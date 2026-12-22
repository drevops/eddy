<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Options;

/**
 * The minimum age of a release that Renovate offers.
 */
class ReleaseAge {

  /**
   * The age that the template's 'renovate.json' holds.
   */
  public const DEFAULT = '12 hours';

  /**
   * Check a minimum release age.
   *
   * Renovate ignores a duration that it can't parse, so the check accepts only
   * what it reads: minutes to years in any letter case, in full or abbreviated,
   * such as '12 hours', '3d', '1.5 weeks' or '1 week 2 days'. Renovate reads
   * months as whole numbers only.
   *
   * @param string $age
   *   The age.
   *
   * @return string|null
   *   The reason the age is not valid, or NULL when it is.
   */
  public static function error(string $age): ?string {
    if ($age === '') {
      return 'Minimum release age is required.';
    }

    $part = '(?:\d+(?:\.\d+)? *(?:minutes?|mins?|m|hours?|hrs?|h|days?|d|weeks?|w|years?|yrs?|y)|\d+ *months?)';

    if (preg_match('/^' . $part . '(?: *' . $part . ')*$/Di', $age) !== 1) {
      return 'Minimum release age must be a number and a unit, such as 12 hours or 3 days.';
    }

    return NULL;
  }

}
