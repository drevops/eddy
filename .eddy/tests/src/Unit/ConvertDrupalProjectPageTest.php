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

/**
 * Tests for the 'convert-drupal-project-page' skill's converter.
 */
#[Group('p0')]
final class ConvertDrupalProjectPageTest extends UnitTestCase {

  protected const string REPOSITORY = 'https://github.com/owner/repo';

  protected function setUp(): void {
    parent::setUp();

    require_once self::rootDir() . '/.eddy/skills/convert-drupal-project-page/scripts/convert-drupal-project-page.php';
  }

  /**
   * The README of a generated project, which 'update-snapshots' keeps current.
   */
  public function testConvertGeneratedReadme(): void {
    $markdown = File::read(self::fixturesDir() . '/install/_baseline/README.md');

    $html = (new Converter())->convert($markdown);

    $this->assertSame(File::read(self::fixture('baseline/project-page.html')), $html);
    $this->assertSame([], problems($html));
  }

  /**
   * A README with <details> features, a methods table and an END marker.
   */
  public function testConvertMethodsReadme(): void {
    $html = (new Converter())->convert(File::read(self::fixture('methods/README.md')));

    $this->assertSame(File::read(self::fixture('methods/project-page.html')), $html);
    $this->assertSame([], problems($html));
  }

  #[DataProvider('dataProviderConvert')]
  public function testConvert(string $markdown, array $expected): void {
    $this->assertSame(implode("\n\n", [banner(self::REPOSITORY), ...$expected]) . "\n", (new Converter())->convert($markdown, self::REPOSITORY));
  }

