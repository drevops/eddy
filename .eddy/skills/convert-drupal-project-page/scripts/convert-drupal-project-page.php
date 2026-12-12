#!/usr/bin/env php
<?php

/**
 * @file
 * Convert a README.md into the HTML body of a Drupal.org project page.
 *
 * A project page body is a class-free HTML fragment, not Markdown and not a
 * full document. The Drupal.org input filter strips CSS classes and drops
 * <details> and <summary>, so a README pasted as-is renders broken.
 *
 * The converter keeps the user-facing sections of the README, flattens every
 * <details>, drops what only makes sense on GitHub and emits code verbatim.
 * It derives the GitHub repository URL and the title from the README.
 *
 * Usage:
 * @code
 * php convert-drupal-project-page.php <input.md> <output.html> [repo_url]
 * @endcode
 */

declare(strict_types=1);

namespace DrevOps\Eddy\ProjectPage;

/**
 * The marker after which nothing in the README is user-facing.
 */
const END_MARKER = '[//]: # (END)';

/**
 * The repository URL used when the README names no GitHub repository.
 */
const REPOSITORY_PLACEHOLDER = 'https://github.com/OWNER/REPO';

/**
 * The text of the footer that every Eddy README ends with.
 */
const ATTRIBUTION = 'created using the [Eddy](https://github.com/drevops/eddy) project template';

/**
 * The headings of the sections that end the user-facing part of the README.
 *
 * They link to files in the repository, which Drupal.org does not have.
 */
const STOP_HEADINGS = ['contributing', 'security'];

/**
 * The heading of the section that lists helpers and their methods.
 */
const METHODS_HEADING = 'available methods';

/**
 * The patterns of the placeholder sentences in the README that Eddy generates.
 *
 * The installer puts the extension name in some of them, so the name is
 * matched as any text.
 */
const README_PLACEHOLDERS = [
  'Few lines describing your project\.',
  'Your (?:first|second|third) feature as a list item',
  'Describe what to do after installing [^<]*, such as the configuration page to visit',
  'List what [^<]* needs beyond Drupal core',
  'List the modules and libraries that work well with ',
  'Describe how [^<]* differs from projects with similar functionality',
  'Link to where people can support the development of ',
  'Link to walkthroughs, external documentation or a demo site',
];

/**
 * The prefix of the ids of the sections of the Drupal.org page template.
 */
const TEMPLATE_ID_PREFIX = 'module-project--';

/**
 * The sections of the Drupal.org project page template, in its order.
 *
 * Each is keyed by its id without TEMPLATE_ID_PREFIX, with its heading and the
 * README headings that fill it, in the form normalize_heading() returns.
 */
const TEMPLATE_SECTIONS = [
  'features' => [
    'heading' => 'Features',
    'readme' => ['features'],
  ],
  'post-installation' => [
    'heading' => 'Post-Installation',
    'readme' => ['post installation', 'installation', 'install', 'usage', 'configuration', 'getting started'],
  ],
  'additional-requirements' => [
    'heading' => 'Additional Requirements',
    'readme' => ['additional requirements', 'requirements', 'dependencies'],
  ],
  'recommended-libraries' => [
    'heading' => 'Recommended modules/libraries',
    'readme' => ['recommended modules libraries', 'recommended modules', 'recommended libraries', 'recommended'],
  ],
  'similar-projects' => [
    'heading' => 'Similar projects',
    'readme' => ['similar projects', 'similar modules', 'alternatives'],
  ],
  'support' => [
    'heading' => 'Supporting this Module',
    'readme' => ['supporting this module', 'supporting this project', 'support', 'sponsors', 'funding'],
  ],
  'community-documentation' => [
    'heading' => 'Community Documentation',
    'readme' => ['community documentation', 'documentation', 'links', 'demo', 'resources'],
  ],
];

/**
 * The pattern of the code elements, whose content is emitted verbatim.
 */
const CODE_PATTERN = '~(<pre><code>.*?</code></pre>|<code>.*?</code>)~s';

/**
 * Convert the README passed as the first argument.
 *
 * @param array<int, string> $argv
 *   The command line arguments.
 *
 * @return int
 *   The exit code.
 */
function main(array $argv): int {
  $args = array_slice($argv, 1);

  if (array_intersect(['help', '--help', '-h', '-?'], $args) !== []) {
    echo help();

    return 0;
  }

  try {
    if (count($args) < 2 || count($args) > 3) {
      throw new \RuntimeException('Pass the README, the output file and, optionally, the GitHub repository URL. Run with --help for details.');
    }

    [$input, $output] = $args;

    if (!is_file($input)) {
      throw new \RuntimeException(sprintf('%s does not exist.', $input));
    }

    $markdown = @file_get_contents($input);

    if ($markdown === FALSE) {
      throw new \RuntimeException(sprintf('Could not read %s.', $input));
    }

    $html = (new Converter())->convert($markdown, $args[2] ?? '');

    $dir = dirname($output);

    if (!is_dir($dir) && !@mkdir($dir, 0777, TRUE)) {
      throw new \RuntimeException(sprintf('Could not create the directory %s.', $dir));
    }

    if (@file_put_contents($output, $html) === FALSE) {
      throw new \RuntimeException(sprintf('Could not write %s.', $output));
    }
  }
  catch (\RuntimeException $runtime_exception) {
    echo 'Error: ' . $runtime_exception->getMessage() . "\n";

    return 1;
  }

  echo sprintf('Wrote %s (%d bytes).', $output, strlen($html)) . "\n";

  $problems = problems($html);

  if ($problems === []) {
    return 0;
  }

  foreach ($problems as $problem) {
    echo 'Warning: ' . $problem . "\n";
  }

  echo 'Fix the README, or pass the repository URL, and run the converter again.' . "\n";

  return 1;
}

/**
 * Return the help text.
 */
