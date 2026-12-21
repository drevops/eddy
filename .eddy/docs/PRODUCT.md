# Product

<!-- impeccable:product-schema 1 -->

This record covers the Eddy documentation site in `.eddy/docs`, published at https://eddy.drevops.com. The product the site explains is Eddy, the template. Every fact in this record comes from the repository: the pages in `content/`, `src/pages/index.js`, `docusaurus.config.js` and `.eddy/CLAUDE.md`. No maintainer interview confirmed them, so each one is an inference from that evidence.

## Platform

web

## Users

- **Maintainers of contributed Drupal modules and themes** deciding whether to start an extension from Eddy or move one onto it. They're PHP developers who know Composer, Drush and Drupal.org. They arrive from GitHub, Drupal.org or a search, with a terminal open beside the browser.
- **Maintainers of an extension that already uses Eddy.** They come back for 1 command, 1 environment variable or 1 CI setting, or to follow an update or the 4.x to 5.x upgrade.
- **Contributors to Eddy itself.** They read the Contributing section: the scaffold tests, the docs workflow and the tooling releases.

## Product Purpose

The site explains what Eddy gives an extension. It walks a maintainer from the install command to a first deployment on Drupal.org. After that, it's the reference for the daily commands, CI, deployment and updates. The site succeeds when a maintainer installs Eddy, builds the local site and gets CI green from the docs alone.

## Positioning

- Eddy is a template for 1 contributed module or theme. A Drupal website starts from Vortex, and the introduction says so.
- The same `eddy-*` commands build, lint and test the extension locally and in CI, so a local pass predicts a CI pass.
- The local site runs on the host's PHP, PHP's built-in webserver and SQLite, with no containers. An optional dev container runs the same build for Codespaces, DevPod and VS Code.
- After CI passes, the deploy workflow mirrors every tested commit and release tag to Drupal.org or another git remote.
- The installer keeps only what the maintainer picks: the extension type, the Drupal majors, the tools, the command wrapper and the dev container. An update renders the new release the same way and 3-way merges only what changed.

## Operating Context

- The site runs on Docusaurus 3. Its pages live in `content/` with 1 topic per page. The home page is a React page in `src/pages/index.js` with its words in lists at the top of the file.
- `CommandTabs` shows every command for 3 setups: Make, Ahoy and no wrapper. The reader's last choice applies across the site and travels in shared links.
- Readers copy commands into a terminal, so commands, paths and variable names are the text they use most.
- The site has local search, light and dark color modes, Mermaid diagrams and animated terminal demos in SVG.
- Every push to `main` updates a Netlify development site, and every pull request gets a preview. A release build goes to GitHub Pages at eddy.drevops.com with the version in its footer.

## Capabilities and Constraints

- The build fails on a broken link, anchor, Markdown link or image. It also fails on a route that 2 pages share.
- `DocumentationTest` checks the pages against the code: the tooling commands, CI jobs, CI toggles, environment variables, Drupal majors and PHP versions.
- CSpell checks the pages in US English.
- The site serves its own fonts and scripts. The 1 exception is Google Analytics on a release build.
- The docs are template-only: `install.php` removes `.eddy` from every generated project.

## Brand Commitments

- The product is Eddy, made by DrevOps. The logo is a drop with a swirl inside, in `static/img/logo.svg`, `logo-dark.svg` and `favicon.svg`.
- The home page uses water as its metaphor. Its sections are a drop, a stream with stops from the installer to Drupal.org, the tools that float along, the projects downstream and the deep end. The doc pages are plain reference.
- The voice is direct and plain: short declarative sentences, digits for numbers and no marketing words.

## Evidence on Hand

- Eddy has been maintained since 2015, has more than 60 releases and is free under GPL-2.0-or-later.
- 5 DrevOps modules start from Eddy: Testmode, Generated Content, Integration Report, Drupal Helpers and Deploy Steps.
- Eddy deploys itself to `drevops/eddy_destination` as a working example.
- `.eddy/assets` holds 4 recorded terminal demos: install, build, lint and test.
- The site has no testimonials, download counts, logos of other organizations or benchmarks. Leave them out of future work until real ones exist.

## Product Principles

- Show the command. A reader who comes for a command finds it in their wrapper before any prose.
- State only what the code does. Pages describe current behavior, and tests hold the facts that drift.
- Keep the reference plain. The home page carries the story, and the doc pages are for scanning.
- Point elsewhere when Eddy isn't the answer, such as Vortex for a website.

## Accessibility & Inclusion

The target is WCAG 2.2 level AA in both color modes, at desktop and phone widths. Axe checks every built page through Playwright. Links in page text are underlined. Animated demos have a pause button and start paused under reduced motion. With reduced motion on, nothing on the home page moves.