  public static function dataProviderConvert(): \Iterator {
    yield 'empty' => ['', []];
    yield 'no sections' => ["Only an introduction.\n", []];
    yield 'preamble left out' => ["![Badge](https://img.shields.io/x.svg)\n\nIntro.\n\n## Usage\n\nRun it.\n", ['<h2 id="usage">Usage</h2>', '<p>Run it.</p>']];
    yield 'section without a body' => ["## Empty\n\n## Next\n\nText.\n", ['<h2 id="empty">Empty</h2>', '<h2 id="next">Next</h2>', '<p>Text.</p>']];
    yield 'windows line endings' => ["## Usage\r\n\r\nLine 1\r\nline 2.\r\n", ['<h2 id="usage">Usage</h2>', '<p>Line 1 line 2.</p>']];

    // Where the user-facing part ends.
    yield 'END marker' => ["## Usage\n\nRun it.\n\n[//]: # (END)\n\n## Maintenance\n\nMore.\n", ['<h2 id="usage">Usage</h2>', '<p>Run it.</p>']];
    yield 'Contributing' => ["## Usage\n\nRun it.\n\n## Contributing\n\nSee CONTRIBUTING.md.\n\n## After\n\nMore.\n", ['<h2 id="usage">Usage</h2>', '<p>Run it.</p>']];
    yield 'Security' => ["## Usage\n\nRun it.\n\n## Security\n\nReport it.\n", ['<h2 id="usage">Usage</h2>', '<p>Run it.</p>']];
    yield 'Contributing with an emoji' => ["## Usage\n\nRun it.\n\n## 🤝 Contributing\n\nMore.\n", ['<h2 id="usage">Usage</h2>', '<p>Run it.</p>']];
    yield 'a heading that only starts with Contributing' => ["## Contributing guide for users\n\nText.\n", ['<h2 id="contributing-guide-for-users">Contributing guide for users</h2>', '<p>Text.</p>']];
    yield 'a section heading inside a fence' => ["## Usage\n\n```bash\n## Contributing\necho 1\n```\n", ['<h2 id="usage">Usage</h2>', "<pre><code>## Contributing\necho 1\n</code></pre>"]];
    yield 'an END marker inside a fence' => ["## Usage\n\n```\n[//]: # (END)\n```\n", ['<h2 id="usage">Usage</h2>', "<pre><code>[//]: # (END)\n</code></pre>"]];

    // Code is emitted verbatim.
    yield 'fence' => ["## Code\n\n```php\n\$a->b('<p>' . \$c && \$d);\n```\n", ['<h2 id="code">Code</h2>', "<pre><code>\$a->b('<p>' . \$c && \$d);\n</code></pre>"]];
    yield 'tilde fence' => ["## Code\n\n~~~\na ~~ b\n~~~\n", ['<h2 id="code">Code</h2>', "<pre><code>a ~~ b\n</code></pre>"]];
    yield 'longer closing fence' => ["## Code\n\n```\n```js\n````\n", ['<h2 id="code">Code</h2>', "<pre><code>```js\n</code></pre>"]];
    yield 'unclosed fence' => ["## Code\n\n```\nrest\n", ['<h2 id="code">Code</h2>', "<pre><code>rest\n</code></pre>"]];
    yield 'empty fence' => ["## Code\n\n```\n```\n", ['<h2 id="code">Code</h2>', "<pre><code>\n</code></pre>"]];
    yield 'indented fence' => ["## Code\n\n  ```\n    nested\n  top\n  ```\n", ['<h2 id="code">Code</h2>', "<pre><code>  nested\ntop\n</code></pre>"]];
    yield 'dashes kept in code' => ["## Code\n\nA — b – c `x — y`\n\n```\np — q\n```\n", ['<h2 id="code">Code</h2>', '<p>A - b - c <code>x — y</code></p>', "<pre><code>p — q\n</code></pre>"]];
    yield 'attributes kept in code' => ["## Code\n\n```html\n<div class=\"x\">y</div>\n```\n", ['<h2 id="code">Code</h2>', "<pre><code><div class=\"x\">y</div>\n</code></pre>"]];

    // GitHub-only lines.
    yield 'horizontal rules' => ["## A\n\nOne.\n\n---\n\n***\n\n_ _ _\n\nTwo.\n", ['<h2 id="a">A</h2>', '<p>One.</p>', '<p>Two.</p>']];
    yield 'div wrappers' => ["## A\n\n<div align=\"center\">\n\nText.\n\n</div>\n", ['<h2 id="a">A</h2>', '<p>Text.</p>']];
    yield 'Markdown comment' => ["## A\n\n[//]: # (Note to self)\nText.\n", ['<h2 id="a">A</h2>', '<p>Text.</p>']];
    yield 'HTML comment' => ["## A\n\n<!-- line 1\nline 2 -->\nText.\n", ['<h2 id="a">A</h2>', '<p>Text.</p>']];
    yield 'unclosed HTML comment' => ["## A\n\nText.\n\n<!-- open\n", ['<h2 id="a">A</h2>', '<p>Text.</p>']];
    yield 'Eddy footer' => ["## A\n\nText.\n\n---\n_This repository was created using the [Eddy](https://github.com/drevops/eddy) project template_\n", ['<h2 id="a">A</h2>', '<p>Text.</p>']];
    yield 'images' => ["## A\n\n![Logo](logo.png)\n[![Badge](b.svg)](https://ci.example.com)\n<img src=\"x.png\">\n\nText ![icon](i.png) here.\n", ['<h2 id="a">A</h2>', '<p>Text  here.</p>']];

    // Headings.
    yield 'heading levels' => ["# Title\n\n## A\n\n# One\n\n### Three ###\n\n#### Four\n\n###### Six\n", ['<h1>Title</h1>', '<h2 id="a">A</h2>', '<h3 id="one">One</h3>', '<h3 id="three">Three</h3>', '<h4 id="four">Four</h4>', '<h6 id="six">Six</h6>']];
    yield 'heading emoji' => ["## 🚀 Launch it\n\n### :wrench: Tools\n\n### 🚀\n", ['<h2 id="-launch-it">Launch it</h2>', '<h3 id="-tools">Tools</h3>', '<h3 id="">🚀</h3>']];
    yield 'heading markup' => ["## Use `drush` & **more**!\n", ['<h2 id="use-drush--more">Use <code>drush</code> & <strong>more</strong>!</h2>']];
    yield 'duplicate headings' => ["## Notes\n\n### Notes\n\n### Notes\n", ['<h2 id="notes">Notes</h2>', '<h3 id="notes-1">Notes</h3>', '<h3 id="notes-2">Notes</h3>']];

    // Tables.
    yield 'table' => ["## A\n\n| Name | Value |\n|:---|---:|\n| `a\\|b` | [Docs](docs/README.md) |\n| x | y |\n", ['<h2 id="a">A</h2>', "<table>\n  <thead>\n  <tr><th>Name</th><th>Value</th></tr>\n  </thead>\n  <tbody>\n  <tr><td><code>a|b</code></td><td><a href=\"" . self::REPOSITORY . "/blob/HEAD/docs/README.md\">Docs</a></td></tr>\n  <tr><td>x</td><td>y</td></tr>\n  </tbody>\n</table>"]];
    yield 'table without rows' => ["## A\n\n| Name |\n| --- |\n", ['<h2 id="a">A</h2>', "<table>\n  <thead>\n  <tr><th>Name</th></tr>\n  </thead>\n</table>"]];
    yield 'pipe line without a separator' => ["## A\n\n| not a table |\n", ['<h2 id="a">A</h2>', '<p>| not a table |</p>']];

    // Lists.
    yield 'bullet list' => ["## A\n\n* One\n+ Two\n- Three\n", ['<h2 id="a">A</h2>', "<ul>\n  <li>One</li>\n  <li>Two</li>\n  <li>Three</li>\n</ul>"]];
    yield 'numbered list' => ["## A\n\n3. Three\n4) Four\n", ['<h2 id="a">A</h2>', "<ol start=\"3\">\n  <li>Three</li>\n  <li>Four</li>\n</ol>"]];
    yield 'numbered list from 1' => ["## A\n\n1. One\n1. Two\n", ['<h2 id="a">A</h2>', "<ol>\n  <li>One</li>\n  <li>Two</li>\n</ol>"]];
    yield 'nested list' => ["## A\n\n- One\n  - One A\n  - One B\n- Two\n", ['<h2 id="a">A</h2>', "<ul>\n  <li>One\n\n<ul>\n  <li>One A</li>\n  <li>One B</li>\n</ul></li>\n  <li>Two</li>\n</ul>"]];
    yield 'nested list indented with a tab' => ["## A\n\n- One\n\t- One A\n- Two\n", ['<h2 id="a">A</h2>', "<ul>\n  <li>One\n\n<ul>\n  <li>One A</li>\n</ul></li>\n  <li>Two</li>\n</ul>"]];
    yield 'loose list' => ["## A\n\n- One\n\n- Two\n\n  More about two.\n\nAfter.\n", ['<h2 id="a">A</h2>', "<ul>\n  <li>One</li>\n  <li>Two\n\n<p>More about two.</p></li>\n</ul>", '<p>After.</p>']];
    yield 'lazy continuation' => ["## A\n\n- One\ncontinued\n- Two\n", ['<h2 id="a">A</h2>', "<ul>\n  <li>One continued</li>\n  <li>Two</li>\n</ul>"]];
    yield 'list then another kind of list' => ["## A\n\n- One\n1. Two\n\n- Three\n\n1. Four\n", ['<h2 id="a">A</h2>', "<ul>\n  <li>One</li>\n</ul>", "<ol>\n  <li>Two</li>\n</ol>", "<ul>\n  <li>Three</li>\n</ul>", "<ol>\n  <li>Four</li>\n</ol>"]];
    yield 'list ended by a block' => ["## A\n\n- One\n### Next\n", ['<h2 id="a">A</h2>', "<ul>\n  <li>One</li>\n</ul>", '<h3 id="next">Next</h3>']];
    yield 'list with code' => ["## A\n\n- Run:\n\n  ```bash\n  ahoy build\n  ```\n", ['<h2 id="a">A</h2>', "<ul>\n  <li>Run:\n\n<pre><code>ahoy build\n</code></pre></li>\n</ul>"]];
    yield 'empty item' => ["## A\n\n-\n- Two\n", ['<h2 id="a">A</h2>', "<ul>\n  <li></li>\n  <li>Two</li>\n</ul>"]];
    yield 'rule of dashes with spaces' => ["## A\n\n- - -\n\nText.\n", ['<h2 id="a">A</h2>', '<p>Text.</p>']];
    yield 'rule of dashes with spaces after a list' => ["## A\n\n- One\n- - -\nText.\n", ['<h2 id="a">A</h2>', "<ul>\n  <li>One</li>\n</ul>", '<p>Text.</p>']];

    // Quotes.
    yield 'quote' => ["## A\n\n> Line 1\nline 2\n>\n> Line 3\n", ['<h2 id="a">A</h2>', "<blockquote>\n<p>Line 1 line 2</p>\n\n<p>Line 3</p>\n</blockquote>"]];
    yield 'quote ended by a block' => ["## A\n\n> Quote\n- Item\n", ['<h2 id="a">A</h2>', "<blockquote>\n<p>Quote</p>\n</blockquote>", "<ul>\n  <li>Item</li>\n</ul>"]];
    yield 'GitHub alert' => ["## A\n\n> [!WARNING]\n> Back up first.\n", ['<h2 id="a">A</h2>', "<blockquote>\n<p><strong>Warning</strong></p>\n\n<p>Back up first.</p>\n</blockquote>"]];

    // Inline Markdown.
    yield 'links' => ["## A\n\n[Rel](docs/a.md), [Dot](./b.md), [Root](/c.md), [Abs](https://example.com/a_b_c), [Anchor](#usage), [Mail](mailto:a@example.com), [Title](https://example.com \"Title\") and <https://example.com/x_y_z>.\n", ['<h2 id="a">A</h2>', '<p><a href="' . self::REPOSITORY . '/blob/HEAD/docs/a.md">Rel</a>, <a href="' . self::REPOSITORY . '/blob/HEAD/b.md">Dot</a>, <a href="' . self::REPOSITORY . '/blob/HEAD/c.md">Root</a>, <a href="https://example.com/a_b_c">Abs</a>, <a href="#usage">Anchor</a>, <a href="mailto:a@example.com">Mail</a>, <a href="https://example.com">Title</a> and <a href="https://example.com/x_y_z">https://example.com/x_y_z</a>.</p>']];
    yield 'emphasis' => ["## A\n\n**Bold**, __bold__, *em*, _em_, snake_case_name, 2 * 3 * 4 and \\*literal\\*.\n", ['<h2 id="a">A</h2>', '<p><strong>Bold</strong>, <strong>bold</strong>, <em>em</em>, <em>em</em>, snake_case_name, 2 * 3 * 4 and *literal*.</p>']];
    yield 'code spans' => ["## A\n\n`a_b_c`, `` x`y ``, `*not em*` and ` padded `.\n", ['<h2 id="a">A</h2>', '<p><code>a_b_c</code>, <code>x`y</code>, <code>*not em*</code> and <code>padded</code>.</p>']];
    yield 'raw HTML' => ["## A\n\n<p align=\"center\">Centered</p>\n\nText <span class=\"x\" style='y' width=10>here</span>.\n", ['<h2 id="a">A</h2>', '<p>Centered</p>', '<p>Text <span>here</span>.</p>']];

    // Collapsible blocks.
    yield 'details with a plain summary' => ["## A\n\n<details>\n<summary>More about `x`</summary>\n\nText.\n</details>\n", ['<h2 id="a">A</h2>', '<h3>More about <code>x</code></h3>', '<p>Text.</p>']];
    yield 'details without a summary' => ["## A\n\n<details>\nText.\n</details>\n", ['<h2 id="a">A</h2>', '<p>Text.</p>']];
    yield 'details on 1 line' => ["## A\n\n<details><summary>🎯 <strong>Goal</strong></summary>Text.</details>\n", ['<h2 id="a">A</h2>', '<h3>Goal</h3>', '<p>Text.</p>']];
    yield 'nested details' => ["## A\n\n<details>\n<summary>Outer</summary>\n\n<details>\n<summary>Inner</summary>\n\nDeep.\n</details>\n\nAfter.\n</details>\n\nOut.\n", ['<h2 id="a">A</h2>', '<h3>Outer</h3>', '<h3>Inner</h3>', '<p>Deep.</p>', '<p>After.</p>', '<p>Out.</p>']];
    yield 'unclosed details' => ["## A\n\n<details>\n<summary>Open</summary>\n\nText.\n", ['<h2 id="a">A</h2>', '<h3>Open</h3>', '<p>Text.</p>']];
    yield 'method without a description' => ["## A\n\n<details>\n<summary><br/><code>run(): void</code></summary>\n</details>\n", ['<h2 id="a">A</h2>', '<h4><code>run(): void</code></h4>']];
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
    yield 'first GitHub link' => ['[![Issues](https://img.shields.io/github/issues/a/b.svg)](https://github.com/a/b/issues) https://github.com/c/d', 'https://github.com/a/b'];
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

    $this->assertStringStartsWith('<p><strong>Development of this project takes place on <a href="https://github.com/c/d">GitHub</a>.</strong>', $html);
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