function help(): string {
  return <<<'EOF'
Convert a README.md into the HTML body of a Drupal.org project page.

Usage:
  php convert-drupal-project-page.php <input.md> <output.html> [repo_url]

Arguments:
  input.md       The README to convert.
  output.html    The file to write the HTML fragment to.
  repo_url       The GitHub repository URL, such as
                 https://github.com/OWNER/REPO. Derived from the README when
                 omitted.

Options:
  --help         Show this help.

EOF;
}

/**
 * Convert README Markdown into a Drupal.org project page fragment.
 */
final class Converter {

  /**
   * The GitHub repository URL that relative links resolve against.
   */
  protected string $repository = REPOSITORY_PLACEHOLDER;

  /**
   * The heading anchors in use, each with the last suffix tried for it.
   *
   * @var array<string, int>
   */
  protected array $slugs = [];

  /**
   * The ids that replace the GitHub anchors of the README in in-page links.
   *
   * @var array<string, string>
   */
  protected array $anchors = [];

  /**
   * Convert README Markdown into the fragment.
   *
   * The fragment follows the Drupal.org project page template: the intro, the
   * GitHub banner, the template sections that the README fills, in the order
   * of the template, then the README sections that fill none.
   *
   * @param string $markdown
   *   The README source.
   * @param string $repository
   *   The GitHub repository URL, or an empty string to derive it.
   *
   * @return string
   *   The class-free HTML fragment.
   *
   * @throws \RuntimeException
   *   When the repository URL is not a GitHub repository URL.
   */
  public function convert(string $markdown, string $repository = ''): string {
    $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
    $this->repository = $repository === '' ? derive_repository($markdown) : normalize_repository($repository);
    $this->slugs = [];
    $this->anchors = [];

    $readme = sections($markdown);
    $blocks = $this->intro($readme['preamble'], derive_title($markdown));
    $blocks[] = banner($this->repository);

    $slots = array_fill_keys(array_keys(TEMPLATE_SECTIONS), []);
    $extra = [];

    foreach ($readme['sections'] as $section) {
      $key = template_section($section['heading']);

      if ($key === NULL) {
        $extra[] = $section;
      }
      else {
        $slots[$key][] = $section;
      }
    }

    foreach ($slots as $key => $group) {
      if ($group !== []) {
        array_push($blocks, ...$this->renderSlot($key, $group));
      }
    }

    foreach ($extra as $section) {
      $blocks[] = $this->heading(3, $section['heading']);
      $blocks[] = $this->renderSection($section);
    }

    $html = implode("\n\n", array_filter($blocks, static fn(string $block): bool => $block !== ''));

    return clean($this->remapAnchors($html)) . "\n";
  }

  /**
   * Point in-page links at the template ids that replaced GitHub anchors.
   *
   * @param string $html
   *   The HTML.
   *
   * @return string
   *   The HTML with the links outside code pointing at the template ids.
   */
  protected function remapAnchors(string $html): string {
    $links = [];

    foreach ($this->anchors as $slug => $id) {
      $links['href="#' . $slug . '"'] = 'href="#' . $id . '"';
    }

    return outside_code($html, static fn(string $part): string => strtr($part, $links));
  }

  /**
   * Build the intro: the prose before the first section, or else the title.
   *
   * Drupal.org shows the first 200 characters of the intro when people browse
   * projects, so the intro comes before anything else.
   *
   * @param string $preamble
   *   The Markdown before the first section.
   * @param string $title
   *   The title of the README.
   *
   * @return list<string>
   *   The paragraphs of the intro.
   */
  protected function intro(string $preamble, string $title): array {
    $paragraphs = array_values(array_filter($this->blockList($preamble), static fn(string $block): bool => str_starts_with($block, '<p>')));

    if ($paragraphs !== [] || $title === '') {
      return $paragraphs;
    }

    return ['<p>' . $this->inline($title) . '</p>'];
  }

  /**
   * Render a section of the template from the README sections that fill it.
   *
   * A section filled by several README sections keeps each README heading as
   * a subheading.
   *
   * @param string $key
   *   The key of the section in TEMPLATE_SECTIONS.
   * @param list<array{heading: string, body: string}> $group
   *   The README sections, in README order.
   *
   * @return list<string>
   *   The HTML blocks.
   */
  protected function renderSlot(string $key, array $group): array {
    $id = TEMPLATE_ID_PREFIX . $key;
    $blocks = [sprintf('<h3 id="%s">%s</h3>', $id, TEMPLATE_SECTIONS[$key]['heading'])];

    foreach ($group as $section) {
      if (count($group) > 1) {
        $blocks[] = $this->heading(4, $section['heading']);
      }
      else {
        // The README links to the section by its GitHub anchor.
        $this->anchors[$this->reserveSlug($section['heading'])] = $id;
      }

      $blocks[] = $this->renderSection($section);
    }

    return $blocks;
  }

  /**
   * Render the body of a README section.
   *
   * @param array{heading: string, body: string} $section
   *   The section.
   *
   * @return string
   *   The HTML blocks.
   */
  protected function renderSection(array $section): string {
    if (strtolower(heading_text($section['heading'])) === METHODS_HEADING) {
      return $this->renderMethods($section['body']);
    }

    return $this->renderBlocks($section['body']);
  }

  /**
   * Render Markdown blocks into HTML blocks.
   *
   * @param string $text
   *   The Markdown.
   *
   * @return string
   *   The HTML blocks, separated by blank lines.
   */
  protected function renderBlocks(string $text): string {
    return implode("\n\n", $this->blockList($text));
  }

