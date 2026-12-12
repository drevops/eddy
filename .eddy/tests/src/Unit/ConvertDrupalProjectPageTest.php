<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\ProjectPage\Converter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function DrevOps\Eddy\ProjectPage\banner;
use function DrevOps\Eddy\ProjectPage\derive_repository;
use function DrevOps\Eddy\ProjectPage\derive_title;
use function DrevOps\Eddy\ProjectPage\main;
use function DrevOps\Eddy\ProjectPage\normalize_repository;
use function DrevOps\Eddy\ProjectPage\problems;
use function DrevOps\Eddy\ProjectPage\template_section;

/**
 * Tests for the 'convert-drupal-project-page' skill's converter.
 */
#[Group('p0')]
final class ConvertDrupalProjectPageTest extends UnitTestCase {

  protected const string REPOSITORY = 'https://github.com/owner/repo';

  protected const string BANNER = '{banner}';

  protected const string PLACEHOLDER_PROBLEM = 'The page holds placeholder text from the README that Eddy generates. Fill each placeholder in README.md or delete its section.';

  protected function setUp(): void {
    parent::setUp();

    require_once self::rootDir() . '/.eddy/skills/convert-drupal-project-page/scripts/convert-drupal-project-page.php';
  }

  /**
   * The README of a generated project, which 'update-snapshots' keeps current.
   *
   * It fills every section of the Drupal.org page template with placeholder
   * text, which the check reports.
   */
  public function testConvertGeneratedReadme(): void {
    $markdown = File::read(self::fixturesDir() . '/install/_baseline/README.md');

    $html = (new Converter())->convert($markdown);

    $this->assertSame(File::read(self::fixture('baseline/project-page.html')), $html);
    $this->assertSame([self::PLACEHOLDER_PROBLEM], problems($html));

    // The coding standard removes a 'use const' line, so the constant is read
    // by name.
    foreach (array_keys(constant('DrevOps\\Eddy\\ProjectPage\\TEMPLATE_SECTIONS')) as $key) {
      $this->assertStringContainsString('<h3 id="module-project--' . $key . '">', $html, sprintf('The generated README fills the %s section of the template.', $key));
    }
  }

  /**
   * A README with <details> features, a methods table and an END marker.
   */
  public function testConvertMethodsReadme(): void {
    $html = (new Converter())->convert(File::read(self::fixture('methods/README.md')));

    $this->assertSame(File::read(self::fixture('methods/project-page.html')), $html);
    $this->assertSame([], problems($html));
  }

  /**
   * @param list<string> $expected
   *   The expected blocks. The banner goes where a self::BANNER block is, or
   *   first when there is none.
   */
  #[DataProvider('dataProviderConvert')]
  public function testConvert(string $markdown, array $expected): void {
    $expected = in_array(self::BANNER, $expected, TRUE) ? $expected : [self::BANNER, ...$expected];
    $expected = array_map(static fn(string $block): string => $block === self::BANNER ? banner(self::REPOSITORY) : $block, $expected);

    $this->assertSame(implode("\n\n", $expected) . "\n", (new Converter())->convert($markdown, self::REPOSITORY));
  }

