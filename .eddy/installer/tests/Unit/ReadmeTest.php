<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Installer\Update\Readme;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests the merge of a project's README into the README of a release.
 */
final class ReadmeTest extends UnitTestCase {

  protected const string INSTALLED = <<<'EOT'
    <h1>Acme</h1>

    old badge

    ---

    **Acme** solves a problem for someone.

    ## Features

    - **Your first feature** - Describe it.

    ## Requirements

    None.

    ## Dropped

    Template text.

    ## Contributing

    Old line.

    ---
    _This repository was created using the [Old](https://example.com) template_

    EOT;

  protected const string RELEASE = <<<'EOT'
    <h1>Acme</h1>

    new badge

    ---

    **Acme** solves a problem for someone. Describe it.

    ## Features

    - **Your first feature** - Describe it in 1 sentence.

    ## Requirements

    None.

    ## Contributing

    New line.

    ---
    _This repository was created using the [Eddy](https://example.com) template_

    EOT;

  /**
   * @param array<string, string> $changes
   * @param array<string, string> $expected
   */
  #[DataProvider('dataProviderMerge')]
  public function testMerge(array $changes, array $expected, bool $is_installed = TRUE): void {
    $actual = Readme::merge(strtr(self::INSTALLED, $changes), self::RELEASE, $is_installed ? self::INSTALLED : NULL);

    $this->assertSame(strtr(self::RELEASE, $expected), $actual);
  }

  public static function dataProviderMerge(): \Iterator {
    $intro = '**Acme** solves a problem for someone.';
    $release_intro = $intro . ' Describe it.';
    $feature = '- **Your first feature** - Describe it.';
    $release_feature = '- **Your first feature** - Describe it in 1 sentence.';

    yield 'untouched' => [[], []];
    yield 'intro' => [[$intro => 'Acme counts.'], [$release_intro => 'Acme counts.']];
    yield 'section' => [[$feature => '- Counts.'], [$release_feature => '- Counts.']];
    yield 'section with a placeholder left' => [[$feature => "- Counts.\n" . $feature], []];
    yield 'section without a placeholder in the release' => [["None.\n" => "PHP.\n"], ["None.\n" => "PHP.\n"]];
    yield 'template section' => [['Old line.' => 'Own line.'], ['New line.' => 'Own line.']];
    yield 'heading with an emoji' => [['## Features' => '## 🎉 Features', $feature => '- Counts.'], ['## Features' => '## 🎉 Features', $release_feature => '- Counts.']];
    yield 'heading of an emoji only' => [['## Dropped' => '## 🎉'], ["None.\n" => "None.\n\n## 🎉\n\nTemplate text.\n"]];
    yield 'own sections' => [['## Dropped' => "## Usage\n\nUse.\n\n## Usage"], ["None.\n" => "None.\n\n## Usage\n\nUse.\n\n## Usage\n\nTemplate text.\n"]];
    yield 'indented heading' => [[$feature => $feature . "\n\n  ## Usage\n\nUse."], [$release_feature => $release_feature . "\n\n  ## Usage\n\nUse."]];
    yield 'own section in the end' => [["---\n_This" => "## Credits\n\nBob.\n\n---\n_This"], ["---\n_This" => "## Credits\n\nBob.\n\n---\n_This"]];
    yield 'changed section that the release dropped' => [['Template text.' => 'Own text.'], ["None.\n" => "None.\n\n## Dropped\n\nOwn text.\n"]];
    yield 'headings and rules in code' => [[$feature => "```bash\n## Not a heading\n---\n~~~\n``` x\n```"], [$release_feature => "```bash\n## Not a heading\n---\n~~~\n``` x\n```"]];
    yield 'header and footer' => [['old badge' => 'own badge', '[Old]' => '[Own]'], []];
    yield 'line endings' => [["\n" => "\r\n"], []];
    yield 'unknown release' => [[], ["None.\n" => "None.\n\n## Dropped\n\nTemplate text.\n", 'New line.' => 'Old line.'], FALSE];
    yield 'unknown release, filled in' => [[$feature => '- Counts.'], [$release_feature => '- Counts.', "None.\n" => "None.\n\n## Dropped\n\nTemplate text.\n", 'New line.' => 'Old line.'], FALSE];
  }

  #[DataProvider('dataProviderMergeWithoutParts')]
  public function testMergeWithoutParts(string $project, string $release, string $expected): void {
    $this->assertSame($expected, Readme::merge($project, $release, NULL));
  }

  public static function dataProviderMergeWithoutParts(): \Iterator {
    yield 'empty project' => ['', "Header\n\n## A\n\nText\n", "Header\n\n## A\n\nText\n"];
    yield 'project without a header' => ["## B\n\nOwn\n", "Header\n\n## A\n\nText\n", "Header\n\n## B\n\nOwn\n\n## A\n\nText\n"];
    yield 'project without a separator' => ["# Acme\n\n[![Badge](a.svg)](b)\n\nOwn intro.\n\n## A\n\nOwn\n", "Header\n\n---\n\nText\n\n## A\n\nText\n", "Header\n\n---\n\nOwn intro.\n\n## A\n\nOwn\n"];
    yield 'project without a separator and with code' => ["# Acme\n\nOwn:\n\n```html\n<b>\n---\n```\n\n## A\n\nOwn\n", "Header\n\n---\n\nText\n\n## A\n\nText\n", "Header\n\n---\n\nOwn:\n\n```html\n<b>\n---\n```\n\n## A\n\nOwn\n"];
    yield 'project without a separator and an intro' => ["# Acme\n\n## A\n\nOwn\n", "Header\n\n---\n\nText\n\n## A\n\nText\n", "Header\n\n---\n\nText\n\n## A\n\nOwn\n"];
    yield 'release without an intro' => ["Header\n\n---\n\nOwn intro.\n\n## A\n\nText\n", "Header\n\n---\n\n## A\n\nText\n", "Header\n\n---\n\nOwn intro.\n\n## A\n\nText\n"];
  }

  /**
   * A new placeholder of the template needs an entry in 'PLACEHOLDERS'.
   */
  public function testPlaceholdersCoverTemplate(): void {
    $template = File::read(self::rootDir() . '/README.dist.md');
    $this->assertSame($template, Readme::normalize($template), 'The merge changes nothing else in the README.');

    $body = explode("\n---\n", $template)[1];
    $sections = preg_split('/^(?=## )/m', $body) ?: [];
    $with = array_filter($sections, static fn(string $section): bool => array_filter(Readme::PLACEHOLDERS, static fn(string $placeholder): bool => str_contains($section, $placeholder)) !== []);
    $names = array_map(static fn(string $section): string => trim(explode("\n", trim($section))[0]), array_diff($sections, $with));

    $this->assertSame(['## Installation', '## Additional requirements', '## Contributing', '## Security'], array_values($names));
  }

}
