<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Step;

use DrevOps\Eddy\Installer\InstallSettings;
use DrevOps\Eddy\Installer\Options\DrupalVersions;
use DrevOps\Eddy\Installer\Template\Files;
use DrevOps\Eddy\Installer\Utils\Strings;

/**
 * Targets the selected Drupal majors.
 */
class DrupalVersionsStep implements StepInterface {

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return 'Targeting the Drupal versions';
  }

  /**
   * Target the selected Drupal majors and record the template version.
   *
   * @param \DrevOps\Eddy\Installer\InstallSettings $settings
   *   The settings of the installation.
   *
   * @return string
   *   The targeted majors.
   *
   * @throws \Exception
   *   When no major is selected.
   */
  public function run(InstallSettings $settings): string {
    // Normalize both sides to strings: PHP casts numeric-string array keys to
    // integers, so 'array_keys()' returns ints that would never strictly match
    // the string selection.
    $supported_majors = array_map(strval(...), array_keys(DrupalVersions::options()));
    $selected_majors = array_map(strval(...), $settings->drupalVersions);

    if ($selected_majors === []) {
      throw new \Exception('At least one Drupal version is required.');
    }

    self::processText($selected_majors);

    // 'processText()' finds the majors with a PHPUnit
    // configuration of their own by their files, so the files go after it.
    self::removeVersions(array_diff($supported_majors, $selected_majors));

    return Strings::joinList(array_intersect_key(DrupalVersions::options(), array_flip($selected_majors)));
  }

  /**
   * Render the text that follows from the targeted Drupal majors.
   *
   * The template names every supported major in the 'core_version_requirement'
   * of the extension, and its README shows a badge for every PHP version they
   * support. Each is replaced with the same text for the selected majors.
   *
   * @param array<string> $majors
   *   The selected Drupal majors.
   */
  public static function processText(array $majors): void {
    $supported = array_map(strval(...), array_keys(DrupalVersions::options()));

    Files::replace(DrupalVersions::coreVersionRequirement($supported), DrupalVersions::coreVersionRequirement($majors));
    Files::replace(DrupalVersions::phpBadges($supported), DrupalVersions::phpBadges($majors));
  }

  /**
   * Remove deselected Drupal majors from the project.
   *
   * Removing a major strips its '#;< DRUPAL_<major> ... #;> DRUPAL_<major>'
   * blocks from every project file. Markers for kept majors are stripped later
   * by 'Files::removeMarkerLines()'.
   *
   * @param array<string> $majors
   *   The Drupal majors to remove.
   */
  public static function removeVersions(array $majors): void {
    foreach ($majors as $major) {
      Files::removeBlocks('DRUPAL_' . $major);
    }
  }

}
