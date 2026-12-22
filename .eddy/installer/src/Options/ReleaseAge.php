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
   * units that it reads: whole numbers of minutes to years, in full or
   * abbreviated, such as '12 hours', '3d' or '1 week 2 days'.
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

    $part = '\d+ *(?:minutes?|mins?|m|hours?|hrs?|h|days?|d|weeks?|w|months?|years?|yrs?|y)';

    if (preg_match('/^' . $part . '(?: *' . $part . ')*$/D', $age) !== 1) {
      return 'Minimum release age must be a number and a unit, such as 12 hours or 3 days.';
    }

    return NULL;
  }

}
