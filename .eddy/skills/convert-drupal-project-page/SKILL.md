---
name: convert-drupal-project-page
description: Use when converting this extension's README.md into the HTML body of its Drupal.org project page. Triggers include "update the Drupal.org project page", "drupal.org project page", "project page body" or "project description HTML".
user-invocable: true
---

# Convert the README into a Drupal.org project page

A Drupal.org project page body is a **restricted HTML fragment**. It isn't Markdown and it isn't a full document. The Drupal.org input filter strips CSS classes and drops `<details>` and `<summary>`, so a README pasted as-is renders broken.

This skill converts the extension's `README.md` into that fragment with a small PHP script, checks the result and hands it over for pasting. Drupal.org has no API for editing a project page, so the maintainer pastes it by hand.

**Core principle: the page is a class-free content fragment. Keep the user-facing sections, flatten every `<details>`, drop everything that only makes sense on GitHub and emit code verbatim.**

## Where the files are

The project's `AGENTS.md` fetches this skill and its script into the git-ignored `.claude/skills/convert-drupal-project-page/`:

- `.claude/skills/convert-drupal-project-page/SKILL.md` - this file.
- `.claude/skills/convert-drupal-project-page/scripts/convert-drupal-project-page.php` - the converter. It needs PHP 8.3 or newer with the `mbstring` extension, which Drupal needs too.

If the script is missing, fetch it with the commands in the "Drupal.org project page" section of `AGENTS.md`.

## README construct -> Drupal.org output

| README construct | Drupal.org output |
| --- | --- |
| Logo, badges, `<div align="center">` wrappers and anything else before the first `##` section | dropped |
| `<h1 align="center">Title</h1>` or `# Title` | `<h1>Title</h1>` (kept, no attributes) |
| (top of the page) | GitHub banner: "Development of this project takes place on GitHub. Please submit issues there." |
| `## Section` | `<h2 id="section">Section</h2>`, with the anchor GitHub gives it |
| `### Heading` and deeper | `<h3 id="heading">Heading</h3>` and deeper, with the leading emoji dropped |
| `- item`, `* item`, `1. item`, nested items | `<ul>` or `<ol>` with `<li>` |
| GitHub table | `<table>` with `<thead>` and `<tbody>` |
| `> quote`, `> [!NOTE]` | `<blockquote>`, with the alert label as a bold paragraph |
| Feature `<details><summary>EMOJI <strong>Title</strong></summary>` + body | `<h3>Title</h3>` (emoji dropped) + rendered body |
| Any other `<details>` | its summary as `<h3>` + rendered body |
| Method `<details><summary>Desc.<br/><code>sig</code></summary>` + code fence | `<h4><code>sig</code></h4>` + `<p>Desc.</p>` + `<pre><code>code</code></pre>` |
| `## Available methods`: `### Helper` + `[Source](...)` + `> Desc.` | `<h3 id="helper">Helper</h3>` + `<p><em>Desc.</em></p>` (Source link dropped), with `<hr/>` after the methods table |
| ` ```lang ... ``` ` | `<pre><code>...</code></pre>`, code **verbatim** |
| Inline `` `code` `` | `<code>code</code>`, verbatim |
| `[text](docs/page.md)` | `<a href="https://github.com/OWNER/REPO/blob/HEAD/docs/page.md">text</a>` |
| `**bold**`, `_em_` | `<strong>`, `<em>` |
| Images, HTML comments, `---` rules | dropped |
| `## Contributing`, `## Security` and everything after them | dropped (they link to files in the repository) |
| Everything at or after a `[//]: # (END)` marker | dropped |
| The "created using the Eddy project template" footer | dropped |
| `class`, `style`, `align`, `width` and `height` attributes, `—` and `–` | stripped outside code, dashes become `-` |

Code stays verbatim because Drupal.org escapes the content of `<code>` itself. Escaping it here would show `-&gt;` in place of `->`.

The riskiest transformation is the method entry. The signature becomes the heading and the description follows:

````html
<!-- README -->
<details>
  <summary>Do the thing.<br/><code>doIt(string $target): ?string</code></summary>

  ```php
  Helper::thing()->doIt('alpha');
  ```
</details>

<!-- Drupal.org -->
<h4><code>doIt(string $target): ?string</code></h4>

<p>Do the thing.</p>

<pre><code>Helper::thing()->doIt('alpha');
</code></pre>
````

## Workflow

1. Read `README.md` and note which sections are user-facing. With a `[//]: # (END)` marker, everything after it is dropped. Without one, the conversion stops at `## Contributing` or `## Security`.
2. Run the converter from the project root, writing into the git-ignored `.logs/` directory:

   ```bash
   php .claude/skills/convert-drupal-project-page/scripts/convert-drupal-project-page.php README.md .logs/project-page.html
   ```

   It derives the title from the README, and the GitHub repository URL from the repository that the README links to most often. Check that the banner names this project's repository. When it names another one, or the README links to none, pass the URL as a third argument, such as `https://github.com/OWNER/REPO`.
3. Read the output. An `Error:` line means the converter wrote nothing: fix the cause and run it again. Otherwise it checks the page, and exits with code 1 when it finds a problem, listing each one as a `Warning:` line. It checks for:
   - CSS classes, `<details>`, `<summary>`, images and `<div>` outside code.
   - Document markup such as `<html>` or `<body>`.
   - Markdown that didn't convert, such as `**` or `](`.
   - The `OWNER/REPO` placeholder in place of the repository.
   - In-page links to a heading that the page doesn't have.

   Fix each problem in `README.md` or pass the repository URL, then run the converter again. Don't edit the HTML by hand: the next release would undo the edit.
4. Open `.logs/project-page.html` and check that every user-facing section of the README is there, that no heading still starts with an emoji and that code shows raw `->` and `&`.
5. Hand over `.logs/project-page.html` as the paste-ready body of the project page: on Drupal.org, edit the project and replace the **Description** with it. It's a fragment, so never wrap it in document markup.

## Common mistakes

| Symptom in the output | Fix |
| --- | --- |
| A section is missing | It's after `## Contributing`, `## Security` or the END marker. Move it before them in the README |
| The banner links to `OWNER/REPO` or to another project | Pass the repository URL as the third argument |
| A link points at no heading | Fix the anchor in the README, so it works on GitHub too |
| Code shows `-&gt;` or `&amp;` | The README holds escaped code. Write the code as it runs |
| A method shows up as a plain heading | Its summary needs the description, a `<br/>` and then the `<code>` signature |
| Raw Markdown such as `**` in the page | An unclosed marker in the README. Close it or escape it as `\*\*` |