  /**
   * Render Markdown blocks into a list of HTML blocks.
   *
   * @param string $text
   *   The Markdown.
   *
   * @return list<string>
   *   The HTML blocks.
   */
  protected function blockList(string $text): array {
    $lines = explode("\n", $text);
    $count = count($lines);
    $blocks = [];
    $i = 0;

    while ($i < $count) {
      if (trim($lines[$i]) === '') {
        $i++;

        continue;
      }

      [$html, $i] = match (block_type($lines, $i)) {
        'fence' => read_fence($lines, $i),
        'details' => $this->readDetails($lines, $i),
        'comment' => read_comment($lines, $i),
        'chrome' => ['', $i + 1],
        'heading' => $this->readHeading($lines, $i),
        'table' => $this->readTable($lines, $i),
        'list' => $this->readList($lines, $i),
        'quote' => $this->readQuote($lines, $i),
        default => $this->readParagraph($lines, $i),
      };

      if ($html !== '') {
        $blocks[] = $html;
      }
    }

    return $blocks;
  }

  /**
   * Render the section that lists helpers and their methods.
   *
   * @param string $text
   *   The section body.
   *
   * @return string
   *   The HTML blocks.
   */
  protected function renderMethods(string $text): string {
    $blocks = [];
    $separated = FALSE;

    foreach ($this->blockList($text) as $block) {
      // The source links point into the repository, not at user documentation.
      if (preg_match('~^<p><a href="[^"]*">Source</a></p>$~', $block)) {
        continue;
      }

      // A helper's description is a 1-line quote in the README.
      $blocks[] = replace('~^<blockquote>\n<p>((?:(?!</p>).)*)</p>\n</blockquote>$~s', '<p><em>$1</em></p>', $block);

      if (!$separated && str_starts_with($block, '<table>')) {
        $blocks[] = '<hr/>';
        $separated = TRUE;
      }
    }

    return implode("\n\n", $blocks);
  }

  /**
   * Read a <details> block, including any nested in it.
   *
   * @param list<string> $lines
   *   The lines of the Markdown.
   * @param int $i
   *   The index of the line that opens the block.
   *
   * @return array{0: string, 1: int}
   *   The HTML and the index of the line after the block.
   */
  protected function readDetails(array $lines, int $i): array {
    $count = count($lines);
    $chunk = [];
    $depth = 0;
    $fence = NULL;

    while ($i < $count) {
      $line = $lines[$i++];
      $chunk[] = $line;
      $trimmed = trim($line);

      // A tag inside fenced code is an example, not markup.
      if ($fence !== NULL) {
        $fence = is_fence_close($trimmed, $fence) ? NULL : $fence;

        continue;
      }

      if (preg_match('/^(`{3,}|~{3,})/', $trimmed, $matches)) {
        $fence = $matches[1];

        continue;
      }

      $depth += substr_count(strtolower($line), '<details') - substr_count(strtolower($line), '</details>');

      if ($depth <= 0) {
        break;
      }
    }

    $chunk = implode("\n", $chunk);
    preg_match('~^\s*<details\b[^>]*>\s*(?:<summary\b[^>]*>(.*?)</summary>)?(.*?)(?:</details>\s*)?$~is', $chunk, $matches);

    return [$this->renderDetail(trim($matches[1] ?? ''), $matches[2] ?? ''), $i];
  }

  /**
   * Render a flattened <details> block.
   *
   * A summary with a description and a <code> signature on its own line is a
   * method entry: the signature becomes the heading. Any other summary becomes
   * a heading of its own, without the emoji that GitHub shows before it.
   *
   * @param string $summary
   *   The HTML inside <summary>.
   * @param string $body
   *   The Markdown after </summary>.
   *
   * @return string
   *   The HTML.
   */
  protected function renderDetail(string $summary, string $body): string {
    $blocks = [];

    if (preg_match('~^(.*?)<br\s*/?>\s*<code>(.*?)</code>$~s', $summary, $matches)) {
      $blocks[] = '<h5><code>' . trim($matches[2]) . '</code></h5>';
      $description = trim($matches[1]);

      if ($description !== '') {
        $blocks[] = '<p>' . $this->inline($description) . '</p>';
      }
    }
    elseif ($summary !== '') {
      $title = preg_match('~<strong>(.*?)</strong>~s', $summary, $matches) ? $matches[1] : $summary;
      $blocks[] = '<h4>' . $this->inline(heading_text(strip_tags($title, '<code>'))) . '</h4>';
    }

    $content = $this->renderBlocks($body);

    if ($content !== '') {
      $blocks[] = $content;
    }

    return implode("\n\n", $blocks);
  }

  /**
   * Read an ATX heading inside a section.
   *
   * Sections are <h3> on Drupal.org, so a heading inside one moves 1 level
   * down, to <h4> at least and <h6> at most.
   *
   * @param list<string> $lines
   *   The lines of the Markdown.
   * @param int $i
   *   The index of the heading line.
   *
   * @return array{0: string, 1: int}
   *   The HTML and the index of the next line.
   */
  protected function readHeading(array $lines, int $i): array {
    preg_match('/^\s*(#{1,6})\s+(.*?)(?:\s+#+)?\s*$/', $lines[$i], $matches);
    $level = min(6, max(strlen($matches[1] ?? '') + 1, 4));

    return [$this->heading($level, $matches[2] ?? ''), $i + 1];
  }

  /**
   * Render a heading with the anchor that GitHub gives it.
   *
   * In-page links in the README point at GitHub's anchors, so the same ids
   * keep them working on Drupal.org.
   *
   * @param int $level
   *   The heading level.
   * @param string $text
   *   The heading Markdown.
   *
   * @return string
   *   The HTML heading.
   */
  protected function heading(int $level, string $text): string {
    return sprintf('<h%d id="%s">%s</h%1$d>', $level, $this->reserveSlug($text), $this->inline(heading_text($text)));
  }