  public static function dataProviderConvert(): \Iterator {
    yield 'empty' => ['', []];
    yield 'no sections' => ["Only an introduction.\n", ['<p>Only an introduction.</p>', self::BANNER]];
    yield 'preamble prose as the intro' => ["![Badge](https://img.shields.io/x.svg)\n\nIntro.\n\n## Run\n\nRun it.\n", ['<p>Intro.</p>', self::BANNER, '<h3 id="run">Run</h3>', '<p>Run it.</p>']];
    yield 'section without a body' => ["## Empty\n\n## Next\n\nText.\n", ['<h3 id="empty">Empty</h3>', '<h3 id="next">Next</h3>', '<p>Text.</p>']];
    // The Drupal.org page template.
    yield 'template sections in template order, then the rest' => ["## Similar projects\n\nB.\n\n## FAQ\n\nQ.\n\n## ✨ Features\n\n- F\n\n## Requirements\n\nR.\n", ['<h3 id="module-project--features">Features</h3>', "<ul>\n  <li>F</li>\n</ul>", '<h3 id="module-project--additional-requirements">Additional Requirements</h3>', '<p>R.</p>', '<h3 id="module-project--similar-projects">Similar projects</h3>', '<p>B.</p>', '<h3 id="faq">FAQ</h3>', '<p>Q.</p>']];
    yield 'several README sections in 1 template section' => ["## Installation\n\nI.\n\n## Usage\n\nU.\n", ['<h3 id="module-project--post-installation">Post-Installation</h3>', '<h4 id="installation">Installation</h4>', '<p>I.</p>', '<h4 id="usage">Usage</h4>', '<p>U.</p>']];
    yield 'in-page links to template sections' => ["## Overview\n\nSee [Features](#features), [FAQ](#faq) and `#features`.\n\n## Features\n\nF.\n\n## FAQ\n\nQ.\n", ['<h3 id="module-project--features">Features</h3>', '<p>F.</p>', '<h3 id="overview">Overview</h3>', '<p>See <a href="#module-project--features">Features</a>, <a href="#faq">FAQ</a> and <code>#features</code>.</p>', '<h3 id="faq">FAQ</h3>', '<p>Q.</p>']];
    yield 'empty template section' => ["## Requirements\n\n## Features\n\nF.\n", ['<h3 id="module-project--features">Features</h3>', '<p>F.</p>', '<h3 id="module-project--additional-requirements">Additional Requirements</h3>']];
    yield 'windows line endings' => ["## Run\r\n\r\nLine 1\r\nline 2.\r\n", ['<h3 id="run">Run</h3>', '<p>Line 1 line 2.</p>']];

    // Where the user-facing part ends.
    yield 'END marker' => ["## Run\n\nRun it.\n\n[//]: # (END)\n\n## Maintenance\n\nMore.\n", ['<h3 id="run">Run</h3>', '<p>Run it.</p>']];
    yield 'Contributing' => ["## Run\n\nRun it.\n\n## Contributing\n\nSee CONTRIBUTING.md.\n\n## After\n\nMore.\n", ['<h3 id="run">Run</h3>', '<p>Run it.</p>']];
    yield 'Security' => ["## Run\n\nRun it.\n\n## Security\n\nReport it.\n", ['<h3 id="run">Run</h3>', '<p>Run it.</p>']];
    yield 'Contributing with an emoji' => ["## Run\n\nRun it.\n\n## 🤝 Contributing\n\nMore.\n", ['<h3 id="run">Run</h3>', '<p>Run it.</p>']];
    yield 'a heading that only starts with Contributing' => ["## Contributing guide for users\n\nText.\n", ['<h3 id="contributing-guide-for-users">Contributing guide for users</h3>', '<p>Text.</p>']];
    yield 'a section heading inside a fence' => ["## Run\n\n```bash\n## Contributing\necho 1\n```\n", ['<h3 id="run">Run</h3>', "<pre><code>## Contributing\necho 1\n</code></pre>"]];
    yield 'a section heading inside an HTML comment' => ["## Run\n\n<!--\n## Security\n[//]: # (END)\n-->\n\nRun it.\n", ['<h3 id="run">Run</h3>', '<p>Run it.</p>']];
    yield 'a 1-line HTML comment before a heading' => ["## Run\n\n<!-- note -->\n## Next\n\nText.\n", ['<h3 id="run">Run</h3>', '<h3 id="next">Next</h3>', '<p>Text.</p>']];
    yield 'an END marker inside a fence' => ["## Run\n\n```\n[//]: # (END)\n```\n", ['<h3 id="run">Run</h3>', "<pre><code>[//]: # (END)\n</code></pre>"]];

    // Code is emitted verbatim.
    yield 'fence' => ["## Code\n\n```php\n\$a->b('<p>' . \$c && \$d);\n```\n", ['<h3 id="code">Code</h3>', "<pre><code>\$a->b('<p>' . \$c && \$d);\n</code></pre>"]];
    yield 'tilde fence' => ["## Code\n\n~~~\na ~~ b\n~~~\n", ['<h3 id="code">Code</h3>', "<pre><code>a ~~ b\n</code></pre>"]];
    yield 'longer closing fence' => ["## Code\n\n```\n```js\n````\n", ['<h3 id="code">Code</h3>', "<pre><code>```js\n</code></pre>"]];
    yield 'unclosed fence' => ["## Code\n\n```\nrest\n", ['<h3 id="code">Code</h3>', "<pre><code>rest\n</code></pre>"]];
    yield 'empty fence' => ["## Code\n\n```\n```\n", ['<h3 id="code">Code</h3>', "<pre><code>\n</code></pre>"]];
    yield 'indented fence' => ["## Code\n\n  ```\n    nested\n  top\n  ```\n", ['<h3 id="code">Code</h3>', "<pre><code>  nested\ntop\n</code></pre>"]];
    yield 'dashes kept in code' => ["## Code\n\nA — b – c `x — y`\n\n```\np — q\n```\n", ['<h3 id="code">Code</h3>', '<p>A - b - c <code>x — y</code></p>', "<pre><code>p — q\n</code></pre>"]];
    yield 'tabs kept in code' => ["## Code\n\n```makefile\nbuild:\n\tmake all\n```\n", ['<h3 id="code">Code</h3>', "<pre><code>build:\n\tmake all\n</code></pre>"]];
    yield 'attributes kept in code' => ["## Code\n\n```html\n<div class=\"x\">y</div>\n```\n", ['<h3 id="code">Code</h3>', "<pre><code><div class=\"x\">y</div>\n</code></pre>"]];

    // GitHub-only lines.
    yield 'horizontal rules' => ["## A\n\nOne.\n\n---\n\n***\n\n_ _ _\n\nTwo.\n", ['<h3 id="a">A</h3>', '<p>One.</p>', '<p>Two.</p>']];
    yield 'div wrappers' => ["## A\n\n<div align=\"center\">\n\nText.\n\n</div>\n", ['<h3 id="a">A</h3>', '<p>Text.</p>']];
    yield 'Markdown comment' => ["## A\n\n[//]: # (Note to self)\nText.\n", ['<h3 id="a">A</h3>', '<p>Text.</p>']];
    yield 'HTML comment' => ["## A\n\n<!-- line 1\nline 2 -->\nText.\n", ['<h3 id="a">A</h3>', '<p>Text.</p>']];
    yield 'unclosed HTML comment' => ["## A\n\nText.\n\n<!-- open\n", ['<h3 id="a">A</h3>', '<p>Text.</p>']];
    yield 'Eddy footer' => ["## A\n\nText.\n\n---\n_This repository was created using the [Eddy](https://github.com/drevops/eddy) project template_\n", ['<h3 id="a">A</h3>', '<p>Text.</p>']];
    yield 'images' => ["## A\n\n![Logo](logo.png)\n[![Badge](b.svg)](https://ci.example.com)\n<img src=\"x.png\">\n\nText ![icon](i.png) here.\n", ['<h3 id="a">A</h3>', '<p>Text  here.</p>']];

    // Headings.
    yield 'heading levels' => ["# Title\n\n## A\n\n# One\n\n### Three ###\n\n#### Four\n\n###### Six\n", ['<p>Title</p>', self::BANNER, '<h3 id="a">A</h3>', '<h4 id="one">One</h4>', '<h4 id="three">Three</h4>', '<h5 id="four">Four</h5>', '<h6 id="six">Six</h6>']];
    yield 'heading emoji' => ["## 🚀 Launch it\n\n### :wrench: Tools\n\n### 🚀\n", ['<h3 id="-launch-it">Launch it</h3>', '<h4 id="-tools">Tools</h4>', '<h4 id="">🚀</h4>']];
    yield 'heading markup' => ["## Use `drush` & **more**!\n", ['<h3 id="use-drush--more">Use <code>drush</code> & <strong>more</strong>!</h3>']];
    yield 'duplicate headings' => ["## Notes\n\n### Notes\n\n### Notes\n", ['<h3 id="notes">Notes</h3>', '<h4 id="notes-1">Notes</h4>', '<h4 id="notes-2">Notes</h4>']];
    yield 'a heading named like a numbered duplicate' => ["## Setup\n\n### Setup-1\n\n### Setup\n", ['<h3 id="setup">Setup</h3>', '<h4 id="setup-1">Setup-1</h4>', '<h4 id="setup-2">Setup</h4>']];
    yield 'Markdown title' => ["# **My** `module`\n", ['<p><strong>My</strong> <code>module</code></p>', self::BANNER]];

    // Tables.
    yield 'table' => ["## A\n\n| Name | Value |\n|:---|---:|\n| `a\\|b` | [Docs](docs/README.md) |\n| x | y |\n", ['<h3 id="a">A</h3>', "<table>\n  <thead>\n  <tr><th>Name</th><th>Value</th></tr>\n  </thead>\n  <tbody>\n  <tr><td><code>a|b</code></td><td><a href=\"" . self::REPOSITORY . "/blob/HEAD/docs/README.md\">Docs</a></td></tr>\n  <tr><td>x</td><td>y</td></tr>\n  </tbody>\n</table>"]];
    yield 'table without rows' => ["## A\n\n| Name |\n| --- |\n", ['<h3 id="a">A</h3>', "<table>\n  <thead>\n  <tr><th>Name</th></tr>\n  </thead>\n</table>"]];
    yield 'table without outer pipes' => ["## A\n\nName | Value\n--- | ---\nKey | Text\n\nAfter.\n", ['<h3 id="a">A</h3>', "<table>\n  <thead>\n  <tr><th>Name</th><th>Value</th></tr>\n  </thead>\n  <tbody>\n  <tr><td>Key</td><td>Text</td></tr>\n  </tbody>\n</table>", '<p>After.</p>']];
    yield 'separator with a different number of cells' => ["## A\n\nName | Value\n| --- |\n", ['<h3 id="a">A</h3>', '<p>Name | Value | --- |</p>']];
    yield 'pipe line without a separator' => ["## A\n\n| not a table |\n", ['<h3 id="a">A</h3>', '<p>| not a table |</p>']];

    // Lists.
    yield 'bullet list' => ["## A\n\n* One\n+ Two\n- Three\n", ['<h3 id="a">A</h3>', "<ul>\n  <li>One</li>\n  <li>Two</li>\n  <li>Three</li>\n</ul>"]];
    yield 'numbered list' => ["## A\n\n3. Three\n4) Four\n", ['<h3 id="a">A</h3>', "<ol start=\"3\">\n  <li>Three</li>\n  <li>Four</li>\n</ol>"]];
    yield 'numbered list from 1' => ["## A\n\n1. One\n1. Two\n", ['<h3 id="a">A</h3>', "<ol>\n  <li>One</li>\n  <li>Two</li>\n</ol>"]];
    yield 'nested list' => ["## A\n\n- One\n  - One A\n  - One B\n- Two\n", ['<h3 id="a">A</h3>', "<ul>\n  <li>One\n\n<ul>\n  <li>One A</li>\n  <li>One B</li>\n</ul></li>\n  <li>Two</li>\n</ul>"]];
    yield 'nested list indented with a tab' => ["## A\n\n- One\n\t- One A\n- Two\n", ['<h3 id="a">A</h3>', "<ul>\n  <li>One\n\n<ul>\n  <li>One A</li>\n</ul></li>\n  <li>Two</li>\n</ul>"]];
    yield 'loose list' => ["## A\n\n- One\n\n- Two\n\n  More about two.\n\nAfter.\n", ['<h3 id="a">A</h3>', "<ul>\n  <li>One</li>\n  <li>Two\n\n<p>More about two.</p></li>\n</ul>", '<p>After.</p>']];
    yield 'paragraph indented short of the item text' => ["## A\n\n- Item\n\n Outside.\n", ['<h3 id="a">A</h3>', "<ul>\n  <li>Item</li>\n</ul>", '<p>Outside.</p>']];
    yield 'sibling item indented by 1 space' => ["## A\n\n- One\n - Two\n", ['<h3 id="a">A</h3>', "<ul>\n  <li>One</li>\n  <li>Two</li>\n</ul>"]];
    yield 'items with markers of different widths' => ["## A\n\n9. Nine\n10. Ten\n\n    More about ten.\n", ['<h3 id="a">A</h3>', "<ol start=\"9\">\n  <li>Nine</li>\n  <li>Ten\n\n<p>More about ten.</p></li>\n</ol>"]];
    yield 'lazy continuation' => ["## A\n\n- One\ncontinued\n- Two\n", ['<h3 id="a">A</h3>', "<ul>\n  <li>One continued</li>\n  <li>Two</li>\n</ul>"]];
    yield 'list then another kind of list' => ["## A\n\n- One\n1. Two\n\n- Three\n\n1. Four\n", ['<h3 id="a">A</h3>', "<ul>\n  <li>One</li>\n</ul>", "<ol>\n  <li>Two</li>\n</ol>", "<ul>\n  <li>Three</li>\n</ul>", "<ol>\n  <li>Four</li>\n</ol>"]];
    yield 'list ended by a block' => ["## A\n\n- One\n### Next\n", ['<h3 id="a">A</h3>', "<ul>\n  <li>One</li>\n</ul>", '<h4 id="next">Next</h4>']];
    yield 'list with code' => ["## A\n\n- Run:\n\n  ```bash\n  ahoy build\n  ```\n", ['<h3 id="a">A</h3>', "<ul>\n  <li>Run:\n\n<pre><code>ahoy build\n</code></pre></li>\n</ul>"]];
    yield 'empty item' => ["## A\n\n-\n- Two\n", ['<h3 id="a">A</h3>', "<ul>\n  <li></li>\n  <li>Two</li>\n</ul>"]];
    yield 'rule of dashes with spaces' => ["## A\n\n- - -\n\nText.\n", ['<h3 id="a">A</h3>', '<p>Text.</p>']];
    yield 'rule of dashes with spaces after a list' => ["## A\n\n- One\n- - -\nText.\n", ['<h3 id="a">A</h3>', "<ul>\n  <li>One</li>\n</ul>", '<p>Text.</p>']];

    // Quotes.
    yield 'quote' => ["## A\n\n> Line 1\nline 2\n>\n> Line 3\n", ['<h3 id="a">A</h3>', "<blockquote>\n<p>Line 1 line 2</p>\n\n<p>Line 3</p>\n</blockquote>"]];
    yield 'quote ended by a block' => ["## A\n\n> Quote\n- Item\n", ['<h3 id="a">A</h3>', "<blockquote>\n<p>Quote</p>\n</blockquote>", "<ul>\n  <li>Item</li>\n</ul>"]];
    yield 'GitHub alert' => ["## A\n\n> [!WARNING]\n> Back up first.\n", ['<h3 id="a">A</h3>', "<blockquote>\n<p><strong>Warning</strong></p>\n\n<p>Back up first.</p>\n</blockquote>"]];

    // Inline Markdown.
    yield 'links' => ["## A\n\n[Rel](docs/a.md), [Dot](./b.md), [Root](/c.md), [Abs](https://example.com/a_b_c), [Anchor](#usage), [Mail](mailto:a@example.com), [Title](https://example.com \"Title\") and <https://example.com/x_y_z>.\n", ['<h3 id="a">A</h3>', '<p><a href="' . self::REPOSITORY . '/blob/HEAD/docs/a.md">Rel</a>, <a href="' . self::REPOSITORY . '/blob/HEAD/b.md">Dot</a>, <a href="' . self::REPOSITORY . '/blob/HEAD/c.md">Root</a>, <a href="https://example.com/a_b_c">Abs</a>, <a href="#usage">Anchor</a>, <a href="mailto:a@example.com">Mail</a>, <a href="https://example.com">Title</a> and <a href="https://example.com/x_y_z">https://example.com/x_y_z</a>.</p>']];
    yield 'emphasis' => ["## A\n\n**Bold**, __bold__, *em*, _em_, snake_case_name, 2 * 3 * 4 and \\*literal\\*.\n", ['<h3 id="a">A</h3>', '<p><strong>Bold</strong>, <strong>bold</strong>, <em>em</em>, <em>em</em>, snake_case_name, 2 * 3 * 4 and &#42;literal&#42;.</p>']];
    yield 'code spans' => ["## A\n\n`a_b_c`, `` x`y ``, `*not em*` and ` padded `.\n", ['<h3 id="a">A</h3>', '<p><code>a_b_c</code>, <code>x`y</code>, <code>*not em*</code> and <code>padded</code>.</p>']];
    yield 'raw HTML' => ["## A\n\n<p align=\"center\">Centered</p>\n\nText <span class=\"x\" style='y' width=10>here</span>.\n", ['<h3 id="a">A</h3>', '<p>Centered</p>', '<p>Text <span>here</span>.</p>']];

    // Collapsible blocks.
    yield 'details with a plain summary' => ["## A\n\n<details>\n<summary>More about `x`</summary>\n\nText.\n</details>\n", ['<h3 id="a">A</h3>', '<h4>More about <code>x</code></h4>', '<p>Text.</p>']];
    yield 'details without a summary' => ["## A\n\n<details>\nText.\n</details>\n", ['<h3 id="a">A</h3>', '<p>Text.</p>']];
    yield 'details on 1 line' => ["## A\n\n<details><summary>🎯 <strong>Goal</strong></summary>Text.</details>\n", ['<h3 id="a">A</h3>', '<h4>Goal</h4>', '<p>Text.</p>']];
    yield 'nested details' => ["## A\n\n<details>\n<summary>Outer</summary>\n\n<details>\n<summary>Inner</summary>\n\nDeep.\n</details>\n\nAfter.\n</details>\n\nOut.\n", ['<h3 id="a">A</h3>', '<h4>Outer</h4>', '<h4>Inner</h4>', '<p>Deep.</p>', '<p>After.</p>', '<p>Out.</p>']];
    yield 'details tags inside a fence' => ["## A\n\n<details>\n<summary>Example</summary>\n\n```html\n<details>\n</details>\n```\n\nAfter.\n</details>\n\nOut.\n", ['<h3 id="a">A</h3>', '<h4>Example</h4>', "<pre><code><details>\n</details>\n</code></pre>", '<p>After.</p>', '<p>Out.</p>']];
    yield 'unclosed details' => ["## A\n\n<details>\n<summary>Open</summary>\n\nText.\n", ['<h3 id="a">A</h3>', '<h4>Open</h4>', '<p>Text.</p>']];
    yield 'methods section with examples in code' => ["## Available methods\n\n```html\n<table></table>\n[Source](src/A.php)\n```\n\n| Helper |\n| --- |\n| [A](#a) |\n\n### A\n\n[Source](src/A.php)\n\n> Does A.\n>\n> More.\n", ['<h3 id="available-methods">Available methods</h3>', "<pre><code><table></table>\n[Source](src/A.php)\n</code></pre>\n\n<table>\n  <thead>\n  <tr><th>Helper</th></tr>\n  </thead>\n  <tbody>\n  <tr><td><a href=\"#a\">A</a></td></tr>\n  </tbody>\n</table>\n\n<hr/>\n\n<h4 id=\"a\">A</h4>\n\n<blockquote>\n<p>Does A.</p>\n\n<p>More.</p>\n</blockquote>"]];
    yield 'method without a description' => ["## A\n\n<details>\n<summary><br/><code>run(): void</code></summary>\n</details>\n", ['<h3 id="a">A</h3>', '<h5><code>run(): void</code></h5>']];
  }

