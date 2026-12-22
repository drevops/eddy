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
   * what it reads: minutes to years, in full or abbreviated, such as
   * '12 hours', '3d', '1.5 weeks' or '1 week 2 days'. Renovate reads months in
   * lowercase and as whole numbers only.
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

    // Renovate ends each part of a duration at a lowercase letter, so it reads
    // '3 DAYS' but not '1 WEEK 2 DAYS'.
    $parts = (array) preg_split('/(.*?[a-z]+)/', $age, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
    $pattern = '/^ *(?:\d+(?:\.\d+)? *(?i:minutes?|mins?|m|hours?|hrs?|h|days?|d|weeks?|w|years?|yrs?|y)|\d+ *months?)$/D';

    if (count((array) preg_grep($pattern, $parts)) !== count($parts)) {
      return 'Minimum release age must be a number and a unit, such as 12 hours or 3 days.';
    }

    return NULL;
  }

}