  /**
   * Reserve the anchor that GitHub gives a heading.
   *
   * @param string $text
   *   The heading Markdown.
   *
   * @return string
   *   The anchor, with a suffix when another heading already uses it.
   */
  protected function reserveSlug(string $text): string {
    $slug = slug(strip_tags($this->inline($text)));
    $id = $slug;

    // A repeated anchor takes the next suffix that no heading uses yet, the
    // way GitHub numbers them.
    while (isset($this->slugs[$id])) {
      $this->slugs[$slug]++;
      $id = $slug . '-' . $this->slugs[$slug];
    }

    $this->slugs[$id] = 0;

    return $id;
  }

  /**
   * Read a GitHub Flavored Markdown table.
   *
   * @param list<string> $lines
   *   The lines of the Markdown.
   * @param int $i
   *   The index of the header row.
   *
   * @return array{0: string, 1: int}
   *   The HTML and the index of the line after the table.
   */
  protected function readTable(array $lines, int $i): array {
    $count = count($lines);
    $header = table_cells($lines[$i]);
    $i += 2;
    $rows = [];

    while ($i < $count && trim($lines[$i]) !== '' && str_contains($lines[$i], '|')) {
      $rows[] = table_cells($lines[$i++]);
    }

    $row = fn(array $cells, string $tag): string => '  <tr>' . implode('', array_map(fn(string $cell): string => sprintf('<%s>%s</%1$s>', $tag, $this->inline($cell)), $cells)) . '</tr>';

    $html = ['<table>', '  <thead>', $row($header, 'th'), '  </thead>'];

    if ($rows !== []) {
      $html[] = '  <tbody>';

      foreach ($rows as $cells) {
        $html[] = $row($cells, 'td');
      }

      $html[] = '  </tbody>';
    }

    $html[] = '</table>';

    return [implode("\n", $html), $i];
  }

  /**
   * Read a bullet or numbered list, with the blocks nested in its items.
   *
   * @param list<string> $lines
   *   The lines of the Markdown.
   * @param int $i
   *   The index of the first item.
   *
   * @return array{0: string, 1: int}
   *   The HTML and the index of the line after the list.
   */
  protected function readList(array $lines, int $i): array {
    $count = count($lines);
    $first = list_marker($lines[$i]);

    if ($first === NULL) {
      // @codeCoverageIgnoreStart
      return $this->readParagraph($lines, $i);
      // @codeCoverageIgnoreEnd
    }

    $items = [];
    $previous_blank = FALSE;
    // The column where the text of the current item starts.
    $offset = $first['offset'];

    while ($i < $count) {
      $line = $lines[$i];

      if (trim($line) === '') {
        $next = next_non_blank($lines, $i);

        if ($next === NULL || !continues_list($lines[$next], $first['ordered'], $offset)) {
          break;
        }

        $items[count($items) - 1][] = '';
        $previous_blank = TRUE;
        $i++;

        continue;
      }

      $marker = list_marker($line);

      if ($marker !== NULL && $marker['indent'] < $offset) {
        if ($marker['ordered'] !== $first['ordered']) {
          break;
        }

        $items[] = [$marker['text']];
        $offset = $marker['offset'];
      }
      elseif (indent($line) >= $offset) {
        $items[count($items) - 1][] = dedent($line, $offset);
      }
      elseif (!$previous_blank && block_type($lines, $i) === 'paragraph') {
        $items[count($items) - 1][] = trim($line);
      }
      else {
        break;
      }

      $previous_blank = FALSE;
      $i++;
    }

    $html = [];

    foreach ($items as $item) {
      $content = $this->renderBlocks(implode("\n", $item));
      $html[] = '  <li>' . replace('~^<p>(.*?)</p>~s', '$1', $content, 1) . '</li>';
    }

    $tag = $first['ordered'] ? 'ol' : 'ul';
    $start = $first['ordered'] && $first['start'] !== 1 ? sprintf(' start="%d"', $first['start']) : '';

    return [sprintf("<%s%s>\n%s\n</%1\$s>", $tag, $start, implode("\n", $html)), $i];
  }

  /**
   * Read a blockquote, turning a GitHub alert label into a bold paragraph.
   *
   * @param list<string> $lines
   *   The lines of the Markdown.
   * @param int $i
   *   The index of the first quoted line.
   *
   * @return array{0: string, 1: int}
   *   The HTML and the index of the line after the quote.
   */
  protected function readQuote(array $lines, int $i): array {
    $count = count($lines);
    $quoted = [];

    while ($i < $count && trim($lines[$i]) !== '') {
      if (str_starts_with(trim($lines[$i]), '>')) {
        $quoted[] = replace('/^\s*> ?/', '', $lines[$i]);
      }
      elseif (block_type($lines, $i) === 'paragraph') {
        $quoted[] = trim($lines[$i]);
      }
      else {
        break;
      }

      $i++;
    }

    if (preg_match('/^\[!(NOTE|TIP|IMPORTANT|WARNING|CAUTION)\]\s*$/i', $quoted[0], $matches)) {
      array_splice($quoted, 0, 1, ['**' . ucfirst(strtolower($matches[1])) . '**', '']);
    }

    return ["<blockquote>\n" . $this->renderBlocks(implode("\n", $quoted)) . "\n</blockquote>", $i];
  }

  /**
   * Read a paragraph: lines up to a blank line or the start of another block.
   *
   * @param list<string> $lines
   *   The lines of the Markdown.
   * @param int $i
   *   The index of the first line.
   *
   * @return array{0: string, 1: int}
   *   The HTML, empty for a paragraph of images only, and the next index.
   */
  protected function readParagraph(array $lines, int $i): array {
    $count = count($lines);
    $text = [trim($lines[$i++])];

    while ($i < $count && trim($lines[$i]) !== '' && block_type($lines, $i) === 'paragraph') {
      $text[] = trim($lines[$i++]);
    }

    $html = trim($this->inline(implode(' ', $text)));

    if ($html === '') {
      return ['', $i];
    }

    // Raw HTML that is already a block stays as it is.
    if (preg_match('~^<(p|table|ul|ol|h[1-6]|pre|blockquote|dl|hr)\b~i', $html)) {
      return [$html, $i];
    }

    return ['<p>' . $html . '</p>', $i];
  }