  #[DataProvider('dataProviderTemplateSection')]
  public function testTemplateSection(string $heading, ?string $expected): void {
    $this->assertSame($expected, template_section($heading));
  }

  public static function dataProviderTemplateSection(): \Iterator {
    yield 'Features' => ['Features', 'features'];
    yield 'features with an emoji' => ['🚀 Features', 'features'];
    yield 'Post-installation' => ['Post-installation', 'post-installation'];
    yield 'Installation' => ['Installation', 'post-installation'];
    yield 'Install' => ['Install', 'post-installation'];
    yield 'Usage' => ['Usage', 'post-installation'];
    yield 'Configuration' => ['Configuration', 'post-installation'];
    yield 'Getting started' => ['Getting started', 'post-installation'];
    yield 'Additional requirements' => ['Additional Requirements', 'additional-requirements'];
    yield 'Requirements' => ['Requirements', 'additional-requirements'];
    yield 'Dependencies' => ['Dependencies', 'additional-requirements'];
    yield 'Recommended modules/libraries' => ['Recommended modules/libraries', 'recommended-libraries'];
    yield 'Recommended modules' => ['Recommended modules', 'recommended-libraries'];
    yield 'Recommended libraries' => ['Recommended libraries', 'recommended-libraries'];
    yield 'Recommended' => ['Recommended', 'recommended-libraries'];
    yield 'Similar projects' => ['Similar projects', 'similar-projects'];
    yield 'Similar modules' => ['Similar modules', 'similar-projects'];
    yield 'Alternatives' => ['Alternatives', 'similar-projects'];
    yield 'Supporting this module' => ['Supporting this Module', 'support'];
    yield 'Supporting this project' => ['Supporting this project', 'support'];
    yield 'Support' => ['Support', 'support'];
    yield 'Sponsors' => ['Sponsors', 'support'];
    yield 'Funding' => ['Funding', 'support'];
    yield 'Community documentation' => ['Community Documentation', 'community-documentation'];
    yield 'Documentation' => ['Documentation', 'community-documentation'];
    yield 'Links' => ['Links', 'community-documentation'];
    yield 'Demo' => ['Demo', 'community-documentation'];
    yield 'Resources' => ['Resources', 'community-documentation'];
    yield 'heading with markup' => ['`Usage`', 'post-installation'];
    yield 'unmatched' => ['FAQ', NULL];
    yield 'partial match' => ['Features and limits', NULL];
  }

