<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests the version increment the release drafter configuration resolves.
 *
 * Release Drafter resolves the increment through `categories` and warns that
 * the top-level `version-resolver` block is deprecated.
 *
 * Once that block is removed upstream, a configuration still relying on it
 * silently falls back to the built-in `patch` increment. The next draft is
 * then named after the wrong release.
 */
#[Group('p0')]
final class ReleaseDrafterConfigTest extends UnitTestCase {

  public function testDeprecatedVersionResolverIsAbsent(): void {
    $this->assertArrayNotHasKey('version-resolver', self::config(), 'The `version-resolver` block is deprecated: version resolution belongs in `categories`.');
  }

  public function testResolvedIncrementIsMinor(): void {
    $categories = self::config()['categories'] ?? NULL;

    if (!is_array($categories)) {
      $this->fail('The release drafter configuration declares no `categories`.');
    }

    $increments = [];

    foreach ($categories as $category) {
      if (!is_array($category)) {
        continue;
      }

      if (($category['type'] ?? NULL) !== 'version-resolver') {
        continue;
      }

      // A category that carries no condition matches every change, so it holds
      // the increment that applies when no other category does. An empty
      // `when` list expresses the same thing: Release Drafter matches every
      // change once the parsed condition list is empty.
      if (($category['when'] ?? []) !== []) {
        continue;
      }

      // Release Drafter assumes `patch` for a category that names no
      // increment.
      $increments[] = $category['semver-increment'] ?? 'patch';
    }

    $this->assertSame(['minor'], $increments, 'Exactly one `version-resolver` category with no `when` condition must resolve the "minor" increment.');
  }

  /**
   * Tests that drafts and releases are not filtered by target branch.
   *
   * GitHub records the default branch as the target of a release created on
   * an existing tag, so the filter still matches a major branch's draft. It
   * also drops releases published before a default branch change from the
   * previous release lookup.
   */
  public function testDraftsAreNotFilteredByCommitish(): void {
    $this->assertArrayNotHasKey('filter-by-commitish', self::config(), 'The `filter-by-commitish` option must not be set: it keeps no major branch draft apart and hides earlier releases after a default branch change.');
  }

  /**
   * Read the release drafter configuration.
   *
   * @return array<mixed, mixed>
   *   The parsed configuration.
   */
  protected static function config(): array {
    $path = self::rootDir() . '/.github/release-drafter.yml';
    $parsed = Yaml::parse(File::read($path));

    if (!is_array($parsed)) {
      self::fail(sprintf('%s does not parse to a mapping.', basename($path)));
    }

    return $parsed;
  }

}