  /**
   * Convert inline Markdown: code spans, links, emphasis; drop images.
   *
   * Code spans, links and raw tags are swapped for tokens first, so emphasis
   * markers inside them stay as they are.
   *
   * @param string $text
   *   The Markdown.
   *
   * @return string
   *   The HTML.
   */
  protected function inline(string $text): string {
    $tokens = [];
    $protect = static function (string $html) use (&$tokens): string {
      $key = "\x1A" . count($tokens) . "\x1A";
      $tokens[$key] = $html;

      return $key;
    };

    $text = replace_callback('/(`+)(.+?)(?<!`)\1(?!`)/s', fn(array $m): string => $protect('<code>' . code_span($m[2]) . '</code>'), $text);
    // An escaped character becomes an entity, so problems() reads an escaped
    // '\*\*' as text and not as an unconverted marker.
    $text = replace_callback('/\\\\([\\\\`*_{}\[\]()#+\-.!|<>~])/', fn(array $m): string => $protect('&#' . ord($m[1]) . ';'), $text);
    $text = strip_images($text);
    $text = replace_callback('~<(https?://[^\s>]+)>~', fn(array $m): string => $protect(sprintf('<a href="%s">%1$s</a>', $m[1])), $text);
    $text = replace_callback('/\[([^\]]+)\]\(\s*<?([^)\s>]+)>?(?:\s+(?:"[^"]*"|\'[^\']*\'))?\s*\)/', fn(array $m): string => $protect('<a href="' . $this->resolveUrl($m[2]) . '">') . $m[1] . $protect('</a>'), $text);
    $text = replace_callback('~</?[a-zA-Z][^>]*>~', fn(array $m): string => $protect($m[0]), $text);

    $text = replace('/(?<![\w*])\*\*(?=\S)(.+?)(?<=\S)\*\*(?![\w*])/s', '<strong>$1</strong>', $text);
    $text = replace('/(?<!\w)__(?=\S)(.+?)(?<=\S)__(?!\w)/s', '<strong>$1</strong>', $text);
    $text = replace('/(?<![\w*])\*(?=\S)(.+?)(?<=\S)\*(?![\w*])/s', '<em>$1</em>', $text);
    $text = replace('/(?<!\w)_(?=\S)(.+?)(?<=\S)_(?!\w)/s', '<em>$1</em>', $text);

    return strtr($text, $tokens);
  }

  /**
   * Resolve a link target against the repository.
   *
   * A relative link points at a file in the repository, which Drupal.org does
   * not have, so it points at the file on GitHub instead.
   *
   * @param string $url
   *   The link target from the README.
   *
   * @return string
   *   The absolute URL, or the in-page anchor as it is.
   */
  protected function resolveUrl(string $url): string {
    if (str_starts_with($url, '#') || preg_match('~^([a-z][a-z0-9+.-]*:|//)~i', $url)) {
      return $url;
    }

    return $this->repository . '/blob/HEAD/' . ltrim(replace('~^(\./)+~', '', $url), '/');
  }

}

/**
 * Build the banner that sends readers to GitHub.
 *
 * @param string $repository
 *   The GitHub repository URL.
 *
 * @return string
 *   The banner HTML.
 */
function banner(string $repository): string {
  return sprintf("<p><strong>Development of this project takes place on <a href=\"%s\">GitHub</a>.</strong>\nPlease <a href=\"%1\$s/issues\">submit issues</a> there.</p>", $repository);
}

/**
 * Derive the GitHub repository URL from the README.
 *
 * The badges of a README link to its own repository several times, so the
 * repository linked most often wins, and the first one linked breaks a tie.
 * The Eddy attribution footer links to Eddy's own repository, so it is left
 * out of the count.
 *
 * @param string $markdown
 *   The README source.
 *
 * @return string
 *   The repository URL, or the placeholder when the README names none.
 */
function derive_repository(string $markdown): string {
  $lines = array_filter(explode("\n", $markdown), static fn(string $line): bool => !str_contains($line, ATTRIBUTION));
  preg_match_all('~https?://github\.com/([\w.-]+)/([\w.-]+)~', implode("\n", $lines), $matches, PREG_SET_ORDER);

  $counts = [];

  foreach ($matches as $match) {
    $url = 'https://github.com/' . $match[1] . '/' . replace('/\.git$/', '', $match[2]);
    $counts[$url] = ($counts[$url] ?? 0) + 1;
  }

  $repository = REPOSITORY_PLACEHOLDER;
  $most = 0;

  foreach ($counts as $url => $count) {
    if ($count > $most) {
      $repository = $url;
      $most = $count;
    }
  }

  return $repository;
}

/**
 * Check and normalize a repository URL passed by the user.
 *
 * @param string $url
 *   The URL.
 *
 * @return string
 *   The URL without a trailing slash or '.git'.
 *
 * @throws \RuntimeException
 *   When the URL is not the URL of a GitHub repository.
 */
function normalize_repository(string $url): string {
  if (!preg_match('~^https://github\.com/([\w.-]+)/([\w.-]+?)(?:\.git)?/?$~', $url, $matches)) {
    throw new \RuntimeException(sprintf('%s is not a GitHub repository URL, such as https://github.com/OWNER/REPO.', $url));
  }

  return 'https://github.com/' . $matches[1] . '/' . $matches[2];
}

/**
 * Derive the title from the first <h1> or '#' heading of the README.
 *
 * @param string $markdown
 *   The README source.
 *
 * @return string
 *   The title text, or an empty string when the README has none.
 */
