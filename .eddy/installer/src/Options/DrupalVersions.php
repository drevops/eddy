<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Options;

/**
 * The Drupal majors that a project can target.
 */
class DrupalVersions {

  /**
   * Define the selectable Drupal major versions.
   *
   * The canonical list of supported majors, used both to build the installation
   * prompt and to prune deselected majors in 'Installation::run()'.
   *
   * Extending support takes a new entry here and '#;< DRUPAL_<major>' blocks
   * wherever the existing majors have them. '.eddy/CLAUDE.md' lists every step.
   *
   * @return non-empty-array<int, string>
   *   Map of major version to its human-readable label. PHP casts the
   *   numeric-string keys to integers.
   */
  public static function options(): array {
    return [
      '11' => 'Drupal 11',
      '12' => 'Drupal 12',
    ];
  }

  /**
   * Define the Drupal majors pre-selected in the installation prompt.
   *
   * A new extension targets current Drupal, so only the newest stable major
   * starts checked; older majors and a pre-release major are opted into. The
   * highest of these majors is the newest one with a stable release, which the
   * tooling's 'DRUPAL_STABLE_MAJOR' names as well.
   *
   * @return non-empty-list<string>
   *   The majors to start checked.
   */
  public static function defaults(): array {
    return ['12'];
  }

  /**
   * Define the 'core_version_requirement' constraint of each Drupal major.
   *
   * A major starts at its lowest release with security support.
   *
   * @return non-empty-array<int, string>
   *   Map of Drupal major to its Composer constraint. PHP casts the
   *   numeric-string keys to integers.
   */
  public static function constraints(): array {
    return [
      '11' => '^11.4',
      '12' => '^12',
    ];
  }

  /**
   * Define the PHP versions that each Drupal major supports.
   *
   * The 'test' matrix of '.github/workflows/test.yml' runs each major on the
   * lowest and the highest of its versions.
   *
   * @return non-empty-array<int, non-empty-list<string>>
   *   Map of Drupal major to its PHP versions, in ascending order. PHP casts
   *   the numeric-string keys to integers.
   */
  public static function phpVersions(): array {
    return [
      '11' => ['8.3', '8.4', '8.5'],
      '12' => ['8.5'],
    ];
  }

  /**
   * Render the 'core_version_requirement' of an extension.
   *
   * @param array<int|string> $majors
   *   The Drupal majors, in any order.
   *
   * @return string
   *   The line, such as 'core_version_requirement: ^11.4 || ^12'.
   */
  public static function coreVersionRequirement(array $majors): string {
    $known = self::constraints();
    $constraints = array_map(static fn(string $major): string => $known[(int) $major] ?? '^' . $major, self::sort($majors));

    return 'core_version_requirement: ' . implode(' || ', $constraints);
  }

  /**
   * Render the image that the dev container of a project starts.
   *
   * The name holds the lowest PHP version that the Drupal majors support, which
   * the 'test-php-min-*' jobs of '.github/workflows/test.yml' run, so Renovate
   * never moves a project to another PHP version.
   *
   * @param array<int|string> $majors
   *   The Drupal majors, in any order.
   * @param string $tag
   *   The image tag, such as '5.3.0'.
   *
   * @return string
   *   The image, such as 'ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0'.
   */
  public static function devcontainerImage(array $majors, string $tag): string {
    $php_versions = self::phpVersions();
    $versions = [];

    foreach ($majors as $major) {
      $versions[] = $php_versions[(int) $major][0] ?? NULL;
    }

    $versions = self::sortPhpVersions(array_values(array_filter($versions, is_string(...))));

    return 'ghcr.io/drevops/eddy-devcontainer-php' . ($versions[0] ?? '') . ':' . $tag;
  }

  /**
   * Render the README badges of the PHP versions that Drupal majors support.
   *
   * @param array<int|string> $majors
   *   The Drupal majors, in any order.
   *
   * @return string
   *   The badge lines, 1 per PHP version in ascending order, or an empty string
   *   for no majors.
   */
  public static function phpBadges(array $majors): string {
    $php_versions = self::phpVersions();
    $versions = [];

    foreach ($majors as $major) {
      $versions = array_merge($versions, $php_versions[(int) $major] ?? []);
    }

    $badges = array_map(static fn(string $version): string => '![PHP ' . $version . '](https://img.shields.io/badge/PHP-' . $version . '-777BB4.svg)', self::sortPhpVersions($versions));

    return implode("\n", $badges);
  }

  /**
   * Sort Drupal majors in numeric order and drop duplicates.
   *
   * @param array<int|string> $majors
   *   The Drupal majors.
   *
   * @return list<string>
   *   The sorted majors.
   */
  public static function sort(array $majors): array {
    $majors = array_unique(array_map(intval(...), $majors));
    sort($majors);

    return array_map(strval(...), $majors);
  }

  /**
   * Sort PHP versions in ascending order and drop duplicates.
   *
   * @param array<string> $versions
   *   The PHP versions, such as '8.3'.
   *
   * @return list<string>
   *   The sorted versions.
   */
  public static function sortPhpVersions(array $versions): array {
    $versions = array_unique($versions);
    sort($versions, SORT_NATURAL);

    return $versions;
  }

}
