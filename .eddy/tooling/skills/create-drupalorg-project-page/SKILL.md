---
name: create-drupalorg-project-page
description: Use when writing or updating the body of this extension's Drupal.org project page. Triggers include "update the Drupal.org project page", "drupal.org project page", "project page body" or "project description HTML".
user-invocable: true
---

# Write the Drupal.org project page

Drupal.org starts every new project page from a template: an intro, then 7 sections, each with a question to answer. This skill answers those questions for this extension and writes the result as the HTML body of the page, ready to paste into the project's **Description** on Drupal.org. Drupal.org has no API for editing a project page, so the maintainer pastes it by hand.

The page is for people who are new to Drupal and are deciding whether to install the extension. Write for them: say what problem the extension solves before how it works, and explain every step in a way someone who has never configured a module can follow.

## The template

`references/template-project.html`, next to this file, holds the Drupal.org template: the intro, the 7 `<h3 id="module-project--...">` sections with their questions, and the closing line about additional information. Read it first. The page keeps its sections, their ids and their order, and replaces each question with the answer.

## Workflow

1. **Read the template.** Note the question each section asks.
2. **Read the project.** Start with `README.md`. Where the README is thin or says nothing about a question, read the extension itself:
   - the `.info.yml` file for the name, the description, the dependencies and the supported Drupal versions
   - `*.routing.yml` and `*.links.menu.yml` for the pages it adds, such as a settings form and its path
   - `config/install/`, `config/schema/` and `src/Form/` for what a site builder can configure
   - `*.services.yml`, `src/` and the hooks in `*.module` or `*.theme` for what it does on a site
   - `composer.json` for the libraries it requires
3. **Write each section.** Answer the section's question from what you read, in plain language. Use the README's facts, not its layout: a README section such as "Use case" or "How it works" answers Features, and "Installation" with "Configuration" answer Post-Installation.
   - **Intro**: answer "What solution does this module provide?" in 1 short paragraph. Drupal.org shows its first 200 characters when people browse projects, so those characters have to work alone as the summary: lead with what the extension does and for whom, not with a disclaimer or a badge.
   - **Features**: the basic functionality, what enabling it adds, and when and why someone would use it, with the use cases.
   - **Post-Installation**: what to do after enabling it, such as the configuration page to visit, with its path, or the permissions to grant. Say so when there's nothing to configure.
   - **Additional Requirements**: the modules, libraries and APIs it needs beyond Drupal core, or "None beyond Drupal core".
   - **Recommended modules/libraries**, **Similar projects**, **Supporting this Module** and **Community Documentation**: fill them from the project when it says something about them.
4. **Ask about what the project can't answer.** A project rarely says which projects are similar or how to fund it. For each section you can't fill from the project, ask the maintainer for the answer. Leave a section out only when the maintainer agrees, and never keep the template's question in the page.
5. **Add the rest.** After the 7 sections, add what else a site builder needs to know as `<h3>` sections of their own, such as a limitation or a security note. Leave out what only a contributor needs: local development, coding standards, tests, release steps and badges.
6. **Write the page** to `.logs/project-page.html`. Create `.logs/` if it doesn't exist. Git ignores it.
7. **Check the page** against the checklist below, fix what fails, and check again.
8. **Hand it over.** Tell the maintainer to edit the project on Drupal.org and replace the **Description** with the content of `.logs/project-page.html`. Show the first 200 characters of the intro too. Drupal.org shows them as the summary only while the project's **Summary** field is empty, so tell the maintainer to clear that field, or to paste a summary of 200 characters or less written from the intro.

## Checklist

The Drupal.org input filter strips most markup, and a page that relies on it renders broken. Before you hand the page over, check that it has:

- [ ] No CSS classes, and no `style`, `align`, `width` or `height` attributes.
- [ ] No `<details>` or `<summary>`. Turn a collapsible README section into a heading and its content.
- [ ] No images and no `<div>`.
- [ ] No document markup such as `<html>`, `<head>` or `<body>`. The page is a fragment.
- [ ] No `<h1>` or `<h2>`. The page title is the project name, and the sections are `<h3>`, with `<h4>` below them.
- [ ] The 7 template sections that the page keeps, in the template's order, each with its template id.
- [ ] Code inside `<code>` and `<pre><code>` written verbatim, such as `->` and `&`, never `-&gt;` or `&amp;`. Drupal.org escapes it itself.
- [ ] No Markdown left over, such as `**`, `` ` `` or `](`.
- [ ] Every relative link from the README, such as `docs/setup.md`, resolved to the GitHub repository, such as `https://github.com/OWNER/REPO/blob/HEAD/docs/setup.md`. Take `OWNER/REPO` from `git remote get-url origin`.
- [ ] Every in-page link, such as `href="#module-project--features"`, pointing at an `id` that the page holds.
- [ ] No stub text from the README that Eddy generates: "Few lines describing your project.", "Your first feature as a list item", and the sentences that start "Describe what to do after installing", "List what", "List the modules and libraries", "Describe how", "Link to where people can support" and "Link to walkthroughs".
- [ ] No question from the template left in place of an answer.
- [ ] An intro whose first 200 characters work as the summary on their own.