function derive_title(string $markdown): string {
  if (preg_match('~<h1\b[^>]*>(.*?)</h1>~is', $markdown, $matches)) {
    return trim(strip_tags($matches[1]));
  }

  foreach (markdown_lines($markdown) as [$line, $hidden]) {
    if (!$hidden && preg_match('/^#\s+(.*?)(?:\s+#+)?\s*$/', $line, $matches)) {
      return trim($matches[1]);
    }
  }

  return '';
}

/**
 * Split the user-facing part of the README into its '##' sections.
 *
 * The part ends at the END marker, or at the first Contributing or Security
 * section.
 *
 * @param string $markdown
 *   The README source.
 *
 * @return array{preamble: string, sections: list<array{heading: string, body: string}>}
 *   The Markdown before the first section, such as the logo, the badges and
 *   an introduction, and each section's heading Markdown and body.
 */
function sections(string $markdown): array {
  $preamble = '';
  $sections = [];
  $heading = NULL;
  $body = '';

  foreach (markdown_lines($markdown) as [$line, $hidden]) {
    if (!$hidden && trim($line) === END_MARKER) {
      break;
    }

    if ($hidden || !preg_match('/^##\s+(.*?)(?:\s+#+)?\s*$/', $line, $matches)) {
      $body .= $line . "\n";

      continue;
    }

    if (in_array(strtolower(heading_text($matches[1])), STOP_HEADINGS, TRUE)) {
      break;
    }

    if ($heading === NULL) {
      $preamble = $body;
    }
    else {
      $sections[] = ['heading' => $heading, 'body' => $body];
    }

    $heading = $matches[1];
    $body = '';
  }

  if ($heading === NULL) {
    $preamble = $body;
  }
  else {
    $sections[] = ['heading' => $heading, 'body' => $body];
  }

  return ['preamble' => $preamble, 'sections' => $sections];
}

/**
 * Find the section of the Drupal.org page template that a README section fills.
 *
 * @param string $heading
 *   The heading Markdown of the README section.
 *
 * @return string|null
 *   The key of the section in TEMPLATE_SECTIONS, or NULL when it fills none.
 */
function template_section(string $heading): ?string {
  $name = normalize_heading($heading);

  foreach (TEMPLATE_SECTIONS as $key => $section) {
    if (in_array($name, $section['readme'], TRUE)) {
      return $key;
    }
  }

  return NULL;
}

/**
 * Reduce a heading to lowercase words, without emoji or punctuation.
 */
function normalize_heading(string $heading): string {
  return trim(replace('/[^a-z0-9]+/', ' ', strtolower(heading_text(strip_tags($heading)))));
}

/**
 * Split Markdown into lines, flagging the lines of code and comments.
 *
 * A heading or an END marker on a flagged line is an example or a note, not
 * a boundary.
 *
 * @param string $markdown
 *   The Markdown.
 *
 * @return list<array{0: string, 1: bool}>
 *   Each line and whether it is inside a fence or an HTML comment that spans
 *   several lines, the fence lines and the comment's own lines included.
 */
function markdown_lines(string $markdown): array {
  $result = [];
  $fence = NULL;
  $in_comment = FALSE;

  foreach (explode("\n", $markdown) as $line) {
    $trimmed = trim($line);

    if ($in_comment) {
      $result[] = [$line, TRUE];
      $in_comment = !str_contains($line, '-->');

      continue;
    }

    if ($fence === NULL && preg_match('/<!--(?!.*-->)/', $line)) {
      $result[] = [$line, TRUE];
      $in_comment = TRUE;

      continue;
    }

    if ($fence === NULL && preg_match('/^(`{3,}|~{3,})/', $trimmed, $matches)) {
      $fence = $matches[1];
      $result[] = [$line, TRUE];

      continue;
    }

    if ($fence !== NULL) {
      $result[] = [$line, TRUE];

      if (is_fence_close($trimmed, $fence)) {
        $fence = NULL;
      }

      continue;
    }

    $result[] = [$line, FALSE];
  }

  return $result;
}

/**
 * Check whether a line closes a fence.
 *
 * @param string $trimmed
 *   The trimmed line.
 * @param string $fence
 *   The characters that opened the fence.
 *
 * @return bool
 *   TRUE when the line is at least as many of the same characters.
 */
function is_fence_close(string $trimmed, string $fence): bool {
  return (bool) preg_match('/^' . preg_quote($fence[0], '/') . '{' . strlen($fence) . ',}$/', $trimmed);
}

/**
 * Determine which kind of block starts at a line.
 *
 * @param list<string> $lines
 *   The lines of the Markdown.
 * @param int $i
 *   The index of the line.
 *
 * @return string
 *   The block type.
 */
function block_type(array $lines, int $i): string {
  $trimmed = trim($lines[$i]);

  return match (TRUE) {
    (bool) preg_match('/^(`{3,}|~{3,})/', $trimmed) => 'fence',
    (bool) preg_match('/^<details\b/i', $trimmed) => 'details',
    str_starts_with($trimmed, '<!--') => 'comment',
    is_chrome($trimmed) => 'chrome',
    (bool) preg_match('/^#{1,6}\s+\S/', $trimmed) => 'heading',
    is_table_start($lines, $i) => 'table',
    list_marker($lines[$i]) !== NULL => 'list',
    str_starts_with($trimmed, '>') => 'quote',
    default => 'paragraph',
  };
}

/**
 * Check whether a line only makes sense on GitHub.
 *
 * That covers Markdown comments such as the END marker, horizontal rules,
 * <div> wrappers and the Eddy attribution footer.
 *
 * @param string $trimmed
 *   The trimmed line.
 *
 * @return bool
 *   TRUE when the line is dropped.
 */
function is_chrome(string $trimmed): bool {
  return preg_match('~^\[//\]:\s*#~', $trimmed)
    || preg_match('/^([-*_])(\s*\1){2,}$/', $trimmed)
    || preg_match('~^</?div\b[^>]*>$~i', $trimmed)
    || str_contains($trimmed, ATTRIBUTION);
}