  #[DataProvider('dataProviderConvertTitle')]
  public function testConvertTitle(string $markdown, string $expected): void {
    $this->assertSame($expected, derive_title($markdown));
  }

  public static function dataProviderConvertTitle(): \Iterator {
    yield 'HTML heading' => ["<h1 align=\"center\">\n  My <em>module</em>\n</h1>\n", 'My module'];
    yield 'Markdown heading' => ["# My module #\n\n## Usage\n", 'My module'];
    yield 'heading in a fence' => ["```bash\n# A comment\n```\n\n# Title\n", 'Title'];
    yield 'no heading' => ["## Usage\n", ''];
  }

  public function testConvertWithoutTitle(): void {
    $this->assertStringNotContainsString('<h1>', (new Converter())->convert("## Usage\n", self::REPOSITORY));
  }

  #[DataProvider('dataProviderDeriveRepository')]
  public function testDeriveRepository(string $markdown, string $expected): void {
    $this->assertSame($expected, derive_repository($markdown));
  }

  public static function dataProviderDeriveRepository(): \Iterator {
    yield 'first GitHub link on a tie' => ['[![Issues](https://img.shields.io/github/issues/a/b.svg)](https://github.com/a/b/issues) https://github.com/c/d', 'https://github.com/a/b'];
    yield 'GitHub repository linked most often' => ['Built on https://github.com/c/d. [Issues](https://github.com/a/b/issues) [Pulls](https://github.com/a/b/pulls) [CI](https://github.com/a/b/actions)', 'https://github.com/a/b'];
    yield 'clone URL' => ['git clone https://github.com/a/b.git', 'https://github.com/a/b'];
    yield 'Eddy footer only' => ['_This repository was created using the [Eddy](https://github.com/drevops/eddy) project template_', 'https://github.com/OWNER/REPO'];
    yield 'Eddy footer before the repository' => ["_This repository was created using the [Eddy](https://github.com/drevops/eddy) project template_\nhttps://github.com/a/b", 'https://github.com/a/b'];
    yield 'no GitHub link' => ['See https://www.drupal.org/project/b.', 'https://github.com/OWNER/REPO'];
  }

