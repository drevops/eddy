---
name: create-drupalorg-project-page
description: Use when writing or updating the body of this extension's Drupal.org project page. Triggers include "update the Drupal.org project page", "drupal.org project page", "project page body" or "project description HTML".
user-invocable: true
---

# Write the Drupal.org project page

Drupal.org starts every new project page from a template: an intro, then 7 sections, each with a question to answer. The extension's `README.md` holds the answers, in the structure that the `update-readme` skill writes. This skill copies the README into the template as the HTML body of the page, ready to paste into the project's **Description** on Drupal.org. Drupal.org has no API for editing a project page, so the maintainer pastes it by hand.

The copy is mechanical: the page states only what the README states. When the page needs a fact that the README lacks or gets wrong, fix the README first with `update-readme`, then copy again. That keeps the 2 in step, so the next run never copies an old README back.

## The template

`references/template-project.html`, next to this file, holds the Drupal.org template: the intro, the 7 `<h3 id="module-project--...">` sections with their questions, and the closing line about additional information. Read it first. The page keeps its sections, their ids and their order, and replaces each question with the README's content.

## The section map

Each README part goes into the page part on the same row. A heading may start with an emoji, which the page drops.

| README | Page |
|---|---|
| Logo, `<h1>`, badges and the first `---` | Left out |
| The intro paragraph | The intro, as `<p>`. A screenshot before it is left out |
| `## Features` | **Features**: `<h3 id="module-project--features">Features</h3>` |
| `## Installation` | Left out: Drupal.org shows the Composer command on every project page |
| `## Post-installation` | **Post-Installation**: `<h3 id="module-project--post-installation">Post-Installation</h3>` |
| `## Additional requirements` | **Additional Requirements**: `<h3 id="module-project--additional-requirements">Additional Requirements</h3>` |
| `## Recommended modules` | **Recommended modules/libraries**: `<h3 id="module-project--recommended-libraries">Recommended modules/libraries</h3>` |
| `## Similar projects` | **Similar projects**: `<h3 id="module-project--similar-projects">Similar projects</h3>` |
| `## Supporting this project` | **Supporting this Module**: `<h3 id="module-project--support">Supporting this Module</h3>` |
| `## Community documentation` | **Community Documentation**: `<h3 id="module-project--community-documentation">Community Documentation</h3>` |
| Each other `##` section before Contributing | An `<h3>` of the same name, after the 7 sections, in the README's order |
| `## Contributing` | Left out |
| `## Security` | `<h3>Security</h3>`, after the other sections, without the sentence that links `SECURITY.md`. Left out when nothing else is there |
| The last `---` and the Eddy line | Left out |

A section that reads "None." in the README reads "None." on the page. The page has no closing line about additional information.

## Workflow

1. **Read the template.** Note the id and the heading of each section.
2. **Check the README.** It needs every part of the section map, in its order, and no stub text from the template: "solves a problem for someone", "Your first feature", and the sentences that start "Describe", "List the modules" and "Link to". An extension that shows or stores data from outside the site, such as API responses, user input or remote files, also needs a Security section that says how it handles that data, beyond the `SECURITY.md` line. When any part is missing or holds stub text, stop and follow `vendor/drevops/eddy-tooling/skills/update-readme/SKILL.md` first. When that file isn't there, tell the user that the README needs the `update-readme` skill first, name each part to fill in, and write no page.
3. **Check the code examples.** Compare every code example in the README with the extension's code and its own examples: the class it extends, the constructor, the method signatures, the service arguments and the error handling. When an example is wrong, fix it in the README first and tell the maintainer what changed.
4. **Copy each part** by the section map, converting the Markdown to HTML:
   - A paragraph becomes `<p>`, a list `<ul>` or `<ol>` with `<li>`, and `**text**` becomes `<strong>`.
   - `###` becomes `<h4>`, and `####` becomes `<h5>`.
   - Inline code becomes `<code>`, and a fenced block `<pre><code>`, with the code written verbatim.
   - A table becomes `<table>`, with the header row in `<thead>` and the rest in `<tbody>`.
   - A link becomes `<a href>`. A relative link, such as `docs/setup.md`, becomes a link to the GitHub repository, such as `https://github.com/OWNER/REPO/blob/HEAD/docs/setup.md`. Take `OWNER/REPO` from `git remote get-url origin`.
   - An in-page link, such as `#add-a-report`, points at the `id` of the section it names on the page. Give an `<h4>` an `id` when a link points at it.
5. **Bold the name.** Wrap every mention of the extension's name in the page body in `<strong>`, such as `<strong>Integration Report</strong>`. Leave mentions inside code and links as they are.
6. **Write the page** to `.artifacts/drupalorg-project-page.html`. Create `.artifacts/` if it doesn't exist. Git ignores it.
7. **Check the page** against the checklist below, fix what fails, and check again.
8. **Hand it over.** Tell the maintainer to edit the project on Drupal.org and replace the **Description** with the content of `.artifacts/drupalorg-project-page.html`. Show the first 200 characters of the intro too. Drupal.org shows them as the summary only while the project's **Summary** field is empty, so tell the maintainer to clear that field, or to paste a summary of 200 characters or less written from the intro.

## Checklist

The Drupal.org input filter strips most markup, and a page that relies on it renders broken. Before you hand the page over, check that it has:

- [ ] No CSS classes, and no `style`, `align`, `width` or `height` attributes.
- [ ] No `<details>` or `<summary>`. Turn a collapsible README section into a heading and its content.
- [ ] No images and no `<div>`.
- [ ] No document markup such as `<html>`, `<head>` or `<body>`. The page is a fragment.
- [ ] No `<h1>` or `<h2>`. The page title is the project name, and the sections are `<h3>`, with `<h4>` below them.
- [ ] The 7 template sections, in the template's order, each with its template id.
- [ ] Every fact on the page in the README too, and nothing from the parts that the section map leaves out.
- [ ] The extension's name in `<strong>` everywhere in the page body, apart from code and links.
- [ ] Code inside `<code>` and `<pre><code>` written verbatim, such as `->` and `&`, never `-&gt;` or `&amp;`. Drupal.org escapes it itself.
- [ ] No Markdown left over, such as `**`, `` ` `` or `](`.
- [ ] No relative link left: every link to a file of the repository points at GitHub.
- [ ] Every in-page link, such as `href="#module-project--features"`, pointing at an `id` that the page holds.
- [ ] No question from the template left in place of an answer.
- [ ] An intro whose first 200 characters work as the summary on their own.