/**
 * Check whether a table starts at a line.
 *
 * A table is a header row with pipes, followed by a separator row such as
 * '|---|:---:|' with as many cells. The outer pipes are optional.
 *
 * @param list<string> $lines
 *   The lines of the Markdown.
 * @param int $i
 *   The index of the line.
 *
 * @return bool
 *   TRUE when the line is the header row of a table.
 */
function is_table_start(array $lines, int $i): bool {
  if (!str_contains($lines[$i], '|') || !isset($lines[$i + 1])) {
    return FALSE;
  }

  if (!preg_match('/^\s*\|?\s*:?-+:?\s*(\|\s*:?-+:?\s*)*\|?\s*$/', $lines[$i + 1])) {
    return FALSE;
  }

  return count(table_cells($lines[$i])) === count(table_cells($lines[$i + 1]));
}

/**
 * Split a table row into its cells.
 *
 * @param string $line
 *   The row.
 *
 * @return list<string>
 *   The cell Markdown, with escaped pipes restored.
 */
function table_cells(string $line): array {
  $row = trim($line);
  $row = replace('/^\|/', '', $row);
  $row = replace('/(?<!\\\\)\|$/', '', $row);

  $cells = preg_split('/(?<!\\\\)\|/', $row) ?: [];

  return array_map(static fn(string $cell): string => str_replace('\\|', '|', trim($cell)), $cells);
}

/**
 * Parse the list marker at the start of a line.
 *
 * @param string $line
 *   The line.
 *
 * @return array{indent: int, ordered: bool, start: int, offset: int, text: string}|null
 *   The marker's indent, type, start number, the column where the item text
 *   starts and the item text, or NULL for a line that is not a list item.
 */
function list_marker(string $line): ?array {
  if (!preg_match('/^(\s*)([-*+]|(\d{1,9})[.)])(\s+(.*))?$/', $line, $matches)) {
    return NULL;
  }

  if (preg_match('/^([-*_])(\s*\1){2,}$/', trim($line))) {
    return NULL;
  }

  $indent = indent($matches[1]);
  $space = strlen($matches[4] ?? '') - strlen($matches[5] ?? '');

  return [
    'indent' => $indent,
    'ordered' => ($matches[3] ?? '') !== '',
    'start' => (int) ($matches[3] ?? 1),
    'offset' => $indent + strlen($matches[2]) + max($space, 1),
    'text' => $matches[5] ?? '',
  ];
}

/**
 * Check whether the line after a blank line in a list continues the list.
 *
 * @param string $line
 *   The next non-blank line.
 * @param bool $ordered
 *   Whether the list is numbered.
 * @param int $offset
 *   The column where the text of the last item starts.
 *
 * @return bool
 *   TRUE for an item of the same list or a line indented to the text of the
 *   last item.
 */
function continues_list(string $line, bool $ordered, int $offset): bool {
  $marker = list_marker($line);

  if ($marker !== NULL && $marker['indent'] < $offset) {
    return $marker['ordered'] === $ordered;
  }

  return indent($line) >= $offset;
}

/**
 * Read a fenced code block, emitting the code verbatim.
 *
 * Drupal.org escapes the content of <code> itself, so escaping it here would
 * show '-&gt;' in place of '->'.
 *
 * @param list<string> $lines
 *   The lines of the Markdown.
 * @param int $i
 *   The index of the opening fence.
 *
 * @return array{0: string, 1: int}
 *   The HTML and the index of the line after the closing fence.
 */
function read_fence(array $lines, int $i): array {
  $count = count($lines);
  preg_match('/^(`{3,}|~{3,})/', trim($lines[$i]), $matches);
  $fence = $matches[1] ?? '```';
  $indent = indent($lines[$i]);
  $code = [];
  $i++;

  while ($i < $count && !is_fence_close(trim($lines[$i]), $fence)) {
    $code[] = dedent($lines[$i++], $indent);
  }

  // A fence left open runs to the end of the section, blank lines included.
  while ($i >= $count && $code !== [] && trim(end($code)) === '') {
    array_pop($code);
  }

  return ['<pre><code>' . implode("\n", $code) . "\n</code></pre>", $i + 1];
}

/**
 * Skip an HTML comment.
 *
 * @param list<string> $lines
 *   The lines of the Markdown.
 * @param int $i
 *   The index of the line that opens the comment.
 *
 * @return array{0: string, 1: int}
 *   No HTML and the index of the line after the comment.
 */
function read_comment(array $lines, int $i): array {
  $count = count($lines);

  while ($i < $count && !str_contains($lines[$i], '-->')) {
    $i++;
  }

  return ['', $i + 1];
}

/**
 * Find the next line that is not blank.
 *
 * @param list<string> $lines
 *   The lines of the Markdown.
 * @param int $i
 *   The index to search from.
 *
 * @return int|null
 *   The index, or NULL when only blank lines follow.
 */
function next_non_blank(array $lines, int $i): ?int {
  $count = count($lines);

  for ($j = $i; $j < $count; $j++) {
    if (trim($lines[$j]) !== '') {
      return $j;
    }
  }

  return NULL;
}

/**
 * Count the columns of the leading whitespace, with a tab stop every 4.
 */
function indent(string $line): int {
  $columns = 0;
  $length = strlen($line);

  for ($i = 0; $i < $length && ($line[$i] === ' ' || $line[$i] === "\t"); $i++) {
    $columns += $line[$i] === "\t" ? 4 - $columns % 4 : 1;
  }

  return $columns;
}

/**
 * Remove up to a number of columns of leading whitespace from a line.
 *
 * Whitespace past those columns stays as it is, so a fence at the margin
 * keeps the tab that starts a Makefile recipe.
 */
function dedent(string $line, int $columns): string {
  $removed = 0;
  $length = strlen($line);
  $i = 0;

  while ($i < $length && $removed < $columns && ($line[$i] === ' ' || $line[$i] === "\t")) {
    $removed += $line[$i] === "\t" ? 4 - $removed % 4 : 1;
    $i++;
  }

  return substr($line, $i);
}