  #[DataProvider('dataProviderNormalizeRepository')]
  public function testNormalizeRepository(string $url, string $expected): void {
    $this->assertSame($expected, normalize_repository($url));
  }

  public static function dataProviderNormalizeRepository(): \Iterator {
    yield 'repository' => ['https://github.com/a/b', 'https://github.com/a/b'];
    yield 'trailing slash' => ['https://github.com/a/b/', 'https://github.com/a/b'];
    yield 'clone URL' => ['https://github.com/a/b.git', 'https://github.com/a/b'];
    yield 'dots in the name' => ['https://github.com/a/b.c', 'https://github.com/a/b.c'];
  }

  #[DataProvider('dataProviderNormalizeRepositoryFails')]
  public function testNormalizeRepositoryFails(string $url): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage($url . ' is not a GitHub repository URL, such as https://github.com/OWNER/REPO.');

    normalize_repository($url);
  }

  public static function dataProviderNormalizeRepositoryFails(): \Iterator {
    yield 'owner only' => ['https://github.com/a'];
    yield 'other host' => ['https://gitlab.com/a/b'];
    yield 'subpage' => ['https://github.com/a/b/issues'];
    yield 'no scheme' => ['github.com/a/b'];
  }

  public function testConvertUsesRepositoryOverride(): void {
    $html = (new Converter())->convert("[x](https://github.com/a/b)\n\n## A\n\n[Docs](docs.md)\n", 'https://github.com/c/d.git');

    $this->assertStringContainsString('<p><strong>Development of this project takes place on <a href="https://github.com/c/d">GitHub</a>.</strong>', $html);
    $this->assertStringContainsString('<a href="https://github.com/c/d/blob/HEAD/docs.md">Docs</a>', $html);
  }

  #[DataProvider('dataProviderProblems')]
  public function testProblems(string $html, array $expected): void {
    $this->assertSame($expected, problems($html));
  }

  public static function dataProviderProblems(): \Iterator {
    yield 'none' => ['<h2 id="a">A</h2><p><a href="#a">A</a></p>', []];
    yield 'markup in code' => ['<p><code><details> class="x" ](a) **</code></p><pre><code><img src="x"></code></pre>', []];
    yield 'class' => ['<p class="x">A</p>', ['The page holds a CSS class, which Drupal.org strips.']];
    yield 'details' => ['<summary>A</summary>', ['The page holds <details> or <summary>, which Drupal.org drops.']];
    yield 'image' => ['<img src="x">', ['The page holds an image or a <div>.']];
    yield 'document' => ['<html><body>A</body></html>', ['The page holds document markup; it must be a fragment.']];
    yield 'Markdown' => ['<p>[a](b) and **c</p>', ['The page holds Markdown that did not convert.']];
    yield 'placeholder' => ['<p><a href="https://github.com/OWNER/REPO/issues">Issues</a></p>', ['The README names no GitHub repository.']];
    yield 'placeholder intro' => ['<p>Few lines describing your project.</p>', [self::PLACEHOLDER_PROBLEM]];
    yield 'placeholder feature' => ["<ul>\n  <li>Your second feature as a list item</li>\n</ul>", [self::PLACEHOLDER_PROBLEM]];
    yield 'placeholder with the extension name' => ['<p>Describe how Force Crystal differs from projects with similar functionality.</p>', [self::PLACEHOLDER_PROBLEM]];
    yield 'sentence that starts like a placeholder' => ['<p>Describe how to configure the cache.</p><p>List what you need.</p>', []];
    yield 'escaped Markdown markers' => ['<p>&#42;&#42;bold&#42;&#42;</p>', []];
    yield 'anchor matched only by an id in code' => ['<pre><code><h2 id="setup"></code></pre><a href="#setup">Setup</a>', ['The link to #setup points at no heading.']];
    yield 'broken anchors' => ['<h2 id="a">A</h2><a href="#b">B</a><a href="#b">B</a><a href="#c">C</a>', ['The link to #b points at no heading.', 'The link to #c points at no heading.']];
  }

  public function testMainConverts(): void {
    $output = self::$tmp . '/new/dir/project-page.html';

    $stdout = $this->capture(fn() => $this->assertSame(0, main(['convert', self::fixture('methods/README.md'), $output])));

    $this->assertSame(File::read(self::fixture('methods/project-page.html')), File::read($output));
    $this->assertSame(sprintf('Wrote %s (%d bytes).', $output, strlen(File::read($output))) . "\n", $stdout);
  }

  public function testMainConvertsWithRepository(): void {
    $input = self::$tmp . '/README.md';
    File::dump($input, "## A\n\nText.\n");

    $this->capture(fn() => $this->assertSame(0, main(['convert', $input, self::$tmp . '/page.html', 'https://github.com/a/b'])));

    $this->assertStringContainsString(banner('https://github.com/a/b'), File::read(self::$tmp . '/page.html'));
  }

  public function testMainReportsProblems(): void {
    $input = self::$tmp . '/README.md';
    File::dump($input, "## A\n\n[Missing](#nowhere).\n");

    $stdout = $this->capture(fn() => $this->assertSame(1, main(['convert', $input, self::$tmp . '/page.html'])));

    $this->assertFileExists(self::$tmp . '/page.html');
    $this->assertStringContainsString("Warning: The README names no GitHub repository.\nWarning: The link to #nowhere points at no heading.\nFix the README, or pass the repository URL, and run the converter again.\n", $stdout);
  }

  #[Group('posix')]
  public function testMainFailsOnUnreadableInput(): void {
    $input = self::$tmp . '/README.md';
    $output = self::$tmp . '/page.html';
    File::dump($input, "## A\n");
    File::dump($output, 'Previous page.');
    chmod($input, 0000);

    try {
      $stdout = $this->capture(fn() => $this->assertSame(1, main(['convert', $input, $output, 'https://github.com/a/b'])));
    }
    finally {
      chmod($input, 0644);
    }

    $this->assertSame('Error: Could not read ' . $input . ".\n", $stdout);
    $this->assertSame('Previous page.', File::read($output), 'The previous page stays when the README cannot be read.');
  }

  #[DataProvider('dataProviderMainHelp')]
  public function testMainHelp(string $option): void {
    $stdout = $this->capture(fn() => $this->assertSame(0, main(['convert', $option])));

    $this->assertStringStartsWith('Convert a README.md into the HTML body of a Drupal.org project page.', $stdout);
  }

  public static function dataProviderMainHelp(): \Iterator {
    yield 'help' => ['help'];
    yield '--help' => ['--help'];
    yield '-h' => ['-h'];
    yield '-?' => ['-?'];
  }

  #[DataProvider('dataProviderMainFails')]
  public function testMainFails(array $args, string $expected): void {
    File::dump(self::$tmp . '/README.md', "## A\n");
    File::dump(self::$tmp . '/file', '');
    File::mkdir(self::$tmp . '/directory');

    $args = array_map(fn(string $arg): string => str_replace('{tmp}', self::$tmp, $arg), $args);

    $stdout = $this->capture(fn() => $this->assertSame(1, main(['convert', ...$args])));

    $this->assertSame('Error: ' . str_replace('{tmp}', self::$tmp, $expected) . "\n", $stdout);
  }

  public static function dataProviderMainFails(): \Iterator {
    $usage = 'Pass the README, the output file and, optionally, the GitHub repository URL. Run with --help for details.';

    yield 'no arguments' => [[], $usage];
    yield 'input only' => [['{tmp}/README.md'], $usage];
    yield 'too many arguments' => [['{tmp}/README.md', '{tmp}/page.html', 'https://github.com/a/b', 'extra'], $usage];
    yield 'missing input' => [['{tmp}/missing.md', '{tmp}/page.html'], '{tmp}/missing.md does not exist.'];
    yield 'invalid repository' => [['{tmp}/README.md', '{tmp}/page.html', 'https://example.com/a/b'], 'https://example.com/a/b is not a GitHub repository URL, such as https://github.com/OWNER/REPO.'];
    yield 'output directory under a file' => [['{tmp}/README.md', '{tmp}/file/page.html'], 'Could not create the directory {tmp}/file.'];
    yield 'output is a directory' => [['{tmp}/README.md', '{tmp}/directory'], 'Could not write {tmp}/directory.'];
  }

  protected static function fixture(string $name): string {
    return self::fixturesDir() . '/convert-drupal-project-page/' . $name;
  }

}
