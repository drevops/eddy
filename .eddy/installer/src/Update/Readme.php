<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Update;

/**
 * Merges the README of a project into the README of a release.
 *
 * A README splits into its header, which ends with the first '---' line, the
 * intro below it, a section per '##' heading and the footer. Without that line,
 * the header ends with its last title, badge or HTML line.
 */
class Readme {

  /**
   * The text that a project replaces when it fills in a section.
   */
  public const PLACEHOLDERS = [
    'solves a problem for someone',
    'Your first feature',
    'Your second feature',
    'Your third feature',
    'Describe the first step after installing',
    'Describe what to do after installing',
    'needs beyond Drupal core, such as modules, libraries or APIs',
    'List the modules and libraries that work well with',
    'differs from projects with similar functionality',
    'Link to where people can support the development of',
    'Link to walkthroughs, external documentation or a demo site',
  ];

  /**
   * The key of the logo, the title and the badges.
   */
  protected const HEADER = 'header';

  /**
   * The key of the text between the header and the first heading.
   */
  protected const INTRO = 'intro';

  /**
   * The key of the line that names the template.
   */
  protected const FOOTER = 'footer';

  /**
   * Merge the sections that a project wrote into the README of a release.
   *
   * A section stays when it holds no placeholder text and differs from the
   * installed release. The header and the footer always come from the release.
   *
   * @param string $project
   *   The README of the project.
   * @param string $release
   *   The README of the release.
   * @param string|null $installed
   *   The README of the installed release, or NULL when it is unknown.
   *
   * @return string
   *   The merged README, normalized as 'normalize()' does.
   */
  public static function merge(string $project, string $release, ?string $installed): string {
    $merged = self::sections($release);
    $untouched = $installed === NULL ? [] : self::sections($installed);
    $previous = self::HEADER;

    foreach (self::sections($project) as $key => $text) {
      if (self::isOwn($key, $text, $untouched)) {
        if (!isset($merged[$key])) {
          // A section that the release lacks follows the one before it.
          $offset = (int) array_search($previous, array_keys($merged), TRUE) + 1;
          $merged = [...array_slice($merged, 0, $offset), $key => $text, ...array_slice($merged, $offset)];
        }

        $merged[$key] = $text;
      }

      if (isset($merged[$key])) {
        $previous = $key;
      }
    }

    return self::join($merged);
  }

  /**
   * Check whether a merge loses a change of the project.
   *
   * @param string $project
   *   The README of the project.
   * @param string $release
   *   The README of the release.
   * @param string $installed
   *   The README of the installed release.
   *
   * @return bool
   *   TRUE when a change is in neither the kept sections nor the release.
   */
  public static function losesChanges(string $project, string $release, string $installed): bool {
    $own = self::sections($project);
    $new = self::sections($release);
    $kept = self::sections(self::merge($project, $installed, $installed));

    foreach (array_keys($kept) as $key) {
      if (($own[$key] ?? NULL) !== ($new[$key] ?? NULL)) {
        continue;
      }

      if (isset($own[$key])) {
        $kept[$key] = $own[$key];
      }
      else {
        unset($kept[$key]);
      }
    }

    return self::join($kept) !== self::join($own);
  }

  /**
   * Normalize the line endings and the blank lines between the sections.
   *
   * @param string $content
   *   The README.
   *
   * @return string
   *   The README, with 1 blank line between its sections.
   */
  public static function normalize(string $content): string {
    return self::join(self::sections($content));
  }

  /**
   * Check whether a project wrote a section.
   *
   * @param string $key
   *   The key of the section.
   * @param string $text
   *   The section.
   * @param array<string, string> $untouched
   *   The sections of the installed release.
   *
   * @return bool
   *   TRUE when the section is filled in and isn't the template's own.
   */
  protected static function isOwn(string $key, string $text, array $untouched): bool {
    if (in_array($key, [self::HEADER, self::FOOTER], TRUE) || $text === ($untouched[$key] ?? NULL)) {
      return FALSE;
    }

    return array_filter(self::PLACEHOLDERS, static fn(string $placeholder): bool => str_contains($text, $placeholder)) === [];
  }

  /**
   * Split a README into its sections.
   *
   * @param string $content
   *   The README.
   *
   * @return array<string, string>
   *   The text of each section with its heading, without the blank lines
   *   around it, keyed by the heading. The header is always there.
   */
  protected static function sections(string $content): array {
    $lines = explode("\n", str_replace("\r\n", "\n", $content));
    $sections = [self::HEADER => []];
    $key = self::HEADER;
    $fence = NULL;

    foreach ($lines as $index => $line) {
      $sections[$key][] = $line;

      if (preg_match('/^ {0,3}(`{3,}|~{3,})(.*)$/', $line, $matches) === 1) {
        if ($fence === NULL) {
          $fence = $matches[1];
        }
        elseif (str_starts_with($matches[1], $fence) && trim($matches[2]) === '') {
          $fence = NULL;
        }

        continue;
      }

      if ($fence !== NULL) {
        continue;
      }

      if ($line === '---' && str_starts_with($lines[$index + 1] ?? '', '_This repository was created using')) {
        array_pop($sections[$key]);
        $key = self::FOOTER;
        $sections[$key] = [$line];
      }
      elseif ($line === '---' && $key === self::HEADER) {
        $key = self::INTRO;
        $sections[$key] = [];
      }
      elseif (preg_match('/^ {0,3}##\s+(.+)$/', $line, $matches) === 1) {
        array_pop($sections[$key]);
        $key = self::headingKey($matches[1], $sections);
        $sections[$key] = [$line];
      }
    }

    if (!isset($sections[self::INTRO]) && !in_array('---', $sections[self::HEADER], TRUE)) {
      // Without a separator, the header ends with its last title, badge or
      // HTML line.
      $marks = preg_grep('/^\s*(<|#\s|\[?!\[)/', $sections[self::HEADER]) ?: [];

      if ($marks !== []) {
        $intro = array_splice($sections[self::HEADER], (int) array_key_last($marks) + 1);
        $sections = [self::HEADER => $sections[self::HEADER], self::INTRO => $intro] + $sections;
      }
    }

    $sections = array_map(static fn(array $lines): string => trim(implode("\n", $lines), "\n"), $sections);

    return array_filter($sections, static fn(string $text, string $key): bool => $text !== '' || $key === self::HEADER, ARRAY_FILTER_USE_BOTH);
  }

  /**
   * Build the key of a section from its heading.
   *
   * @param string $heading
   *   The heading, which can have an emoji before or after its words.
   * @param array<string, mixed> $sections
   *   The sections before it.
   *
   * @return string
   *   The key. A repeated heading gets a number.
   */
  protected static function headingKey(string $heading, array $sections): string {
    $words = preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $heading) ?: $heading;
    $base = '## ' . strtolower($words);
    $key = $base;

    for ($count = 2; isset($sections[$key]); $count++) {
      $key = $base . ' #' . $count;
    }

    return $key;
  }

  /**
   * Join sections into a README.
   *
   * @param array<string, string> $sections
   *   The sections.
   *
   * @return string
   *   The README.
   */
  protected static function join(array $sections): string {
    return implode("\n\n", array_filter($sections, static fn(string $text): bool => $text !== '')) . "\n";
  }

}