/**
 * Strip the single spaces that pad a code span, as Markdown does.
 */
function code_span(string $code): string {
  if (strlen($code) > 2 && str_starts_with($code, ' ') && str_ends_with($code, ' ') && trim($code) !== '') {
    return substr($code, 1, -1);
  }

  return $code;
}

/**
 * Remove images, linked images and the links left empty by them.
 */
function strip_images(string $text): string {
  $text = replace('/\[!\[[^\]]*\]\([^)]*\)\]\([^)]*\)/', '', $text);
  $text = replace('/!\[[^\]]*\]\([^)]*\)/', '', $text);
  $text = replace('/<img\b[^>]*>/i', '', $text);

  return replace('~<a\b[^>]*>\s*</a>~i', '', $text);
}

/**
 * Remove the emoji and symbols that lead a heading.
 *
 * @param string $text
 *   The heading Markdown.
 *
 * @return string
 *   The heading without leading emoji, symbols or ':shortcode:' emoji.
 */
function heading_text(string $text): string {
  $stripped = replace('/^(:[a-z0-9_+-]+:\s*)+/', '', trim($text));
  $stripped = trim(replace('/^[^\p{L}\p{N}<`*_\[(\'"]+/u', '', $stripped));

  return $stripped === '' ? trim($text) : $stripped;
}

/**
 * Build the anchor that GitHub gives a heading.
 *
 * @param string $text
 *   The heading text, without tags.
 *
 * @return string
 *   The lowercase anchor, with punctuation and emoji removed.
 */
function slug(string $text): string {
  // GitHub renders a ':shortcode:' as an emoji, which the anchor leaves out.
  $slug = replace('/:[a-z0-9_+-]+:/', '', $text);
  $slug = mb_strtolower(html_entity_decode($slug, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
  $slug = replace('/[^\p{L}\p{N}\p{M} _-]/u', '', $slug);

  return str_replace(' ', '-', $slug);
}

/**
 * Remove what Drupal.org rejects from the HTML, outside code.
 *
 * The input filter strips CSS classes and inline styles, and the Drupal.org
 * house style uses plain hyphens.
 *
 * @param string $html
 *   The HTML.
 *
 * @return string
 *   The HTML without presentational attributes or typographic dashes.
 */
function clean(string $html): string {
  return outside_code($html, static function (string $part): string {
    $part = replace_callback('/<[a-zA-Z][^>]*>/', static fn(array $m): string => replace('/\s+(?:class|style|align|width|height)\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $m[0]), $part);

    return str_replace(["\u{2014}", "\u{2013}"], '-', $part);
  });
}

/**
 * List what in the HTML would not survive Drupal.org or needs a decision.
 *
 * @param string $html
 *   The converted HTML.
 *
 * @return list<string>
 *   A message for each problem.
 */
function problems(string $html): array {
  $text = replace(CODE_PATTERN, '', $html);

  $checks = [
    '/\sclass\s*=/i' => 'The page holds a CSS class, which Drupal.org strips.',
    '~<(details|summary)\b~i' => 'The page holds <details> or <summary>, which Drupal.org drops.',
    '~<(img|picture|div)\b~i' => 'The page holds an image or a <div>.',
    '~<(!doctype|html|head|body)\b~i' => 'The page holds document markup; it must be a fragment.',
    '~\]\(|\*\*~' => 'The page holds Markdown that did not convert.',
    '~' . preg_quote(REPOSITORY_PLACEHOLDER, '~') . '~' => 'The README names no GitHub repository.',
    '~<(?:p|li)>(?:' . implode('|', README_PLACEHOLDERS) . ')~' => 'The page holds placeholder text from the README that Eddy generates. Fill each placeholder in README.md or delete its section.',
  ];

  $problems = [];

  foreach ($checks as $pattern => $message) {
    if (preg_match($pattern, $text)) {
      $problems[] = $message;
    }
  }

  preg_match_all('/\sid="([^"]+)"/', $text, $ids);
  preg_match_all('/\shref="#([^"]+)"/', $text, $anchors);

  foreach (array_unique(array_diff($anchors[1], $ids[1])) as $anchor) {
    $problems[] = sprintf('The link to #%s points at no heading.', $anchor);
  }

  return $problems;
}

/**
 * Apply a callback to the HTML outside <pre> and <code> elements.
 *
 * @param string $html
 *   The HTML.
 * @param callable(string): string $callback
 *   The callback for each part outside code.
 *
 * @return string
 *   The HTML with the parts outside code replaced.
 */
function outside_code(string $html, callable $callback): string {
  $parts = preg_split(CODE_PATTERN, $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];

  foreach ($parts as $index => $part) {
    if ($index % 2 === 0) {
      $parts[$index] = $callback($part);
    }
  }

  return implode('', $parts);
}

/**
 * Run preg_replace() and keep the subject when the pattern fails.
 */
function replace(string $pattern, string $replacement, string $subject, int $limit = -1): string {
  return preg_replace($pattern, $replacement, $subject, $limit) ?? $subject;
}

/**
 * Run preg_replace_callback() and keep the subject when the pattern fails.
 *
 * @param string $pattern
 *   The pattern.
 * @param callable(array<int|string, string>): string $callback
 *   The callback.
 * @param string $subject
 *   The subject.
 *
 * @return string
 *   The result.
 */
function replace_callback(string $pattern, callable $callback, string $subject): string {
  return preg_replace_callback($pattern, $callback, $subject) ?? $subject;
}

// PHPUnit loads this file to call main() directly, so it runs only outside it.
// @codeCoverageIgnoreStart
if (!class_exists('PHPUnit\Framework\TestCase')) {
  exit(main($argv));
}
// @codeCoverageIgnoreEnd
