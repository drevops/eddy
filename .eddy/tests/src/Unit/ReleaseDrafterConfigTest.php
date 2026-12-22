<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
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
   * Tests that pull request titles render as plain text in the draft.
   *
   * A title holds text from any pull request author, and the draft goes out
   * with the release once a maintainer publishes it.
   */
  #[DataProvider('dataProviderChangeTitleEscapes')]
  public function testChangeTitleEscapes(string $character): void {
    $escapes = self::config()['change-title-escapes'] ?? '';

    if (!is_string($escapes)) {
      $this->fail('The `change-title-escapes` setting is not a string.');
    }

    $this->assertStringContainsString($character, $escapes, sprintf('The `change-title-escapes` setting must escape "%s".', $character));
  }

  /**
   * Data provider for testChangeTitleEscapes().
   *
   * @return \Iterator<string, array{string}>
   *   The characters that a title must not use as markdown.
   */
  public static function dataProviderChangeTitleEscapes(): \Iterator {
    yield 'backslash' => ['\\'];
    yield 'html tag' => ['<'];
    yield 'emphasis asterisk' => ['*'];
    yield 'emphasis underscore' => ['_'];
    yield 'html entity' => ['&'];
    yield 'link opening bracket' => ['['];
    yield 'link closing bracket' => [']'];
    yield 'mention' => ['@'];
  }

  /**
   * Tests that change templates use no variable that Release Drafter removed.
   *
   * Release Drafter 8 stops with a configuration error when a change template
   * holds an unprefixed change variable, so no draft gets updated.
   */
  #[DataProvider('dataProviderChangeTemplateUsesNoRemovedVariables')]
  public function testChangeTemplateUsesNoRemovedVariables(string $key): void {
    $template = self::config()[$key] ?? '';

    if (!is_string($template)) {
      $this->fail(sprintf('The `%s` setting is not a string.', $key));
    }

    preg_match_all('/\$(?:CATEGORY|TITLE|NUMBERS|NUMBER|AUTHORS|AUTHOR|AUTHOR_URL|BODY|URL|BASE_REF_NAME|HEAD_REF_NAME)\b/', $template, $matches);

    $this->assertSame([], $matches[0], sprintf('The `%s` setting uses variables that Release Drafter 8 removed: use the `$CHANGE_*` variables.', $key));
  }

  /**
   * Data provider for testChangeTemplateUsesNoRemovedVariables().
   *
   * @return \Iterator<string, array{string}>
   *   The change template settings.
   */
  public static function dataProviderChangeTemplateUsesNoRemovedVariables(): \Iterator {
    yield 'change-template' => ['change-template'];
    yield 'pr-template' => ['pr-template'];
    yield 'commit-template' => ['commit-template'];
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
