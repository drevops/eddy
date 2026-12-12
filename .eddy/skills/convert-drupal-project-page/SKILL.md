---
name: convert-drupal-project-page
description: Use when converting this extension's README.md into the HTML body of its Drupal.org project page. Triggers include "update the Drupal.org project page", "drupal.org project page", "project page body" or "project description HTML".
user-invocable: true
---

# Convert the README into a Drupal.org project page

A Drupal.org project page body is a **restricted HTML fragment**. It isn't Markdown and it isn't a full document. The Drupal.org input filter strips CSS classes and drops `<details>` and `<summary>`, so a README pasted as-is renders broken.

This skill converts the extension's `README.md` into that fragment with a small PHP script, checks the result and hands it over for pasting. Drupal.org has no API for editing a project page, so the maintainer pastes it by hand.

**Core principle: the page is a class-free content fragment in the layout of the Drupal.org project page template. Keep the user-facing sections, flatten every `<details>`, drop everything that only makes sense on GitHub and emit code verbatim.**

## The page layout

Drupal.org starts every new project page from a template: an intro, then `<h3>` sections with fixed ids. Drupal.org shows the first 200 characters of the intro when people browse projects. The converter fills the template from the README in this order:

1. The intro: the prose before the first `##` section, or the README title when there is none.
2. The GitHub banner: "Development of this project takes place on GitHub. Please submit issues there."
3. Each template section that a README section fills, in the template's order. A template section that no README section fills is left out.
4. Every other README section, as an `<h3>` with the anchor GitHub gives it, in README order.

| Template section and id | README `##` headings that fill it |
| --- | --- |
| Features, `module-project--features` | Features |
| Post-Installation, `module-project--post-installation` | Post-installation, Installation, Install, Usage, Configuration, Getting started |
| Additional Requirements, `module-project--additional-requirements` | Additional requirements, Requirements, Dependencies |
| Recommended modules/libraries, `module-project--recommended-libraries` | Recommended modules/libraries, Recommended modules, Recommended libraries, Recommended |
| Similar projects, `module-project--similar-projects` | Similar projects, Similar modules, Alternatives |
| Supporting this Module, `module-project--support` | Supporting this module, Supporting this project, Support, Sponsors, Funding |
| Community Documentation, `module-project--community-documentation` | Community documentation, Documentation, Links, Demo, Resources |

The match ignores case, punctuation and a leading emoji. When several README sections fill 1 template section, each keeps its README heading as an `<h4>`. An in-page link to a README section that became a template section points at the template id.

## Where the files are

The project's `AGENTS.md` fetches this skill and its script into the git-ignored `.claude/skills/convert-drupal-project-page/`:

- `.claude/skills/convert-drupal-project-page/SKILL.md` - this file.
- `.claude/skills/convert-drupal-project-page/scripts/convert-drupal-project-page.php` - the converter. It needs PHP 8.3 or newer with the `mbstring` extension, which Drupal needs too.

If the script is missing, fetch it with the commands in the "Drupal.org project page" section of `AGENTS.md`.

## README construct -> Drupal.org output

| README construct | Drupal.org output |
| --- | --- |
| Logo, badges and `<div align="center">` wrappers before the first `##` section | dropped |
| Paragraphs before the first `##` section | the intro |
| `<h1 align="center">Title</h1>` or `# Title` | the intro, as a paragraph, when no paragraph comes before the first `##` section. The page title is the project name, so the page has no `<h1>` |
| `## Section` | a template section, or `<h3 id="section">Section</h3>` (see [The page layout](#the-page-layout)) |
| `### Heading` and deeper | `<h4 id="heading">Heading</h4>` and deeper, 1 level down, with the leading emoji dropped |
| `- item`, `* item`, `1. item`, nested items | `<ul>` or `<ol>` with `<li>` |
| GitHub table | `<table>` with `<thead>` and `<tbody>` |
| `> quote`, `> [!NOTE]` | `<blockquote>`, with the alert label as a bold paragraph |
| Feature `<details><summary>EMOJI <strong>Title</strong></summary>` + body | `<h4>Title</h4>` (emoji dropped) + rendered body |
| Any other `<details>` | its summary as `<h4>` + rendered body |
| Method `<details><summary>Desc.<br/><code>sig</code></summary>` + code fence | `<h5><code>sig</code></h5>` + `<p>Desc.</p>` + `<pre><code>code</code></pre>` |
| `## Available methods`: `### Helper` + `[Source](...)` + `> Desc.` | `<h4 id="helper">Helper</h4>` + `<p><em>Desc.</em></p>` (Source link dropped), with `<hr/>` after the methods table |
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
<h5><code>doIt(string $target): ?string</code></h5>

<p>Do the thing.</p>

<pre><code>Helper::thing()->doIt('alpha');
</code></pre>
````

## Workflow

1. Read `README.md` and note which sections are user-facing. With a `[//]: # (END)` marker, everything after it is dropped. Without one, the conversion stops at `## Contributing` or `## Security`. A README generated by Eddy starts with a stub for each template section, such as "List the modules and libraries that work well with...". Ask the user to fill each stub or delete its section before converting.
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
   - Placeholder text from the README that Eddy generated, such as "Few lines describing your project.".

   Fix each problem in `README.md` or pass the repository URL, then run the converter again. Don't edit the HTML by hand: the next release would undo the edit.
4. Open `.logs/project-page.html` and check that every user-facing section of the README is there, that the first 200 characters of the intro work as the project's summary, that no heading still starts with an emoji and that code shows raw `->` and `&`.
5. Hand over `.logs/project-page.html` as the paste-ready body of the project page: on Drupal.org, edit the project and replace the **Description** with it. It's a fragment, so never wrap it in document markup.

## Common mistakes

| Symptom in the output | Fix |
| --- | --- |
| A section is missing | It's after `## Contributing`, `## Security` or the END marker. Move it before them in the README |
| A section sits at the end in place of its template section | Its README heading matches no row of the template table. Rename it, such as "Setup" to "Installation" |
| The page holds a stub such as "Describe how ... differs" | Fill the README section or delete it |
| The banner links to `OWNER/REPO` or to another project | Pass the repository URL as the third argument |
| A link points at no heading | Fix the anchor in the README, so it works on GitHub too |
| Code shows `-&gt;` or `&amp;` | The README holds escaped code. Write the code as it runs |
| A method shows up as a plain heading | Its summary needs the description, a `<br/>` and then the `<code>` signature |
| Raw Markdown such as `**` in the page | An unclosed marker in the README. Close it or escape it as `\*\*` |
