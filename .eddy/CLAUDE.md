# Eddy Maintenance

Maintenance guide for the Eddy template itself.

This file documents how `install.php` prunes the template, how to regenerate the scaffold's own artifacts (animated demo SVGs, the social preview card, snapshot fixtures), how to run its self-tests and how to work on its documentation site. It does **not** apply to consumer projects produced by running `install.php`.

## Layout

- `.eddy/assets/` - Source files for animated SVG demos used in the root `README.md` and the documentation site (`install.svg`, `build.svg`, `lint.svg`, `test.svg`, `claude-install.svg`, `claude-update.svg`) plus the `update-assets.php` generator, the `record-claude.php` recorder of the Claude Code demos and the `svg-term` Node wrappers `svg-term-render.js` and `condense-cast.js`. It also holds the repository's social preview card, `social-preview.png`, and the `social-preview.html` page it's rendered from.
- `.eddy/ci/` - The shell scripts that the `eddy-*` workflows run, the `lib.sh` functions they share, and their bats tests in `.eddy/ci/tests/`. See [CI scripts](#ci-scripts).
- `.eddy/devcontainer/` - The `Dockerfile` of the `ghcr.io/drevops/eddy-devcontainer-php<version>` images that the `.devcontainer/devcontainer.json` of a project names, and the `goss.yaml` that tests them. See [Dev container](#dev-container).
- `.eddy/docs/` - The Docusaurus documentation site, with its pages in `.eddy/docs/content/`. It's the home of the user-facing docs: `README.md` and `CONTRIBUTING.md` only point into it. See [Documentation site](#documentation-site).
- `.eddy/installer/` - The source of `install.php`, the installer that turns a copy of the template into a project, and `verify-release.php`, which `.github/workflows/eddy-release.yml` runs to check the signed checksums of a release. Box builds the installer into the git-ignored `build/install.php`. Its PHPUnit suite lives in `tests/`, with the snapshots of the generated projects under `tests/Fixtures/install/`. See [Installer source](#installer-source) and [Installer releases](#installer-releases).
- `.eddy/tests/` - PHPUnit suite that validates the scaffold itself: the tooling commands in `.eddy/tooling/src/` with their installer `scripts/eddy-tooling`, the command wrappers, the workflows, the docs, and the projects that the built `install.php` generates, which it builds, lints and tests.
- `.eddy/tooling/` - Source of the `drevops/eddy-tooling` Composer package (the `eddy-*` commands). `scripts/eddy-tooling` installs it into `vendor/` as a symlink in this repository, and `eddy-mirror-tooling.yml` mirrors it to the read-only `drevops/eddy-tooling` repository on every push to `main` and to a branch whose name contains `eddy-tooling`. A manual run of the same workflow creates every release on the mirror, with notes from the `create-eddy-tooling-release-notes` skill - see `.eddy/docs/content/contributing/tooling-releases.mdx`.
- `.eddy/skills/` - Claude Code skills that `install.php` removes with the rest of `.eddy/`:
  - `update-consumer-eddy/` - a redirect to `.eddy/tooling/skills/update-consumer-eddy/SKILL.md`, for projects whose `AGENTS.md` still downloads this path from `main`. Eddy 5.6 removes it.
  - `create-eddy-tooling-release-notes/` - writes the notes of a `drevops/eddy-tooling` release from what each commit changed in `.eddy/tooling/`, grouped by the effect on projects, and replaces the release's default notes with them, keeping the provenance lines of the workflow. Claude Code discovers skills in `.claude/skills/` only, so when asked for tooling release notes, read `.eddy/skills/create-eddy-tooling-release-notes/SKILL.md` and follow it.
  - `prepare-eddy-release/` - opens the pull request that comes before an Eddy release tag: it writes the notes of the latest `drevops/eddy-tooling` release through `create-eddy-tooling-release-notes`, raises the constraint to that release, updates the dependencies of `.eddy/tooling/assets/composer.dev.json` and `.eddy/tooling/assets/package.json`, and pins the dev container image to the released images of the version. When asked to prepare a release, read `.eddy/skills/prepare-eddy-release/SKILL.md` and follow it.
- `.eddy/tooling/skills/` - the agent skills that the tooling ships to projects: `update-readme/`, which fills in a project's README in the structure of the Drupal.org project page template, `create-drupalorg-project-page/`, which copies that README into the template in `references/template-project.html`, and `update-consumer-eddy/`, which merges a new release into a project and runs the other 2. `README.dist.md`, the section map of `create-drupalorg-project-page` and the structure table of `update-readme` name the same README sections in the same order, and `ToolingSkillsTest` fails until they agree. Each skill keeps a `claude plugin eval` suite in `evals/`, with the `.claude-plugin/plugin.json` that lets the runner load the skill. The `update-consumer-eddy` cases update a project that `evals/fixtures/project.sh` generates from an older release, so they need the network. `.eddy/tooling/.gitattributes` keeps both out of the package, which `ToolingSkillsTest` checks on a `git archive` of `.eddy/tooling`, the way GitHub builds the download that Composer installs. The maintainer runs the suites by hand, as `.eddy/docs/content/contributing/scaffold-tests.mdx` shows. Nothing copies them: the "Agent skills" section of `AGENTS.md` points agents at `vendor/drevops/eddy-tooling/skills/<name>/SKILL.md`, so a skill follows the project's tooling release. A project without the skill in its tooling, or without the agent files, downloads the update skill with the commands in `.eddy/docs/content/updating/README.mdx`, and `DocumentationTest` fails until that page, the upgrade guide and the redirect name its path on `main`. The skill keeps a copy of the release's verified installer for its GitHub step, which runs the `github` command with the `release_environment` setting, and `DocumentationTest` fails when a setting it names isn't in `GithubPrompts::options()`. Describe each step of the update skill by what the project holds, such as a file or what the installer's `--help` lists, never by an Eddy version: the skill runs against every release, and a version range goes stale with the next one. `ToolingSkillsTest` checks the layout of each skill.
- `.claude/skills/` - tracks no file. `install.php` leaves it in place for a project's own skills, so a skill added there would ship to every generated project. A new skill for maintaining the scaffold goes into `.eddy/skills/`: `InstallHelpersTest` fails while git tracks anything in `.claude/skills/`.

## Installer source

`install.php` ships and runs as 1 file, a PHAR that [Box](https://github.com/box-project/box) builds from the source in `.eddy/installer/`:

- `bin/installer.php` is the entry script. It holds the shebang, the file docblock, the `require` of `vendor/autoload.php` and the call to `Installer::run()`.
- `src/` holds the classes of the `DrevOps\Eddy\Installer` namespace, 1 per file. This guide names a method by its class without the namespace, such as `ExtensionStep::processInternal()`:
  - `Installer` asks the questions and runs the flow. `InstallSettings` holds the answers as typed properties, and `Installation` checks them and lists the steps.
  - `Step/` holds 1 class per step of the installation. Each implements `StepInterface`: `label()` names the step in the flow, and `run()` takes the `InstallSettings` and returns the message of the finished step.
  - `Options/` holds the choices of the prompts, such as `Tools` and `DrupalVersions`.
  - `Github/` holds the repository setup. `Client` sends the requests, `GithubSetup` runs the settings and `Plan` collects the lines of a dry run.
  - `Template/` holds the download and the edits of the template's files, `Workflow/` reads and writes the workflows, `Config/` edits `renovate.json` and `.claude/settings.json`, and `Utils/` holds the helpers that know nothing about Eddy.
- `composer.json` autoloads `src/` through PSR-4, so a new class needs no registration. It also requires Prompty from Packagist (see [Template version](#template-version)).
- `box.json` configures the build. Box itself comes from `vendor-bin/box/`, which `composer build` installs from its own committed lock. The build bundles Prompty and `src/` only, and needs no development package, so the release and the dev site install with `--no-dev`.

`composer --working-dir=.eddy/tests build-installer` runs `composer install` and `composer build` in `.eddy/installer/`, and writes `.eddy/installer/build/install.php`. `.eddy/installer/.gitignore` ignores `build/`, so the repository holds no build. `box.json` pins the `alias` and the `timestamp` of the PHAR, so 2 builds of the same commit are byte-identical.

Run the build, never the source: from the source, `Installer::file()` names `bin/installer.php`, the file that "Remove this script" deletes. In the build, it names the PHAR. PHP can't read a class from a deleted PHAR, so `Installer::install()` loads every class of `src/` before the steps run, and `InstallTest::testInstallDownloadGithubAfterRemoval()` runs the GitHub setup after the removal. The installer has its own PHPCS, PHPStan and Rector configuration, which cover `bin/`, `src/`, `tests/` and `verify-release.php`. Its unit tests call the classes, and its functional tests copy the build into the root of a copy of the template and run it. `.eddy/tests/composer.json` autoloads `src/` too, so those tests call the classes without the autoloader of the installer, which would put its own PHPUnit ahead of the one that runs the suite. They can't call a class that uses Prompty. Build again after a source change, or the functional tests run the old code.

## Template markers

Besides renaming files and replacing placeholders, `install.php` deletes whatever the answers to its prompts rule out: a Drupal major you didn't select, a tool you unchecked, a command wrapper you dropped, the example module's own files in a theme. Whole files go by name, such as `phpstan.neon` when PHPStan goes. Lines inside the files that stay go through marker blocks.

A block opens with a line holding `#;< TOKEN` and closes with a line holding `#;> TOKEN`, and each marker line uses whatever comment syntax keeps its file valid:

| File                                                                         | Marker line          |
|------------------------------------------------------------------------------|----------------------|
| YAML, NEON, `.gitattributes`, `.editorconfig`, shell code blocks in Markdown | `#;< TOKEN`          |
| Makefile recipe                                                              | `@#;< TOKEN`         |
| Markdown and XML                                                             | `<!-- #;< TOKEN -->` |
| PHP                                                                          | `// #;< TOKEN`       |

In a Makefile recipe the `@` stops `make` from echoing the line, and the shell then reads it as a comment.

For each token it strips, `Files::removeBlocks()` deletes every block of that token, markers included, from every text file in the project. It walks the whole tree apart from `.git`, `.idea`, `.chromedriver`, `vendor` and `node_modules`, the template-only paths of `Files::scaffoldPaths()`, such as `.eddy`, the paths the root `.gitignore` ignores and everything in `.claude` except `settings.json`, so a block works in any other file you put it in. Leaving `.eddy` out keeps each of the dozens of passes to the few dozen files a project keeps, rather than the hundreds of fixtures, docs and tests of the scaffold. The marker-line cleanup and the replacements walk the same files. Once the pruning is done, `Files::removeMarkerLines()` deletes every remaining line that contains `#;`, which clears the markers of the blocks that stayed.

The installer's code spells out the marker syntax, and it sits in `.eddy`, so no pass touches it. `Filesystem::removeDir()` removes the rest of `.eddy` and keeps the running installer, which `CleanupStep::removeInstaller()` removes last unless "Remove this script" is answered no. Windows keeps the name of a running script until the process ends, so `CleanupStep::removeInstaller()` moves it to the project root before it deletes it and its emptied directories.

Neither leaves a run of blank lines behind. When the lines they delete sit between 2 blank lines, 1 of the 2 goes with them, and at the start or the end of a file, the blank line next to them goes. A block can keep a blank line on each side, or hold 1 of them the way the `DRUPAL_<major>` blocks in `test.yml` do. `Files::removeLinesStartingWith()`, which deletes the template-only lines of `.gitattributes`, works the same way. `InstallProcessTest` checks every generated file for a run of blank lines, and for a blank line at the start or the end, across the command wrapper, Drupal major and tool selections.

| Token                                               | Stripped when                                |
|-----------------------------------------------------|----------------------------------------------|
| `DRUPAL_<major>`, such as `DRUPAL_11`               | The major isn't selected                     |
| `EXTENSION_MODULE`, `EXTENSION_THEME`               | The extension is of the other type           |
| `DEV_<TOOL>`, a `token` of `Tools::specs()`         | The tool isn't selected                      |
| `DEV_NODEJS_LINT`                                   | Neither ESLint nor Stylelint is selected     |
| `DEV_LINT`                                          | No linter and no CSpell is selected          |
| `DEV_NPM`                                           | No tool from `Tools::npm()` is selected      |
| `DEV_AHOY`, `DEV_MAKEFILE`                          | That command wrapper isn't selected          |
| `DEV_DEVCONTAINER`                                  | "Add a dev container" is answered no         |
| `DEV_AGENTS`                                        | "Keep AI agent files" is answered no         |
| `DEV_COMMAND_WRAPPER`                               | No command wrapper is selected               |
| `DEV_NO_COMMAND_WRAPPER`                            | At least 1 command wrapper is selected       |
| `DEV_NO_RELEASE_DRAFTER`                            | Release Drafter is selected                  |
| `META`                                              | Always, since it wraps scaffold-only content |

Dropping PHPUnit drops FunctionalJavascript with it, since those tests run on PHPUnit. Dropping every tool in `Tools::npm()` (ESLint, Stylelint, CSpell and Jest) strips the `DEV_NPM` blocks, since nothing runs npm any more.

A file with a `DRUPAL_<major>` block holds one for every major, so the template has no file of a single major. A configuration that only 1 major needs, such as a PHPUnit configuration, goes in the tooling as `<name>.d<major>.<ext>`, which `eddy-assemble` uses in place of `<name>.<ext>` in a build of that major. The npm files are the exception: `tool_config_files()` places `package.json` and `package-lock.json` as a pair, with no versioned form.

The example extension is a module, and a theme keeps only what isn't specific to a module. A line that only one type has sits in an `EXTENSION_MODULE` or `EXTENSION_THEME` block: the `dependencies` of `your_extension.info.yml` are the module's, its `base theme` and `libraries` keys are the theme's, and so are their notes in `AGENTS.md`. A file that only one type uses goes in the `files` of that type's entry in `ExtensionTypes::specs()`, and `ExtensionStep::removeTypes()` deletes it from the other type by its template name, before `ExtensionStep::processInternal()` renames the files, along with each directory that leaves empty:

- The module's are the `.module`, `.install`, routing, services and menu links files, the service class, the settings form, its configuration schema and the Unit, Kernel and Functional tests that cover them. The tooling's `phpunit.xml` includes the `.module` and `.install` files of `web/modules/custom` in the coverage source, and the Kernel tests call the hooks in them, since the Functional test runs them in the webserver's process, where pcov collects nothing.
- The theme's are `your_extension.theme`, which adds the load time element that the module adds from `hook_page_bottom()`, and the Unit test that calls its hook. The `.theme` file is also what gives the PHPUnit coverage source a file in a theme: PHPUnit writes no coverage report when the source matches nothing, so the tooling's `phpunit.xml` includes the `.theme` files of `web/themes/custom`.

A theme keeps the CSS, JavaScript and Jest test, and the FunctionalJavascript base class and smoke test, which `ExtensionStep::processTypeText()` points at the theme (see [Text rendered from the answers](#text-rendered-from-the-answers)).

`ExtensionStep::processInternal()` renames the files named after the example extension, `your_extension` or `YourExtension`, from a list, so a new file of that kind needs a `rename()` line there. `InstallProcessTest` fails while any path of a generated project still holds either name.

Every tool configuration names only the custom directory of the extension's type. Each line that names `web/modules/custom` or `web/themes/custom` sits in the matching `EXTENSION_<TYPE>` block, in the tooling's `phpcs.xml`, `phpstan.neon`, `rector.php`, `.twig-cs-fixer.php` and `phpunit.xml`, and `render_tool_config()` in `.eddy/tooling/src/helpers.php` renders the lines of `package.json` and `jest.config.js` that list both. ESLint walks no symlinked directory, and `cmd.exe` expands no glob, so in the build the ESLint scripts of `package.json` name each item that `eddy-assemble` links, from `extension_items()`. A shell runs the scripts, so they fall back to the glob when the machine name or any item name holds a character outside letters, digits, `.`, `_` and `-`. An ejected `package.json` keeps the `web/<type>/custom/*/*` glob, which only a POSIX shell expands. So the build's other custom directory, which `eddy-assemble` still creates, never reaches a linter or a test suite, and a custom extension of the other type that `suggest` installs there is neither linted nor tested. An extension that a project bundles inside its own, such as a module in a theme's `modules/`, is linted with it, since it sits under the extension's directory. The tooling's `phpunit.xml` and `jest.config.js` also run the tests of each extension in the extension's `modules/` and `themes/`, and `phpunit.xml` counts the `.module`, `.install` and `.theme` files of both types toward coverage. Its test suite paths all hold a `*`, because PHPUnit fails a run on a missing test directory only when the path has no glob, and `PhpunitBundledExtensionsTest` guards both rules. Enabling a bundled extension on the site is a manual step, which `.eddy/docs/content/development/bundled-extensions.mdx` documents and `GeneratedProjectTest` exercises.

The CSpell word list lives in the tooling, as `.eddy/tooling/assets/.cspell-project-words.txt`, and covers the words of every tool. `.cspell.json` loads it as the `project-words` dictionary, under the name and path that the CSpell job of gitlab_templates reads, so Drupal.org CI accepts the same words once a project ejects the file. `ToolingDefaultsTest` fails until the file is lowercase, unique and in byte order, the form of the job's `_cspell_updated_project_words.txt` artifact.

A JSON file holds no markers, so `RenovateConfig::removeManager()` edits `renovate.json` as JSON: for `npm` in every project, since the tooling supplies the npm files, for `devcontainer` when the project has no dev container, and for `dockerfile` in every project, through `RenovateConfig::removeEddyManagers()`. It removes the manager from `enabledManagers` and from the `matchManagers` of each package rule, and removes a rule that matched only that manager. A `custom.<type>` manager also takes the `customManagers` entries of that type. It removes the `lockFileMaintenance` block only when every manager left is in its list of managers without a lock file, which holds `custom.regex`, `devcontainer`, `dockerfile` and `github-actions`, so a manager with a lock file, such as Composer, keeps the block. A manager without a lock file that the template turns on goes in that list. The function writes each list of scalars back on 1 line, as the template does, so the file loses only the npm lines and the update skill's diff of the file shows nothing else in a project. Keep that layout in `renovate.json`: `InstallHelpersTest` fails when the file doesn't come back byte for byte from a read and a write.

`RenovateConfig::removeEddyManagers()` then calls `RenovateConfig::scopeRegexManagers()`, which cuts the regex custom managers down to what reads a file of the project. Each entry keeps the match strings that match a project file of its `managerFilePatterns`, and the patterns of the files they match. An entry left with nothing goes, and a `custom.regex` package rule goes when no entry left reads any of its `matchDepNames`, such as the rule of the Node.js release keys. A project with Audit keeps the `audit.yml` pattern and the `*_IMAGE:` match string, so Renovate updates its Semgrep image. Without Audit, no entry is left, and `RenovateConfig::removeManager()` removes `custom.regex`. So a `# renovate:` comment in a shipped file needs no installer change, as long as it sits outside a `META` block and a match string of `renovate.json` reads it.

`.claude/settings.json` holds no markers either, and it allows each `ahoy` and `make` command by name. `ClaudeSettings::trimCommandWrappers()` removes the permissions of a command wrapper that isn't selected. `ToolsStep::removeTools()` removes the permissions of the commands in the `commands` of each removed tool's `Tools::specs()` entry, through `ClaudeSettings::removeCommands()`. `InstallHelpersTest` fails until those `commands` match the commands that the tool's blocks define in `.ahoy.yml`, aliases included, and add to `TARGETS` in the `Makefile`.

The "Automerge Renovate updates" prompt shows only when Renovate is kept, and defaults to yes. With no, `ToolsStep::run()` calls `RenovateConfig::setAutomerge()`, which writes `"automerge": false` at the top level of `renovate.json` the same way, so only that line changes. The `automerge` of `lockFileMaintenance` and of the runtime dependencies rule stay `false` either way, and `RenovateConfigTest` pins them. So does the `automerge` of the rule that groups the actions of `deploy.yml` and `draft-release-notes.yml` on `deps/deploy`: no pull request runs those workflows, so no check covers a new action digest before the merge hands it `DEPLOY_SSH_KEY` or a write token. A separate group keeps the rest of `deps/all` automerging, since Renovate automerges a group only when every update in it does. `RenovateConfigTest` fails while a shipped workflow without a `pull_request` trigger is outside that rule.

Blocks of different tokens can nest, because `install.php` strips 1 token at a time: a `DEV_FUNCTIONAL_JAVASCRIPT` block inside a `DEV_MAKEFILE` block goes when either token is stripped.

### Rules for a block

A broken block fails quietly. Every file stays valid, and `composer update-snapshots` records the broken output as the new baseline, so these rules matter more than they look:

- **Give each marker a line of its own.** `Files::removeMarkerLines()` deletes any line containing `#;`, so content that shares a line with a marker never reaches a generated project, and neither does a `#;` in ordinary content.
- **Close a block before you open the same token again.** `Files::removeBlocks()` skips a file that has no `#;> TOKEN` at all, so an unclosed block there ships in full. In a file that does close the token somewhere, the unclosed block runs on to the next `#;> TOKEN` or the end of the file and takes everything in between with it.
- **Use a token `install.php` strips.** A misspelled or unknown token is never stripped, so its block ships in every generated project, minus the marker lines.
- **Don't start a token with another token's name.** Markers match as substrings, so stripping `DEV_PHPCS` would also strip a `DEV_PHPCS_FIXER` block.
- **Wrap a new Drupal major everywhere the other majors are wrapped.** A selected major keeps only the blocks that exist for it, so a missing one leaves a gap, such as a project with Drupal 13 CI jobs but no Drupal 13 badge. A configuration that only 1 major needs goes in the tooling instead of a block.

`TemplateMarkersTest` checks all 5 rules across the template.

### Text rendered from the answers

A block removes whole lines, so it can't trim a line that names several options. It can't keep a line that any of several options needs either, because a line inside nested blocks goes as soon as 1 of their tokens is stripped. `install.php` renders those lines instead. The template holds the text for every option, and `install.php` replaces it with the same function's text for the selected options:

- `DrupalVersions::coreVersionRequirement()` renders `core_version_requirement` in `your_extension.info.yml` from the constraints in `DrupalVersions::constraints()`, such as `^11.4 || ^12` for Drupal 11 and 12.
- `DrupalVersions::phpBadges()` renders the PHP badges in `README.dist.md`, 1 for each PHP version that a selected major supports in `DrupalVersions::phpVersions()`. Drupal 12 alone keeps only the PHP 8.5 badge.
- `CommandWrappers::text()` renders "`make` or `ahoy`", and "`make build` or `ahoy build`" for the `build`, `info`, `lint` and `test` commands. Ahoy alone turns them into "`ahoy`" and "`ahoy build`", and the Ahoy prerequisite in `CONTRIBUTING.md` loses its "optional, as an alternative to `make`" note. Without a wrapper, these phrases sit in `DEV_COMMAND_WRAPPER` blocks, and "The command wrappers and CI run it" in `AGENTS.md` becomes "CI runs it".
- `ExtensionStep::processTypeText()` renders where the extension sits in the build. A module's `CONTRIBUTING.md` drops the "(`web/themes/custom/` for a theme)" note, a theme's shows its example test paths under `web/themes/custom/`, and the symlink note in `AGENTS.md` names only the directory of the extension's type. A theme can't be enabled as a module, so in its FunctionalJavascript base class the `$defaultTheme = 'stark'` and `$modules` declarations become a `$defaultTheme` that names the theme.
- A tool's `replacements` in `Tools::specs()` map text that a block can't remove to the same text without the tool, and `ToolsStep::removeTools()` applies them when the tool goes. Without FunctionalJavascript, the `info` lines in `AGENTS.md` stop naming the WebDriver port and a theme's test notes there name only its Unit test. The `reset` note in `CONTRIBUTING.md` stops naming the browser, and the `test` recipe in the `Makefile` stops exporting the port. The export opens a backslash-continued recipe line there, so a closing marker after it would become part of the shell command.
- `ToolsStep::qualityToolsNote()` renders the `AGENTS.md` note on the quality tools that run in `build/`. It names PHP while PHPCS, PHPStan, Rector, Twig CS Fixer or Composer Normalize is selected and JavaScript while ESLint or Stylelint is, and the note goes when neither is. CSpell runs from the project root and has a note of its own.
- Without any tool from `Tools::npm()`, `ToolsStep::removeNpm()` drops npm from the commands that the `DEBUG` note in `AGENTS.md` names, since the build runs no npm step.

A replacement finds nothing once the template text drifts from the every-option rendering, and the text then ships unrendered. `InstallProcessTest` renders each one for every selection, so it fails when a template edit breaks a replacement. A new phrase that names both wrappers needs its command added to `CommandWrapperStep::processText()`.

### Adding a Drupal major

1. In `.eddy/installer/src/`, add the major to `DrupalVersions::options()` and to the `INSTALL_DRUPAL_VERSION` entry of `Installer::printHelp()`, list the PHP versions it supports in `DrupalVersions::phpVersions()`, and add its `core_version_requirement` constraint to `DrupalVersions::constraints()`. The constraint starts at the major's lowest release with security support.
2. Add a `DRUPAL_<major>` block wherever the existing majors have one. `git grep -n '#;< DRUPAL_'` lists them: today that's the `lint` and `test` matrices in `.github/workflows/test.yml`, the badges in `README.dist.md`, the matrix list in `AGENTS.md` and the PHP prerequisites in `CONTRIBUTING.dist.md`. The `test` jobs run the lowest and the highest of the major's PHP versions, its `AGENTS.md` line states that range and its `CONTRIBUTING.dist.md` line names the lowest. `InstallHelpersTest` fails until all 4 agree. The `legacy` job builds the lowest version of the major's constraint.
3. Add the major's constraint to `core_version_requirement` in `your_extension.info.yml`. A PHP version that no other major supports also needs its badge among the PHP badges in `README.dist.md`, in ascending order. It also needs a dev container image (see [Dev container](#dev-container)). A PHPUnit configuration of the major's own goes into `.eddy/tooling/assets/` as `phpunit.d<major>.xml` and into the PHPUnit config list of `VariableNamesTest`.
4. To have the major start checked, add it to `DrupalVersions::defaults()` and update the defaults that `Installer::printHelp()` and the documentation name: the questions table in `.eddy/docs/content/installation.mdx` and the default in `.eddy/docs/content/development/drupal-versions.mdx`. Then set `DRUPAL_STABLE_MAJOR` in `.eddy/tooling/src/helpers.php` to the highest major `DrupalVersions::defaults()` returns: `InstallHelpersTest` fails until they agree. That constant also caps the build default of every project, because `default_drupal_version()` picks the highest major of the extension's `core_version_requirement` up to it. Add a major to `DrupalVersions::defaults()` only once it has a stable release.
5. Review `.eddy/tooling/src/eddy-assemble`. It picks the PHPUnit constraint and how core installs by major, and it uses `phpunit.d<major>.xml` in place of `phpunit.xml` when that file exists.
6. Update the documentation where it lists the majors: the badges and the feature list in `README.md`, the feature list in `.eddy/docs/content/README.mdx`, the job tables and the job count above them in `.eddy/docs/content/continuous-integration/README.mdx`, the table in `.eddy/docs/content/continuous-integration/branch-protection.mdx`, and `DRUPAL_MAJORS` in `.eddy/docs/src/pages/index.js`, with `PHP_VERSIONS` there too when the lowest or highest PHP version of the major is new to the list. `DocumentationTest` fails until those tables list every job of `test.yml` and the 2 home page lists match `install.php`. `git grep -n 'Drupal 12' -- .eddy/docs/content` finds the other pages that name the majors.
7. Update the expected majors in `InstallHelpersTest` and the Drupal data providers in `InstallProcessTest`, add a `d<major>_only` dataset to `InstallTest`, then regenerate the snapshot fixtures.

### Adding a development tool

1. In `.eddy/installer/src/`, add the tool to `Tools::options()` and to the `INSTALL_TOOLS` entry of `Installer::printHelp()`.
2. Give it a `Tools::specs()` entry: its `DEV_<TOOL>` token plus the files and directories that go with it, and the `ahoy` and `make` commands it adds in `commands`. Each command it adds needs its `Bash(ahoy <command>)` and `Bash(make <command>)` permissions in `.claude/settings.json`. Its packages go into `.eddy/tooling/assets/composer.dev.json`, and its configuration file into `.eddy/tooling/assets/` and `TOOL_CONFIG_FILES` in `.eddy/tooling/src/helpers.php` (see [Tool defaults](#tool-defaults)). Text that names the tool among other items goes in its `replacements`. The words it adds, such as the vendors of its packages, go in `.eddy/tooling/assets/.cspell-project-words.txt`. A tool that runs on npm goes in `Tools::npm()`, and its packages and scripts go into `.eddy/tooling/assets/package.json`.
3. Wrap every line you add for the tool in a `DEV_<TOOL>` block, wherever it lands: the command wrappers, `.github/workflows/test.yml`, configuration files such as `.gitattributes` and `.editorconfig`, and the docs in `AGENTS.md`, `README.dist.md` and `CONTRIBUTING.dist.md`. A `CI_IS_<TOOL>_RUNNER` flag in `test.yml` belongs inside the block too, and `CiRunnerVariablesTest` checks it's there. A commented-out `export-ignore` line in `.gitattributes` also needs an `Files::uncommentLine()` call in `ExtensionStep::processInternal()`, or it ships commented out. The line of a file that a new project doesn't have, such as a file of `.eddy/tooling/assets/`, goes under the comment that opens the second group. `InstallProcessTest` fails until the lines before that comment name files a project has, and the lines under it cover every file of `.eddy/tooling/assets/`.
4. If the tool runs through the shared `npm run lint` step, add it to the list in `ToolsStep::removeTools()` that strips `DEV_NODEJS_LINT`. A PHP tool that the `lint` command runs in `build/` goes in the `$php_lint` list of `ToolsStep::removeTools()` instead. These 2 lists decide which languages the `AGENTS.md` note on the quality tools names.
5. Document it: the feature lists in `README.md` and `.eddy/docs/content/README.mdx`, the `TOOLS` list of the home page in `.eddy/docs/src/pages/index.js` and the text of the stop in its `STATIONS` that runs the tool, such as the linters of the coding standards stop, the tools table in `.eddy/docs/content/development/coding-standards.mdx`, the Tools row in `.eddy/docs/content/installation.mdx`, and the ignore-failure table in `.eddy/docs/content/continuous-integration/configuration.mdx` when its CI step has a `CI_<TOOL>_IGNORE_FAILURE` variable. `DocumentationTest` fails until that table lists every toggle of `test.yml`.
6. Add the tool to `dataProviderProcessRemovesTools()` and `dataProviderProcessRemovesGitattributes()` in `InstallProcessTest`. In `InstallTest`, add it to `defaultAnswers()` and to every `tools` answer other than the empty one of `no_tools`, and add a `no_<tool>` dataset, then regenerate the snapshot fixtures.

## Agent files

"Keep AI agent files" defaults to yes. With no, `AgentsStep::run()` removes `AGENTS.md`, `CLAUDE.md`, `.claude/settings.json` and the `DEV_AGENTS` block of `.gitattributes`, and removes `.claude/` when nothing else is in it. It's the first step of `Installation::steps()`, so the later steps find no `AGENTS.md` to render and no `.claude/settings.json` to trim. The `.claude` rules of `.gitignore` stay, since they keep a contributor's local Claude Code files out of git. The update skill reads the answer from whether `AGENTS.md` exists, so an update never brings the files back.

## Dev container

"Add a dev container" defaults to no. With yes, a project keeps `.devcontainer/devcontainer.json`, the `devcontainer` manager of `renovate.json`, its `.gitattributes` line and the `DEV_DEVCONTAINER` blocks. With no, `DevcontainerStep::run()` removes all 4. It runs before `ExtensionStep::run()`, since `ExtensionStep::processInternal()` deletes the marker lines of the blocks that stay. The file is JSON with comments, which the dev container spec allows, so its blocks use `// #;< TOKEN` lines, each comment on a line of its own. The image installs Ahoy, so the file has no features: a feature installs its tool each time a container is created, and the release feature calls the GitHub API, which rate-limits a shared IP.

The template names the PHP 8.3 image at a release tag, such as `ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0`, never `canary`, which moves on every push to `main`. A minor or major version releases images of its own before its tag, so the `prepare-eddy-release` skill sets the tag to the version being released and pins the digest of that image. A patch version keeps the images of an earlier release of its minor while `.eddy/devcontainer/` matches them, so the skill leaves the image as it is. `DevcontainerTest` fails while the template names anything but a release. `DevcontainerStep::replaceImage()` renders it through `DrupalVersions::devcontainerImage()`: the image of the lowest PHP version that the selected majors support in `DrupalVersions::phpVersions()`, which the `test-php-min-*` jobs run. Every project keeps the template's tag, whatever its template version, since a patch release has no images of its own. A digest that Renovate pins on the template's tag belongs to the PHP 8.3 image, so the rendered image drops it. The PHP version sits in the image name, so Renovate never moves a project to another one.

`.eddy/devcontainer/Dockerfile` builds every image from 1 definition. It holds 1 digest-pinned `FROM mcr.microsoft.com/devcontainers/php:<php>-trixie` stage for each PHP version, and the `PHP_VERSION` build argument picks the stage. Trixie, because Drupal 12 needs SQLite 3.45 or later. Each versioned step has a `# renovate:` comment, which the regex custom manager of `renovate.json` reads, and the `dockerfile` manager updates the stage digests. A step that pins the checksum of a release asset puts a `sha256=` line right after its `RUN version=` line and uses the `github-release-attachments` datasource, so Renovate updates the checksum with the version. That datasource looks the release up by its tag, so the version is the tag as published, such as `v3.0.2` for Ahoy. A workflow pins a checksum the same way, as a `*_SHA256:` line right after its `*_VERSION:` line, and an image for `docker run` as a `*_IMAGE:` line with a tag and a digest. The commit of the Node.js release keys has a second regex manager, which follows the `main` branch of `nodejs/release-keys`, and a package rule keeps its updates out of automerge. Each step removes what it downloads in its own layer. `cloudflared` comes from Cloudflare's signed apt repository, which serves only its latest release, so it has no pinned version. `goss.yaml` tests a container of the image: the PHP version, the extensions, Xdebug turned off, no memory limit, `PHP_INI_DIR` kept under `sudo`, the English locales with `LC_ALL` unset, `LC_ALL` for any other locale, `WEBSERVER_HOST`, Node.js, the tools on `PATH` and a headless Chromium WebDriver session.

`.github/workflows/eddy-publish-devcontainer.yml` runs on a push to `main`, a pull request and a manual run. Its `eddy-publish-devcontainer-check-version` job runs first: on a manual run with a `version`, it stops unless the run is on `main` and no published Eddy release has the version, and it works out whether the version takes `latest`. The tag alone doesn't block it, so after `eddy-release.yml` stops on missing images, they can be released under the pushed tag and the release re-run. Then the workflow lints the `Dockerfile` with Hadolint, builds the image of every PHP version on an amd64 and an arm64 runner and tests it with `dgoss`. Each leg tags its build with the tag that the template names, so a project generated from the checkout starts that build. On the amd64 legs of PHP 8.3 and 8.5, `DevcontainerProjectTest` generates a module with the dev container. It starts the module with the Dev Containers CLI from the image of the leg, then builds, lints and tests it inside, with SDC Devel validating a component through `make lint-sdc`. A push to `main` or a manual run on `main` with a `version` pushes each leg by digest. Then `eddy-publish-devcontainer-push-image` joins the 2 architectures under the tags of the run and attests the manifest. A push to `main` tags `canary`. A manual run tags the version, and its push job runs in the `devcontainer-release` environment, whose required reviewer approves every image release. After the approval, the push job checks again that no Eddy release has published the version, and adds `latest` only when the version is also newer than every version tag in the registry. Release runs tag each image one after another, under a job concurrency group per PHP version. The build legs keep their digest artifacts for 30 days on a release run, as long as GitHub holds an approval. A pull request, and a manual run without a version, push nothing. A tag push doesn't start the workflow. The legs push with `provenance` and `sbom` off, and the attestation stays in GitHub's attestation store, so each published image is only its index and 1 manifest per architecture, and the packages hold no tags other than `canary`, `latest` and the versions. The packages `ghcr.io/drevops/eddy-devcontainer-php<version>` must be public for projects to pull them.

`DevcontainerTest` checks each file against the files it has to agree with:

- The image against `test.yml`
- The forwarded ports against the defaults of `find_free_port()`
- The build volume, and no features for any command wrapper
- The `php` matrices of the build and publish jobs, the `PHP_VERSIONS` of the image check in `eddy-release.yml` and the `Dockerfile` stages against `DrupalVersions::phpVersions()`
- The triggers, the version check and the `devcontainer-release` environment of the image release, and the image check of `eddy-release.yml` before the installer is built, which runs `check-devcontainer-tag.sh` and `check-devcontainer-images.sh`
- A project test leg for every image that a project can name
- The labels and annotations of the workflow against the labels of the `Dockerfile`
- The Node.js major of the image against `test.yml`
- No `remoteEnv` in the file, and the locales that the `Dockerfile` generates against the ones that `goss.yaml` checks
- Every `# renovate:` comment against the regex custom manager, and every pinned checksum and `docker run` image digest against a version that the manager reads
- The Node.js release keys commit against its own regex manager
- The file against the dev container schema in `.eddy/tests/fixtures/devcontainer/`

A new PHP version that a major supports needs a stage in the `Dockerfile`, an entry in the `php` matrix of both jobs of the workflow and an entry in the `PHP_VERSIONS` of the image check in `eddy-release.yml`. When it becomes the lowest PHP version of a major, it also needs a `project` leg in the build matrix.

`build/` sits on a volume in the dev container, so `eddy-assemble` empties it when it can't remove it.

## Workflow branches

The scaffold builds from `main`, so the branch filters of `.github/workflows/test.yml`, `draft-release-notes.yml` and `audit.yml` list `main`. A generated project builds from the branch it releases from on Drupal.org instead, so `WorkflowBranches::apply()` in `install.php` replaces every `- main` line in those 3 files:

- When `INSTALL_BRANCHES` lists any branches, the project gets those. `install.php` reads the variable directly rather than through a prompt, so an unattended run without it never waits for input.
- Otherwise, when `HEAD` holds a project copy of `test.yml`, as it does when `install.php` runs again in the root of an existing project, the project keeps that copy's `push` branches.
- Otherwise the project gets `WorkflowBranches::MAJOR_BRANCHES`, `[0-9]+.x`, from `WorkflowBranches::defaults()`, so a major branch created after the install, such as `10.x`, runs the workflows too. GitHub reads `+` as 1 or more of the character before it, so the filter matches only digits before `.x`. In the root of a git repository, the default branch of `origin`, which a clone records as `refs/remotes/origin/HEAD`, and the current branch go first by name when the filter doesn't match them, such as `main`. A committed copy that still holds `#;` markers is the template's own, such as in a repository created with **Use this template**, so it doesn't count.

`BranchFilter::parseList()` and `WorkflowBranches::committed()` unquote each branch with `WorkflowReader::scalar()`, and `WorkflowBranches::set()` writes each one single-quoted, because YAML reads an unquoted leading `[` as a sequence and `*` as an alias. So `INSTALL_BRANCHES` takes `[0-9]+.x` and `'[0-9]+.x'` alike, and an update keeps a quoted pattern as it is.

A major branch builds, tests and deploys the same way as the default branch: `deploy.yml` sends it through `canary`, and a version tag on it deploys through `release`, since the tag check accepts a tag on the default branch or on any branch named like `[0-9]+.x`.

`draft-release-notes.yml` runs its job on the default branch only, whatever its filter matches: Release Drafter updates 1 draft from whichever branch pushes. Its `release-drafter` concurrency group sits on the job, so a skipped run of another branch takes no slot in the queue.

The `Deploy to Remote` step of `deploy.yml` runs `eddy-deploy`, which applies the rules of `resolve_deploy_ref()` on every run, by hand too. `DEPLOY_BRANCH` renames the destination of the default branch only. Every other branch deploys to the branch of its own name, so 2 deployed branches never force-push to 1 destination branch. When `DEPLOY_BRANCH` names a branch of the repository other than the default branch, the runs of the default branch and of that branch fail. The command can't read the push filter of `test.yml`, so any branch on `origin` with that name counts. A CI run passes `DEPLOY_REF` and `DEPLOY_COMMIT`, since it checks out a detached commit, and skips a branch whose tip moved past that commit. A run by hand reads the branch, `HEAD` and `origin/HEAD` from the clone, and fails on a branch with commits that aren't on `origin`, behind `origin` or missing from it. `HelpersResolveDeployRefTest` covers both runs with mocked git, and `DeployWorkflowBranchTest` runs the step and runs by hand against real repositories.

The update skill runs `install.php` in a scratch directory, where the lookup finds no committed `test.yml`. So it passes `INSTALL_BRANCHES` itself: the `push` branches of the project's `test.yml` in their order, without the major branches, with `[0-9]+.x` before the first `!` exclusion. So every update moves the project onto the template's filter, and its exclusions and the branches listed after them keep working. A branch filter that a release adds to those 3 files then names the project's branches.

`draft-release-notes.yml` and `audit.yml` ship only with their tools, Release Drafter and Audit, and `WorkflowBranches::set()` skips a file that's gone.

Keep `main` the only branch in those filters: a second branch there ships to every generated project. The `feature/**` pull request filter of `audit.yml` sits in a `META` block, so it stays in the scaffold. A new workflow that filters on branches needs a `WorkflowBranches::set()` call in `WorkflowBranches::apply()`, or it ships `main` to every project: `InstallProcessTest` fails until the branch filters of every shipped workflow hold the branches the installer sets.

## GitHub repository

The badges in `README.dist.md` name the GitHub repository as `YourNamespace/your_extension`, and `ExtensionStep::processInternal()` renders it as:

- `INSTALL_GITHUB_REPOSITORY`, when it's set. `install.php` reads it directly rather than through a prompt, like `INSTALL_BRANCHES`, and accepts only the `owner/name` form.
- Otherwise the repository of the `origin` remote, when the current directory is the root of a clone, as it is when `install.php` runs in a clone of a repository created with **Use this template**.
- Otherwise the machine name for both parts, as the generic replacements render it.

The repository goes in after the generic replacements, which would rewrite an owner or a name spelled like a placeholder, such as `alexskrypnyk`. The update skill renders in a scratch directory inside the project's repository, which the root check rules out, so it passes `INSTALL_GITHUB_REPOSITORY` to the installer.

The license badge names no repository: it states GPL-2.0-or-later. GitHub detects the license from `LICENSE`, but reports the GPL-2.0 text as `GPL-2.0`, since "or later" isn't part of the text.

## License file

`LICENSE` holds the verbatim GPL-2.0 text, and it's both Eddy's license and the one every generated project keeps, to match the `GPL-2.0-or-later` of `composer.json` that Drupal.org requires. GitHub's license detection, OpenSSF Scorecard and the Best Practices `license_location` criterion read it. Keep the text verbatim: a preamble can stop GitHub from matching it.

Drupal.org's packaging script builds a release with `git archive`, then deletes any `LICENSE.txt` and links in its own copy of the same GPL-2.0 text. So the file is named `LICENSE`, which the script leaves alone, and the project's `.gitattributes` marks it `export-ignore` through `Files::uncommentLine()`, so a release holds only Drupal.org's `LICENSE.txt`. The line is commented out in the template, so Eddy's own archive keeps `LICENSE` for the installer to ship. `InstallProcessTest` fails while a project lacks the file or its `export-ignore` line.

## GitHub repository setup

With `EDDY_GITHUB_TOKEN` set, the **Configure the GitHub repository** question opens the GitHub questions as its children. The installer's `github` command asks the same questions on their own and leaves the project files untouched. `GithubPrompts::addTo()` builds both, and every child takes a `when()` condition, because Prompty skips the children of a step only when the step's own condition is false, not when it's answered no.

`GithubSetup::configure()` runs the settings of `GithubSetup::sections()` in order, as the last step of the flow, so a created repository commits the final project. In an install, `GithubSetup::installStep()` turns a failure into report lines that end in `GithubSetup::RETRY` and keeps the exit code at 0, because an installer in an empty directory removes the project of a failed install. `Client::request()` follows redirects itself, within the origin of the API URL only, so the token never reaches another host. Each setting sends its requests through `Client`, so `InstallGithubTest` gives it a transport that records them. `InstallMainTest` runs the whole flow against a PHP built-in server from `GithubApiServerTrait`, through `INSTALL_GITHUB_API_URL`. `Client::expect()` turns a 403 into a `Client::FORBIDDEN` exception and a message that names a GitHub plan into a `Client::SKIPPED` one. Both report `skipped` and keep the exit code at 0.

`github --dry-run` runs `GithubSetup::plan()`, which sends its requests through `Client::readOnly()`. A GET goes through, and any other request is answered with `Client::DRY_RUN` without being sent, which `Client::expect()` accepts. So every setting runs its own code, and reports each difference to the `Plan` that `GithubSetup::sections()` passes to `RepositorySettings`, `Environments` and `Rulesets`. A new write needs a plan line next to it, and a read after a write can't rely on the write, as `RepositorySettings::applyImmutableReleases()` shows. `UnmanagedSettings::report()` adds the reads that only a dry run sends. The plan lines go to stdout and the flow to stderr, and the command exits with 2 when `Plan::holdsChanges()` finds a difference. `InstallGithubTest::testPlan` fails when a dry run sends a write.

The default branch ruleset requires the pull request jobs of `RequiredChecks::WORKFLOWS`, read by `WorkflowReader::checkNames()` from the project's own workflow files. The reader handles the YAML that the shipped workflows use: a job's `name` and `if` on 1 line and a matrix as an `include` list. `InstallGithubTest` fails until its names match the labels of every `test.yml` job, so a workflow change that the reader can't follow shows up there. The installer binds each check to `Rulesets::ACTIONS_APP_ID`, and an update replaces only the checks of that integration. `Rulesets::keptChecks()` keeps the others, such as the `codecov/*` checks of the Codecov app, and a check with no `integration_id` unless a workflow check has its context.

The `release` environment gates tag deployments, and `canary` takes the default branch and the `.x` branches. Both hold the `DEPLOY_*` secrets and allow only the branches of `Environments::branches()`: `Rulesets::MAJOR_BRANCH_PATTERNS`, `[0-9].x`, `[0-9][0-9].x` and `[0-9][0-9][0-9].x`, plus the default branch when they don't match it, such as `main`. So a pull request job, which runs on its merge ref, can't read them. Environment policies take `fnmatch` patterns, which have no `+` and whose `*` also matches letters, so each pattern names a count of digits. The `default-branch` ruleset covers the same patterns as `refs/heads/` refs, so the default branch and the major branches have the same protection. `Environments::apply()` removes every other branch and tag policy, such as a `1.x` that an earlier setup named. `deploy.yml` runs on `workflow_run`, whose ref is always the default branch, so the environments' branch policies can't tell a tag from a branch. The job's `environment` expression picks `release` for anything but the default branch and the `.x` branches, and `canary` for those. `Environments::apply()` creates both, and `Environments::applyDeploySecrets()` reports the secrets to add to them or move out of the repository, since the installer can't write a secret value. A name counts as a `.x` branch only without a `-`, because a version tag with a suffix, such as `1.2.3-rc.x`, holds one. The expression doesn't read `DEPLOY_PROCEED`, because a project on the secret fallback would deploy its tags without the review.

## Template version

The `Release::TEMPLATE_VERSION` constant holds the Eddy release of the installer. `--version` prints it, and an installer in an empty directory downloads the template archive of that release (see below).

A generated project records no Eddy version, because a recorded value can drift from the files the project holds. The update skill needs none: it copies the render of the new release over the project and decides each changed line from the diff, the render and the history of the file.

The `replacements` of `.eddy/installer/box.json` set the version: Box replaces `@eddy-version@` in `src/Template/Release.php` with the `eddy-version` value when it compiles the PHAR. `box.json` holds `development`, so a local build prints `development` for `--version`. The release workflow writes the tag into `box.json` before it builds (see [Installer releases](#installer-releases)), and the development site's build writes the `git describe --tags --always` output of its commit, such as `5.0.0-3-g1a2b3c4`. Each value goes in before the build, because an edit to the PHAR after the build breaks its signature.

`curl -fsSL https://eddy.drevops.com/install > install.php && php install.php` installs Eddy. On eddy.drevops.com, `/install` redirects to the `install.php` attached to the latest release (see [Installer releases](#installer-releases)), so a release build of the docs site holds no installer. Every other build, such as the Netlify development site, serves `.eddy/installer/build/install.php` at `/install`: `.eddy/docs/src/installer.js` copies it after the build, and warns and serves none when the file is missing. The `eddy-deploy-site-dev` job builds it first.

In a directory that holds nothing but itself, hidden entries such as `.git`, and the `SHA256SUMS` and `SHA256SUMS.asc` files that the GPG verification downloads, `install.php` downloads the template archive of its own version and extracts it in place. Then `Downloader::install()` installs the extracted template in the same process, through `Installer::install()`. After the install succeeds, the installer deletes the 2 checksum files that describe it, and "Remove this script" decides whether the downloaded `install.php` stays. `Downloader::writeReleaseNotes()` then writes the notes of its release, read from the GitHub API, to `.artifacts/eddy-release-notes.md`, where the update skill reads the post-update tasks. A development version, or a failed request, writes nothing. A failed run removes what the download added and writes the downloaded copy back. `INSTALL_TEMPLATE_ARCHIVE` replaces the archive, which `InstallTest` points at the template archive it builds with `git archive`. In a directory that holds other files and no `your_extension.info.yml`, `install.php` stops with an error that names up to 5 of those files, because its prompts would find no template files to rewrite there.

The installer of a release downloads the `eddy-<version>.tar.gz` asset of the release and refuses it unless its SHA-256 checksum matches. `eddy-release.yml` builds that asset with `git archive`, and the `eddy-template-archive-url` and `eddy-template-archive-sha256` replacements of `box.json` write its URL and checksum into the `Release::TEMPLATE_ARCHIVE_URL` and `Release::TEMPLATE_ARCHIVE_SHA256` constants. An installer without them, such as the development site's, downloads the GitHub archive of its version, or of `main` when it has none, and warns that the template isn't verified. With `INSTALL_TEMPLATE_ARCHIVE`, `INSTALL_TEMPLATE_ARCHIVE_SHA256` sets the checksum, and the same warning shows without it.

The installer takes Prompty from the `alexskrypnyk/prompty` package, which `.eddy/installer/composer.json` requires and `.eddy/installer/composer.lock` pins, and Box bundles it into the PHAR. To move to another Prompty release, run `composer --working-dir=.eddy/installer update alexskrypnyk/prompty`. The `eddy-test-embed` job fails until the locked release carries its GitHub attestation and a `SHA256SUMS` that the Prompty signing key signed, and each installed file matches that `SHA256SUMS` once the version replaces the `__PROMPTY_VERSION__` placeholder of the tag.

## Release archive

`Files::scaffoldPaths()` in `install.php` lists the paths that only the template has, such as `.eddy`, the `eddy-*.yml` workflows and `RELEASING.md`. `ExtensionStep::processInternal()` deletes them from every project, and the walks of `Files::all()` skip them. Then it renames `RELEASING.dist.md` and `SECURITY.dist.md` to `RELEASING.md` and `SECURITY.md`, so a project gets its own release guide and security policy.

The `META` block of `.gitattributes` marks each of them `export-ignore`, so `git archive` leaves them out. That covers the `eddy-<version>.tar.gz` release asset, the GitHub archive of a tag or a commit and **Download ZIP**, so every download holds only the files a project keeps. No archive holds the installer: a release attaches it as an asset of its own. A clone and a repository created with **Use this template** still hold the scaffold, which is why the walks skip it too.

A new template-only path goes in both places: `InstallHelpersTest` fails until `Files::scaffoldPaths()` and the `export-ignore` lines of `.gitattributes` agree.

`InstallTest::testTemplateArchive()` checks the archive itself: it holds nothing of `.eddy/` and exactly the tracked files that `.gitattributes` doesn't mark `export-ignore`. The snapshot datasets install from that archive, so a new file that ships in it and that `install.php` keeps shows up in every fixture diff until it's either marked `export-ignore` or recorded as part of a generated project.

## Installer releases

`https://eddy.drevops.com/install` serves the `install.php` attached to the latest GitHub release. A Single Redirect rule named `Eddy installer` in the `drevops.com` Cloudflare zone sends it there with a 302, so the `eddy.drevops.com` CNAME to `drevops.github.io` is proxied. Pre-releases are never the latest release, so their installers stay at `releases/download/<version>/install.php`.

A release starts from a pushed version tag on `main`, such as `5.2.1` or `5.3.0-rc.1`, with no `v`, and only the tag starts `.github/workflows/eddy-release.yml`. The installer is served from its release, so it has no run of its own: a failure before the release is published is fixed with **Re-run failed jobs**, and a published release takes a new version. The same tag starts `eddy-deploy-site.yml`, which deploys the prod site (see [Documentation site](#documentation-site)).

Releases are immutable, so `eddy-release.yml` attaches every asset to Release Drafter's draft before it publishes the release, in 5 jobs:

1. `eddy-release-check-tag-and-tooling` checks that the tag is a version on `main`, and the tooling release (see [Tooling constraint](#tooling-constraint)). Its "Check dev container tag" step reads the image tag that the template names. On an `X.Y.0` tag, pre-releases included, it must be the version. On a patch tag, it can also be an earlier `X.Y.N` release of the same minor with no suffix. `check-devcontainer-tag.bats` covers each case. The "Check dev container images" step then requires that earlier tag to be a published Eddy release, because `eddy-publish-devcontainer.yml` refuses to push only the version of a published release. It checks that the image of every PHP version exists under the tag the template names. The attestation of the digest that the tag resolves to must come from a `main` run of `eddy-publish-devcontainer.yml`, whose source commit holds the `.eddy/devcontainer/` tree of the release tag. The template must name the digest of its image when it pins one.
2. `eddy-release-build-installer` holds no secret, since the build runs Box and the packages of 2 Composer locks. It builds `eddy-<version>.tar.gz` with `git archive`, writes the version, the archive URL and its checksum into the `replacements` of `box.json` and builds `install.php` with `composer build`. It installs an extension with that installer from the local archive, and hands both files to the next job as an artifact.
3. `eddy-release-sign-installer` runs in the `installer-signing` environment and installs no package. Its token reads the source and writes only the attestations. It signs `SHA256SUMS` with `EDDY_INSTALLER_GPG_PRIVATE_KEY` only after checking that keys.openpgp.org has confirmed that key for `EDDY_INSTALLER_GPG_KEY_EMAIL`. Then it checks the signature with `.eddy/installer/verify-release.php` and attests the files into `eddy-<version>.intoto.jsonl`.
4. `eddy-release-create-github-release` holds the only token that writes releases, and no secret. It checks that the tag still points to the commit the build job used, moves the draft to the tag, uploads the 5 files and publishes the release.
5. `eddy-release-verify-github-release` reads the published release. It checks the signature and the attestations again, that `releases/latest/download/install.php` and `https://eddy.drevops.com/install` serve the published installer, and that the installer installs from the release.

Release Drafter sets its draft's tag back to its own guess, so `draft-release-notes.yml` and the publish job share the `release-drafter` concurrency group with `queue: max`, and never run at once. [`RELEASING.md`](../RELEASING.md) is the maintainer guide to cutting a release, the signing key and the repository settings the flow relies on. `ExtensionStep::processInternal()` replaces it with the project guide of `RELEASING.dist.md` in generated projects.

The `Eddy Release Signing` key has the fingerprint `7B8D 3C97 93E0 FF52 EAAB  FEC8 E532 2FD0 EC15 511E` and expires on 2028-11-09. Its public half lives on keys.openpgp.org, confirmed for `alex+eddy@drevops.com`, and the repository holds no copy, so a change to the repository can't replace the key that verifiers trust. `verify-release.php` fetches the key by `SIGNING_KEY_URL`, which names the pinned fingerprint. `VerifyReleaseTest` fails until `SIGNING_KEY_FINGERPRINT` and the fingerprint on this page, in `README.md`, `RELEASING.md` and `.eddy/docs/content/installation.mdx` agree. `RELEASING.md` shows how to publish, store, extend and replace the key.

## Tooling constraint

Generated projects install the tooling from the releases that the constraint in `scripts/.eddy-tooling-version` allows. The file holds 1 line, such as `~1.4.0`. A generated project doesn't ship it: when it's missing or empty, `scripts/eddy-tooling` installs the newest stable release and records `~X.Y.Z` of that release in the file, for the maintainer to commit. It fails when it can't record a release version, such as after a dev or pre-release install or with a read-only `scripts/`. A manifest in `vendor/eddy-tooling.json` that still holds `*` never counts as current, so the next run installs again and records the release. Until the file is committed, every fresh checkout and CI run resolves the newest release on its own. The update skill refreshes the file to the newest release on each scaffold update.

The scaffold holds no `scripts/.eddy-tooling-version`: it installs the tooling from `.eddy/tooling` as `@dev`. Its own constraint lives in `.eddy/tooling-version`, which `install.php` removes with the rest of `.eddy/`. That file holds the lowest tooling release that the template calls, which `check-tooling-release.sh`, `ToolingConstraintTest`, `DocumentationTest`, the functional tests of generated projects and `update-assets.php` read. A checkout keeps the release it installed until the constraint changes, so the lowest release the constraint allows has to ship everything the template relies on. Raise the constraint to the first release that ships a command or an `eddy-info` field the template starts to call, or a step that moves from the command wrappers into a command. Publish that release first: the "Raise the constraint" section of `.eddy/docs/content/contributing/tooling-releases.mdx` explains why.

The "Check tooling release" step of `eddy-release.yml` enforces the order on a tag, before the installer is built. It stops unless the release that the constraint starts from is published. On an `X.Y.0` tag, pre-releases included, it also stops unless the newest release that the constraint allows holds `.eddy/tooling/` of the tag, compared entry by entry with `git ls-tree`, and passes the provenance check of `eddy-mirror-tooling.yml`. The comparison leaves out `README.md` and the dependency manifests in `assets/`, which the release preparation and Renovate change after the tooling release.

`ToolingConstraintTest` lists the first release that ships each command and `eddy-info` field that `.ahoy.yml`, the `Makefile`, the shipped workflows, `AGENTS.md` and `CONTRIBUTING.dist.md` call, and fails while the constraint allows an older release. A new call needs its entry there, and an entry that nothing calls fails too. The test can't see a step that moves into a command, so raise the constraint for that yourself. `DocumentationTest` fails until the examples in `.eddy/tooling/README.md` and `.eddy/docs/content/development/tooling.mdx` show the constraint.

## Dependency patches

`eddy-assemble` patches a dependency of the site build when a release breaks the build, such as `phpunit/php-file-iterator` filtering out every test file of a project below a hidden directory, such as `~/.local`. Each patch lives at `.eddy/tooling/patches/<vendor>/<package>/<name>.patch`, with paths relative to the package root. `package_patches()` finds every patch by that layout, so `eddy-assemble` names none of them. `HelpersPackagePatchesTest` fails for a file elsewhere in `patches/`.

After the last Composer step, `patch_package()` dry-runs each patch against the installed package and applies it only when the dry run succeeds. `installed_package_dirs()` reads where Composer installed each package from `vendor/composer/installed.json`, so a patch reaches a Drupal module in `web/modules/contrib` as well as a package in `vendor/`. A release that already holds the fix, or lacks the patched code, stays as installed. So a patch can stay in the tooling after upstream releases the fix. Delete it in any later release.

To add a patch:

1. Download the fix from a pinned commit, never from a pull request branch, which can change. When upstream has no fix yet, write the patch against the affected release.
2. Keep only the files that the package ships. A hunk for a test file fails the dry run on every release.
3. Start the file with what it fixes and links to the upstream issue and commit, or say that upstream has none yet. `patch` ignores the lines before the first `diff`.
4. Dry-run it against every affected release, and against a release it must skip.

Generated projects get a new patch with the next tooling release that the template's `drevops/eddy-tooling` constraint allows, since CI installs the tooling on every run.

## Tool defaults

The tooling ships the standard dev dependencies, every tool configuration file and the npm manifest with its lock file and `.npmrc` in `.eddy/tooling/assets/`. Those files are the only copy: neither the template nor a generated project holds them. `eddy-assemble` copies each one into `build/`, rendered for the extension, unless the project root holds a file of the same name, and `eddy-lint-spell` reads the CSpell configuration. `eddy-eject` writes the rendered copy into the project root, for a project that changes it. The tooling's README describes the precedence.

The scaffold builds from the tooling's copies like any project. Their only scaffold-specific lines exclude `install.php` from the linters and the coverage, which a project that keeps the installer needs too, and the CSpell configuration ignores the `.eddy/` paths.

`ToolingDefaultsStep::run()` in `install.php` removes the npm manager from `renovate.json`, since a project has no `package.json`. Renovate updates `.eddy/tooling/assets/package.json` in the scaffold.

`ToolingDefaultsTest` fails until these hold:

- The template holds no file of `.eddy/tooling/assets/`.
- The assets hold no marker block other than `EXTENSION_MODULE` and `EXTENSION_THEME`, which `render_tool_config()` strips for the other type, and every block closes.

A new file that the tooling supplies goes into `.eddy/tooling/assets/`, and into `TOOL_CONFIG_FILES` in `.eddy/tooling/src/helpers.php` when a tool reads it from `build/`.
## Test groups

The installer suite in `.eddy/installer/tests/` has 2 test suites, which CI runs as separate jobs:

- `unit` - The classes of the installer in-process, with coverage. `InstallProcessTest` takes most of its time.
- `functional` - `InstallTest`, the snapshot comparison of `install.php` output, and the download into an empty directory. It runs the build, so build the installer first.

The PHPUnit tests of `.eddy/tests` are tagged with `#[Group('p0'..'p7')]` so CI can shard them across parallel jobs. The groups are sized so each CI job takes about 10 minutes on the Windows runners, the slowest of the 3. `AhoyTest` and `MakeTest` tag each method rather than the class, because PHPUnit adds a class group to every method.

- `p0` - Unit tests in `src/Unit/` (no I/O bound dependencies).
- `p1` - `MakeTest::testEnvironment` (the environment commands of the Makefile wrapper), and `AutoPortDiscoveryTest` and `WaitForPortTest`, which run real webservers and sockets without a wrapper.
- `p2` - `HiddenProjectPathTest`, which assembles with `.skip_npm_build` and runs the unit tests with coverage in a project below a hidden directory through `make`, plus `AhoyTest::testEnvironment` and `AhoyTest::testLifecycle` (the other commands of the Ahoy wrapper).
- `p3` - `AhoyTest::testTestCommands` (the test commands of the Ahoy wrapper).
- `p4` - `MakeTest::testTestCommands` (the test commands of the Makefile wrapper).
- `p5` - `XdebugTest` (XDebug step-debugging toggle), which assembles once through Ahoy with `.skip_npm_build`, then toggles XDebug through both wrappers on that build. This is the only group whose CI runner installs the xdebug PHP extension via `coverage: xdebug` instead of pcov - the test exercises the real extension end to end. The group also holds `AssembleTest` (Drupal codebase assembly) and `ToolingInstallerTest` (the tooling installer driving a real Composer), which collect no coverage and serve no Drupal page. Keep tests that serve a Drupal page out of `p5`: with the extension loaded, the first request after a provision on Windows outlasted the 5-second check of `eddy-start`.
- `p6` - `MakeTest::testLifecycle` (the build, provision and lint commands of the Makefile wrapper).
- `p7` - `GeneratedProjectTest`, which generates a theme and a module with `install.php`, each bundling an extension of the other type, then builds, provisions, lints and tests them through `make`.
- `devcontainer` - `DevcontainerProjectTest`, which needs Docker, the Dev Containers CLI through `npx` and the dev container image already in the local Docker. `eddy-publish-devcontainer.yml` runs it, not `eddy-test.yml`. Each dataset is named after the PHP version of its image, so `--filter testDevcontainerProject@php8.3` runs 1 of them.

Only `p0` and the `unit` suite of the installer collect coverage in CI. The other groups run the tooling and `install.php` as subprocesses, where pcov records nothing, so their reports would hold only the static analysis of files they never load. That analysis counts lines such as the shebang and top-level `const` declarations, which pcov never reports, so Codecov would show them as missed.

A test of behavior that only POSIX systems have, such as file modes or a POSIX shell, also carries `#[Group('posix')]`. The Windows legs of CI pass `--exclude-group=posix`, since `phpunit.xml` fails a run on a skipped test.

Unit tests run as if on Linux. `UnitTestCase::setUp()` calls `mockWindows(FALSE)`, which mocks `php_uname()` for `is_windows()` and `escapeshellarg()` for the quoting of the tooling and of the tests, so a test asserts the same command on every host. `mockWindows()` switches both to Windows, and `mockHost()` restores the host for a test that runs real commands or links. `FunctionalTestCase` restores the host for every functional test, and a functional test that extends `UnitTestCase` calls `mockHost()` in its own `setUp()`. A data provider runs before `setUp()`, so it quotes with `shellQuote()`, never `escapeshellarg()`. Eddy writes `"\n"` rather than `PHP_EOL`, which is `"\r\n"` on Windows, in its files and its output alike.

**Do not DRY the per-wrapper tests.** `AhoyTest` (p2 and p3) and `MakeTest` (p1, p4 and p6) are intentionally kept as separate, near-parallel test classes - one per command wrapper. Never merge or parameterize them into a single shared class: each wrapper (`ahoy`, `make`) must be exercised by its own independent test so a regression in one runner can never be masked by the other. `XdebugTest`'s single parameterized `assertToggle()` is a deliberate exception for one feature toggled through both wrappers, not a pattern to extend across the whole command surface.

**Run functional checks as sequences.** Each functional test copies the project, installs the tooling and usually assembles a Drupal site, which takes minutes on the Windows runners. So a functional test runs its checks as 1 sequence on that build. `AhoyTest` and `MakeTest` each hold 3 sequences: `testEnvironment` runs the environment commands on a bare docroot, `testLifecycle` builds, provisions and lints the extension, and `testTestCommands` builds it again and runs its tests. The tests have a build of their own so the WebDriver groups stay near 10 minutes on Windows. Add a new wrapper check to the sequence at the point where the project is in the state the check needs, not as a new test method. `runLint()` adds its violations in the reverse order of the `lint` chain, since `lint` stops at the first failing tool: each run fails at the newest violation, and its output names that file and not the previous one. The `.skip_npm_build` assembly is asserted on the builds that need no npm: `HiddenProjectPathTest` for `make` and `XdebugTest` for Ahoy.

## Running the tests

All commands run from the repository root. Install dependencies once with `composer --working-dir=.eddy/tests install`, and `composer --working-dir=.eddy/installer install` for the installer suite.

| Action                        | Command                                                           |
|-------------------------------|-------------------------------------------------------------------|
| All tests                     | `composer --working-dir=.eddy/tests test`                         |
| Single group                  | `composer --working-dir=.eddy/tests test -- --group=p0`           |
| Single test class             | `composer --working-dir=.eddy/tests test -- --filter=InfoTest`    |
| With coverage                 | `composer --working-dir=.eddy/tests test-coverage -- --group=p0`  |
| Lint (phpcs, phpstan, rector) | `composer --working-dir=.eddy/tests lint`                         |
| Lint autofix                  | `composer --working-dir=.eddy/tests lint-fix`                     |
| Build `install.php`           | `composer --working-dir=.eddy/tests build-installer`              |
| Installer tests               | `composer --working-dir=.eddy/installer test`                     |
| Installer unit tests          | `composer --working-dir=.eddy/installer test -- --testsuite=unit` |
| Installer lint                | `composer --working-dir=.eddy/installer lint`                     |

`test-coverage` writes an HTML report and a Clover file to `.eddy/tests/.logs/coverage/phpunit/`, and CI uploads the Clover files of `p0` and of the installer's `unit` suite, which writes to `.eddy/installer/.logs/`, to Codecov. Both suites write Clover rather than the template's Cobertura, because Cobertura leaves out code outside functions, which is most of every tooling command.

`p1`-`p7` exercise the full build pipeline and need a Drupal-friendly PHP setup; `p3`, `p4` and `p7` also need a WebDriver backend: a Selenium container or a local Chrome driven by chromedriver. `p2`, `p3` and `p5` run Ahoy, `p1`, `p2`, `p4`, `p5`, `p6` and `p7` run `make`, and `p5` needs the xdebug extension loaded with `xdebug.mode=off`. These are the same jobs the GitHub Actions matrix runs (`.github/workflows/eddy-test.yml`).

`phpunit.xml` stops the run at the first error, failure, warning or risky test, so a run that ends early can still print an "OK, but there were issues!" footer. Compare the test count with the expected total.

## CI scripts

The steps of the `eddy-*` workflows with complex logic run it from a script in `.eddy/ci/`, so their `run:` line is a single call such as `.eddy/ci/check-devcontainer-tag.sh`. That covers the release and version rules, the release state handling of both release workflows, the signing of the checksums, the mirror push, the Packagist check and the Ahoy install. `check-release-tag.sh` serves both `eddy-release.yml` and `eddy-deploy-site.yml`, and `lib.sh` holds the functions that 2 or more scripts use. A simple step stays inline, such as a step summary, a value written to `GITHUB_ENV` or a single tool call. Every step of every workflow lists its `env` after its `run` or `with`, and `WorkflowsEnvPlacementTest` fails otherwise.

A workflow that ships to projects can't call `.eddy/ci/`, which `install.php` removes. A step of one with complex logic runs a command of the tooling instead, such as `eddy-deploy` in `deploy.yml`. Extend the command that owns the task rather than adding a command beside it. Its rules go into `helpers.php` with tests of their own, with git and other commands mocked through `mockProcOpenOutputs()` and `mockPassthruMultiple()`. The workflow then needs the next tooling release, so raise `.eddy/tooling-version` to it (see [Tooling constraint](#tooling-constraint)), and add a new command to `ToolingConstraintTest`.

Each script reads the values its step passes through `env:`, under the names the `Environment:` lines of its header list, and writes its results to `GITHUB_OUTPUT`, `GITHUB_ENV` or `GITHUB_PATH`. `CiScriptsTest` fails when a step doesn't provide a listed variable that the script reads without a default, since the bats tests set every variable themselves. It runs with `set -euo pipefail`. A step without `shell: bash` runs as `bash -e {0}`, where a failed command inside a pipe passes unnoticed, so an inline step with a pipe whose failure matters sets `shell: bash`.

Each script has a bats test of the same name in `.eddy/ci/tests/`, built on [bats-helpers](https://github.com/drevops/bats-helpers):

- `_helper.bash` loads the library, calls `mock_setup`, unsets the GitHub Actions variables of the runner and points the `GITHUB_*` files and `RUNNER_TEMP` into the test's temporary directory. A file with its own `setup()` calls `_helper_setup` first.
- `gh`, `docker`, `curl`, `gpg` and every other command that reaches the network or the system are mocks. `git` runs for real on the temporary repositories of `fixture_git_repo` and `fixture_git_commit`, and a forwarding `git` mock answers only the remote calls.
- `teardown()` runs `mock_verify`, so an argument specification that no call consumes fails the test, and a strict mock rejects a call no specification covers.

| Action          | Command                                                                       |
|-----------------|-------------------------------------------------------------------------------|
| Install         | `npm --prefix .eddy/ci/tests ci`                                              |
| All tests       | `npm --prefix .eddy/ci/tests test`                                            |
| A single file   | `.eddy/ci/tests/node_modules/.bin/bats .eddy/ci/tests/check-release-tag.bats` |
| ShellCheck      | `npm --prefix .eddy/ci/tests run lint`                                        |

bats-helpers needs Bash 4 or newer, and the tests run `sha256sum`, so on macOS install both with `brew install bash coreutils`. The `eddy-test-ci-scripts` job of `eddy-test.yml` runs ShellCheck and the suite.

## Writing tests

Tests in `.eddy/tests/src` and `.eddy/installer/tests` read, write, copy and remove files through `AlexSkrypnyk\File\File` from `alexskrypnyk/file`, and take the rest of their plumbing from the traits of `alexskrypnyk/phpunit-helpers`. `UnitTestCase` already uses `LocationsTrait`, `EnvTrait`, `ReflectionTrait` and `SerializableClosureTrait` from the helpers, and `FileAssertionsTrait` and `DirectoryAssertionsTrait` from `alexskrypnyk/file`. `FunctionalTestCase` adds `ProcessTrait` and `TuiTrait`.

| Instead of                                                               | Use                                                                 |
|--------------------------------------------------------------------------|---------------------------------------------------------------------|
| `file_get_contents()`                                                    | `File::read()`                                                      |
| `file()`, `parse_ini_file()`, `Yaml::parseFile()`, `DOMDocument::load()` | `File::read()`, then split or parse the string                      |
| `file_put_contents()`, `touch()` of a new file                           | `File::dump()`                                                      |
| `file_put_contents()` with `FILE_APPEND`                                 | `File::append()`, when the file exists                              |
| `mkdir()`                                                                | `File::mkdir()`                                                     |
| `copy()`, Symfony `Filesystem::mirror()`                                 | `File::copy()`                                                      |
| `unlink()`, `rmdir()`                                                    | `File::remove()`, `File::rmdir()`, `File::rmdirIfEmpty()`           |
| `file_exists()`, `is_file()`, `is_dir()`                                 | `File::exists()`, when the test only asks whether the path is there |
| `scandir()`, `RecursiveDirectoryIterator`                                | `File::scandir()`, `File::dirIsEmpty()`                             |
| `getcwd()`                                                               | `File::cwd()`                                                       |
| Any other Symfony `Filesystem` method                                    | Its `File` counterpart                                              |
| `sys_get_temp_dir()`, `tempnam()`                                        | The `LocationsTrait` directories, such as `self::$tmp`              |
| `realpath()`                                                             | `self::locationsRealpath()`                                         |
| `putenv()` of a variable the test introduces                             | `self::envSet()`                                                    |
| `getenv()`                                                               | `self::envGet()`                                                    |
| A Symfony `Process` that runs the command a test asserts on              | `processRun()` and the `assertProcess*()` methods of `ProcessTrait` |

`File::dump()` and `File::copy()` create the parent directories, so a test calls `File::mkdir()` only for a directory it needs on its own, such as an empty one or one it changes into. `File::read()` returns a string and throws for a missing file, so it needs no `(string)` cast or `FALSE` check, and a file that may be missing is read with `File::exists($path) ? File::read($path) : ''`. `File::rmdirIfEmpty()` keeps the behavior of an `rmdir()` that only removes an empty directory.

`assertFileContainsString()` and the other assertions of the 2 traits read a needle that parses as a regular expression, such as `/home/us`, as one, and their "not contains" forms pass for a missing file. Where either matters, assert on `File::read()` with `assertStringContainsString()`.

Plain PHP stays where `File` has no method, or where the native behavior is what the test needs:

- `chmod()`, `fileperms()`, `is_executable()`, `symlink()`, `readlink()`, `is_link()` and `rename()`.
- `glob()`. `File::scandir()` walks every directory below the one it lists, which a pattern such as `phpunit*.xml` in the repository root doesn't need.
- The `RecursiveDirectoryIterator` in `TemplateMarkersTest` and in `DocumentationTest::markdownFiles()`, which skip directories by name. `File::scandir()` skips paths by substring, so skipping `/build/` would also skip a checkout that sits under a `build` directory.
- `chdir()`, streams such as `php://memory` and sockets, and `file_get_contents()` of a URL.
- `putenv()` and `getenv()` that save and restore a variable the environment already holds, such as `HOME` in `UpdateAssetsTest`. `envReset()` unsets every variable set through `EnvTrait` instead of restoring its earlier value.
- Symfony `Process` for a command run through `PHP_BINARY`, a process started in the background, and helper commands such as `git` and `tar`. `processRun()` accepts only letters, digits, `.`, `-`, `_` and `/` in the command name, and a Homebrew `PHP_BINARY` such as `/opt/homebrew/Cellar/php@8.4/8.4.17/bin/php` holds an `@`.
- PHP that a test writes into a file as a string, such as the stub commands of `MakefileArgumentsTest`, since it runs without the packages.
- The functions that a mock stands in for: the names passed to `mockFunction()` and `getFunctionMock()`, and the native call that a mock falls back to, such as `\file_get_contents()` in `ProvisionTest`. The code under test expects the native return values, such as `FALSE` for a missing file. A mock intercepts only the calls from its namespace, such as `DrevOps\Eddy\Tooling`, so the `File` calls of a test never reach it.

The tooling reads a file through `file_read()` or `file_read_or_fail()`, which check `is_file()` before they call `file_get_contents()`. So a test that mocks the content of a file mocks `is_file()` for it too. `mockIsFile()` answers for the paths it lists and checks every other path on disk.

## Regenerating snapshot fixtures

**HARD RULE - never edit fixtures directly.** Files under `.eddy/installer/tests/Fixtures/install/` are generated artifacts, apart from the `.ignorecontent` rule files, which are edited by hand and kept as they are when the fixtures are regenerated. They must always be regenerated with the `update-snapshots` Composer script - run from inside `.eddy/installer` (see below) - after any source change that affects `install.php` output. Hand-editing a fixture risks drift between what the generator would produce and what is checked in - subsequent regenerations would then overwrite the manual edit and the failure mode would only surface in CI.

`InstallTest` runs `install.php` end-to-end and diffs the output against `tests/Fixtures/install/_baseline/` plus 1 fixture directory per dataset, such as `gha_makefile/` and `theme/`. `InstallTest::dataProviderInstall()` lists the datasets.

Before the comparison, `VersionReplacerTrait` replaces every value that Renovate or an upstream release can move with `__VERSION__` or `__HASH__`. These values include package constraints, action commits, image digests and runner labels. Values that a template edit sets, such as the PHP versions of the CI matrix, stay as they are. When a new kind of pinned value ships to projects, add a pattern for it to `versionReplacer()` and a case to `VersionReplacerTest`, or the fixtures fail on its next update.

Each dataset installs from the template archive, which the first test of the class builds with `git archive` the way a release does, so the fixtures hold what a download installs. The archive holds the tracked files of the working tree, uncommitted changes included, through `git stash create`, so a new file reaches it once it's added with `git add`. The installer that runs is the working tree's build, `.eddy/installer/build/install.php`, copied into the root of the extracted archive, so the run exercises the code being changed after you build it. The download tests install from the same archive.

When a file that ships to projects changes, such as a workflow, `scripts/`, `install.php` or the Claude settings, the fixtures fall out of date. Regenerate them. `.eddy/tooling/` is not part of a generated project, so a change confined to it needs no regeneration.

**HARD RULE - regenerate snapshots in this exact order. Never manipulate `TMPDIR` and never pass `--jobs`.**

1. Commit your current source changes first (as their own commit).
2. `cd` into `.eddy/installer`.
3. Run `composer update-snapshots`.

```bash
cd .eddy/installer
composer update-snapshots
```

Committing the source first matters because `update-snapshots` stages, commits, and amends the fixture diffs via `git`: with the source already in its own commit, the regenerated fixtures land in a separate, clean commit on top instead of mixing the two changesets.

This wraps `vendor/bin/update-snapshots` from `alexskrypnyk/snapshot`. It:

1. Runs the baseline dataset first and commits any baseline diff as its own commit.
2. Runs the remaining datasets, then commits all their fixture diffs at once: into the baseline commit when step 1 made one, or as a commit of its own otherwise.
3. Exits 0 when every dataset passed or had its fixtures rewritten. A non-zero exit means a dataset failed for another reason or timed out.

After it finishes, `git show --stat` the resulting commit to confirm it touches only the files your change should have affected, then run `composer test -- --filter=InstallTest` from inside `.eddy/installer` to confirm everything is green before pushing.

The trait that drives the diff-and-update behavior is `SnapshotTrait` (see `tearDown()` in `InstallTest`). Its `snapshotUpdateOnFailure()` rewrites the fixtures of a failed dataset only when `UPDATE_SNAPSHOTS` is set, which `update-snapshots` does for each dataset, so a normal `test` run never rewrites fixtures.

## Regenerating animated SVG assets

The demo SVGs of `README.md` and the documentation site are produced from real terminal recordings:

```bash
composer --working-dir=.eddy/tests update-assets
```

This invokes `php .eddy/assets/update-assets.php`, which:

1. Exports the committed `HEAD` into a clean workspace in the system temp directory (so commit your changes first), and installs `svg-term` via `npm install --prefix .eddy/assets`.
2. Exports `.eddy/tooling` of `HEAD` into `vendor/.eddy-assets/` of the workspace, next to a Composer home that copies the global `config.json` and `auth.json` and keeps the global cache. The home offers that copy as the release that `.eddy/tooling-version` names, ahead of Packagist, so `scripts/eddy-tooling` in the recordings installs the tooling the template ships with before that release is published. Every recording runs with `COMPOSER_HOME` and `COMPOSER_CACHE_DIR` set to the home and the global cache.
3. Records `curl -fsSL https://eddy.drevops.com/install > install.php && php install.php`, `ahoy build`, `ahoy lint` and `ahoy test` one after another with `asciinema` + `expect`, each typed at a shell prompt. The install runs in the empty `your_extension/` directory of the workspace, as the docs show it, so it records the installer of the latest release downloading its own template. Before `ahoy build`, the workspace itself is installed from the exported template with the same answers and no recording, so the other recordings show the template of `HEAD`.
4. Rewrites each recording onto a canonical timeline, converts it to an animated SVG via `node .eddy/assets/svg-term-render.js`, and writes `install.svg`, `build.svg`, `lint.svg` and `test.svg` into `.eddy/assets/`. svg-term drops faint text (SGR 2), so the renderer draws it in the theme's bright black.

Regeneration is reproducible: recording the same session twice produces the same bytes, so `git status` after a run is the check. The install recording changes only with a new release, so regenerate it after each release. A clean tree means the rendering didn't change, and any diff is a real change worth reading. 3 things make that hold:

- Frames are cut where the session's own output defines them (1 per typed character, 1 per widget redraw in `install`, 1 per line of command output) rather than wherever the terminal happened to split a write.
- Every gap becomes 1 of 2 fixed durations, a step or a frame within a step, so the recording machine's timing never reaches the SVG.
- Values that change on every run, such as timings, random IDs, the one-time login link and the workspace path, are replaced with fixed ones.

The recordings still show what the recording machine has installed (PHP, PHPUnit, the resolved Drupal release) and what its environment changes, such as whether `GITHUB_TOKEN` is set.

The install recording answers **Configure the GitHub repository** with Yes. Its job sets a demo `EDDY_GITHUB_TOKEN` and points `INSTALL_GITHUB_API_URL` at `.eddy/assets/github-api-stub.php`, which the PHP built-in server serves on port 8971 for the length of the run. The stub answers for `your-org/your_extension`, a repository with commits and none of the settings, so the recording shows the GitHub questions and the report of every setting and changes nothing on GitHub. A token in the recording machine's environment is cleared first. When a GitHub setting starts a new request, add its response to the stub, or the recording shows it as failed.

Pass asset names to render only those, for example `php .eddy/assets/update-assets.php lint`. Every recording up to the last named one still runs, because each one prepares the workspace for the next.

Required tools: `asciinema` 3, `expect`, `node`, `npm` and `ahoy`, plus what `ahoy build` and `ahoy test` need, such as Composer and a local Chrome. The script checks for the first 4 and aborts if any are missing.

Set `SCRIPT_QUIET=1` to suppress verbose progress messages. The recordings go to `.artifacts/tmp/asciinema`: they're removed after a successful run unless `SCRIPT_KEEP_CASTS=1` is set, and kept after a failed one.

`UpdateAssetsTest` replays 2 real recordings of each session from `.eddy/tests/fixtures/assets/first/` and `.../second/` and expects them to render identically. They're plain copies of the raw `<asset>.cast` recordings in `.artifacts/tmp/asciinema/`, not the `.canonical.cast` files, from 2 back-to-back runs with `SCRIPT_KEEP_CASTS=1`, with the header reduced to `{"version":3,"term":{"cols":80,"rows":24}}`, the workspace path replaced with `/var/folders/aa/T/eddy-assets-111111111111` (first) or `/var/folders/aa/T/eddy-assets-222222222222` (second), and `$HOME` replaced with `/Users/maintainer`. Refresh them the same way when a change to the recordings makes the old ones unrepresentative.

### Recording the Claude Code demos

`claude-install.svg`, on the installation page of the documentation site, shows Claude Code installing Eddy, and `claude-update.svg`, on the updating page, shows it updating a project with the update skill. A model writes those sessions, so they differ on every run and `update-assets.php` doesn't record them. Record them again when the installer, the update skill or the release flow changes what a session shows:

```bash
composer --working-dir=.eddy/tests record-claude
```

This invokes `php .eddy/assets/record-claude.php`, which records the `install` and `update` sessions, or only the ones its arguments name, such as `php .eddy/assets/record-claude.php update`. For each session it:

1. Prepares a project in `.artifacts/tmp/eddy-claude-<session>/your_extension`:
   - `install`: an empty directory.
   - `update`: `your_extension` generated with Ahoy from the release before the latest one, with `--from=X.Y.Z` naming another. It checks the release's `install.php` against the release's `SHA256SUMS` before it runs it. It commits the project and pushes it to a local bare `origin`, and copies the update skill of the working tree into its `.claude/skills/`.
2. Records a shell in the project with `asciinema` + `expect`: it types `claude`, accepts the trust dialog and types the session's request. The install asks Claude to install Eddy from `https://eddy.drevops.com` as a module named Your Extension with Ahoy. The update types `/update-consumer-eddy`, because the `AGENTS.md` of an older release points Claude at another copy of the skill. Claude Code runs with `--setting-sources project`, so the user's settings, hooks, plugins and skills stay out, and with `claudeMdExcludes` naming the user's `CLAUDE.md`, the files it imports and every `CLAUDE.md` above the workspace. The script answers every permission dialog with its first option, "Yes", since a write to `.claude/` asks even in the accept edits mode. The session runs Bash without asking, so the recorder clears `GITHUB_TOKEN`, `GH_TOKEN`, `EDDY_GITHUB_TOKEN` and every `INSTALL_*` answer from its environment and the installer's. The session ends after 2 minutes without output, since Claude Code animates a spinner while it works, and fails after 1 hour. The recorder fails unless the install leaves `your_extension.info.yml` and the update's last commit is `Updated scaffold to X.Y.Z.`
3. Condenses the recording with `node .eddy/assets/condense-cast.js`, which replays it in svg-term's terminal emulator. It keeps a screen that the session held for 50 milliseconds or more, so a redraw never shows half drawn, and only when its text changes, ignoring timers and spinners. Each kept screen plays for 5% of the time the session held it, between 0.1 and 2 seconds, and a screen with a new message from Claude plays for 2 seconds at least. It replaces the workspace path, `$HOME`, their dashed form in Claude Code's own paths and the account name, email and organization, and blanks a value that wraps onto the next row. The recorder saves these replacements next to the recording, so a later render hides the account that the recording shows. It blanks the lines that show the account's usage or a session link, and removes the Remote Control marker and the count of background sessions from the status line.
4. Renders the condensed recording into `.eddy/assets/claude-<session>.svg` with `svg-term-render.js`.

The update runs the build, lint and tests of the project, so it takes 10 minutes or more and needs what `ahoy build` and `ahoy test` need. Both sessions need a logged-in `claude`. The raw recordings stay in `.artifacts/tmp/eddy-claude-casts/<session>.cast` with their `<session>.replacements.json`, and `--render` renders them again without new sessions, for a change to the condenser. A run holds a lock in that directory, so a second run in the same checkout stops. Read every frame of a new recording before committing it: the replacements cover only what the recorder knows about, such as the paths and the account.

## Regenerating the social preview

`social-preview.png` is the card GitHub shows when someone shares a link to the repository. It's a 1280x640 screenshot of `social-preview.html`, a self-contained page that draws the logo inline and takes its fonts from the local system, so install the 2 fonts its `@font-face` rules name before rendering it.

To change the card, edit the HTML, then render it at exactly 1280x640 with any headless browser, for example `agent-browser`:

```bash
agent-browser set viewport 1280 640
agent-browser open "file://$PWD/.eddy/assets/social-preview.html"
agent-browser screenshot "$PWD/.eddy/assets/social-preview.png"
```

GitHub has no API for the social preview, so upload the new PNG by hand in the repository's **Settings > General > Social preview**.

## Documentation site

`.eddy/docs/` is a Docusaurus site set up like the getscaffold.dev one from `AlexSkrypnyk/scaffold`. Its pages live in `.eddy/docs/content/`, 1 topic per page, and the sidebar follows the folder tree in the order of each page's `sidebar_position`. The `sidebarItemsGenerator` of `src/sidebar.js` turns each folder into a category that only expands, with its `README.mdx` as the first item, labelled "Overview". A folder's README names the category by its `title`, or a `_category_.yml` `label` does, and never sets `sidebar_label`, which would replace "Overview". Its `pagination_label` repeats the category name, so the previous and next links read the folder's name instead of "Overview"; `tests/unit/sidebar.test.js` checks both. `.eddy/docs/content/contributing/documentation.mdx` is the guide for humans; these points matter most when editing:

- Run `npm --prefix .eddy/docs ci` once, then `npm --prefix .eddy/docs run build` and `npm --prefix .eddy/docs test`, which runs Jest with coverage for `src/` and CSpell for the pages. CI uploads the Jest coverage to Codecov. The build fails on a broken link, anchor or Markdown link.
- The home page is `.eddy/docs/src/pages/index.js`, a React page with its words in lists at the top of the file, and the introduction sits at `/introduction` through the `slug` of `content/README.mdx`. `npm start` and `npm run build` copy the 4 demo SVGs of `.eddy/assets` into the git-ignored `static/img/demos/` for the stops of its stream, since a JavaScript import of an SVG yields a React component rather than a URL. Its headings are Fraunces and its text Figtree, and its colors are the `--eddy-*` tokens of `src/css/custom.css`. That file imports both fonts from the `@fontsource-variable/fraunces` and `@fontsource-variable/figtree` packages for the whole site: doc pages set their text in Figtree and their top 2 heading levels in Fraunces, and the dark mode takes a navy background in place of Infima's gray. `.eddy/docs/PRODUCT.md` holds the Impeccable product record of the site.
- `npm --prefix .eddy/docs run test:accessibility` runs axe through Playwright against the WCAG 2.2 A and AA rules: every built page in both color modes at desktop and phone widths, plus the search dropdown, the mobile menu and an animated demo. The page scans run with reduced motion, so the home page shows every block at once, and separate checks cover the home page's demos and copy button, and scan it again after a scroll-through with motion on. Install its Chromium once with `npm --prefix .eddy/docs exec -- playwright install chromium`. The fixes it guards live in `src/css/custom.css` (colors and underlined body links), `src/codeThemes.js` (code colors) and `src/theme/` (search markup, collapsed blocks opened around search highlights, mobile menu focus, pausable demos and focusable wide tables), and `content/contributing/documentation.mdx` describes them.
- Diagrams are draw.io files in `.eddy/docs/diagrams/`, with round Simple Icons or Lucide badges inlined as data URIs. `npm --prefix .eddy/docs run export-diagrams` writes a light and a dark SVG of each to `static/img/diagrams/` through the draw.io desktop app (`DRAWIO` names its binary), and a page shows both with the `#gh-light-mode-only` and `#gh-dark-mode-only` suffixes, which `src/css/custom.css` hides in the other color mode. Commit the exports with the source; CI doesn't export. `tests/unit/diagrams.test.js` fails when a source lacks an export or a page.
- `docusaurus-plugin-llms` writes `build/llms.txt` and `build/llms-full.txt` after each build. It reads the pages from `DOCS_PATH` and `DOCS_ROUTE_BASE_PATH`, the constants the docs preset and the search theme share in `docusaurus.config.js`. Its `description` repeats the one in `content/README.mdx`. It strips every JSX component with its props, so `preserveComponents` lists `CommandTabs`; add any new component that holds text in its props. `tests/accessibility/llms.spec.js` fails when a link in `llms.txt` misses a built page, a page is unlinked, or `llms-full.txt` loses a `CommandTabs` block.
- Link pages by their relative `.mdx` path, and show commands with the `CommandTabs` component (`make`, `ahoy` and `none` props), so every page covers the 3 wrapper setups.
- A renamed or moved page keeps its old route through a redirect in the `@docusaurus/plugin-client-redirects` options of `docusaurus.config.js`, such as `/continuous-integration/code-scanning` to `/continuous-integration/audit`. `tests/accessibility/redirects.spec.js` lists every redirect, fails until the build holds exactly those, and opens each old route to check where it lands. `builtPages()` leaves the redirect pages out of the axe scans, since they hold no content.
- `.eddy/docs/cspell.json` checks the pages in US English and skips fenced code and `CommandTabs` blocks. The tooling's `.cspell.json` ignores `.eddy/docs/`.
- `DocumentationTest` checks the pages against the code: the tooling commands in `development/tooling.mdx`, the CI jobs in `continuous-integration/README.mdx` and `continuous-integration/branch-protection.mdx`, the ignore-failure toggles in `continuous-integration/configuration.mdx`, the variables the tooling reads in `development/environment-variables.mdx`, the update skill commands and the tooling PHP floor in `updating/upgrading-from-4x.mdx`, the links to `development/dev-container.mdx` and the traps it lists, and the Drupal majors and PHP versions of the home page. It also checks that every link from a Markdown file of the repository to a file on `main` resolves.
- The `eddy-deploy-site-dev` job of `eddy-deploy-site.yml` deploys the site to Netlify when the `NETLIFY_SITE_ID` and `NETLIFY_AUTH_TOKEN` secrets are set: a push to `main` updates the dev site at https://main--drevops-eddy-docs.netlify.app, and a pull request gets a preview linked in a comment. The dev site serves the `install.php` of its commit at `/install`.
- The `eddy-deploy-site-prod` job of `eddy-deploy-site.yml` deploys the site of the ref it runs on to GitHub Pages at https://eddy.drevops.com, on a version tag or a manual run whose version is required. The version must be a tag on `main`, or the run fails before the build. It passes `DOCS_URL` and `DOCS_BASE_URL` from the Pages settings, so a custom domain needs no code change, but the published site links to the old address until the workflow runs again. It also sets `RELEASE_VERSION`, which turns on Google Analytics, search engine indexing and the version in the footer, and leaves `/install` out of the build. The run fails when the build holds `/install`. The `github-pages` environment must allow the tag or branch that deploys.

## CI

`.github/workflows/eddy-test.yml` runs the suite across the `p0`-`p7` groups on Ubuntu, macOS and Windows, runs `p3`, `p4` and `p7` once per WebDriver backend (Selenium on Ubuntu only, chromedriver on all 3), and validates `.eddy/tests/composer.json` and the tooling package's `composer.json` (validate + normalize) plus the PHP lint step in `p0`. Every one of these jobs runs `composer build-installer` first, since the functional tests run the build. The `eddy-test-installer` job runs the `unit` and `functional` suites of the installer on the same 3 systems, and validates and lints the installer in `unit`. Its Ubuntu `functional` leg writes the size and the file count of the PHAR to the summary of the run. The `eddy-test-embed` job checks the bundled Prompty against its signed release (see [Template version](#template-version)). Another job (`eddy-test-site`) audits the npm dependencies of the documentation site without failing on an advisory, builds and tests the site, uploads the coverage of its components to Codecov and checks its accessibility, a third (`eddy-test-ci-scripts`) runs ShellCheck and the bats suite on the scripts in `.eddy/ci/` (see [CI scripts](#ci-scripts)), and a fourth (`eddy-test-workflows`) lints the workflow YAML with `yamllint` and `actionlint` and checks it for security issues with Zizmor.

The same job runs `npm run lint-workflows` in `.eddy/tests`, which checks with the `yml/sort-keys` rule of `eslint-plugin-yml` that every step of `.github/workflows/` lists its keys as `name`, `id`, `if`, `uses`, `with`, `shell`, `working-directory`, `run`, `timeout-minutes`, `continue-on-error` and `env`. `.eddy/tests/eslint.config.mjs` holds the order, and its `pathPattern` limits the rule to step mappings, so no other key of a workflow is checked. A job ID with a `-` appears in that path as `jobs["job-id"]`, which the pattern matches. The rule skips a key that the order doesn't list, so a new step key goes into the order. ESLint looks for its config in the directories above each file it lints, and `.eddy/tests` isn't one of them, so the npm scripts run from the repository root with `--config`. `npm run lint-workflows-fix` sorts the keys, but it moves the blank line after a multiline `run` with the key, so the blank lines between the steps it touched need a check. The check lives in `.eddy/`, so projects never get it.

`.github/workflows/eddy-publish-devcontainer.yml` lints, builds, tests and pushes the dev container images, and tests a generated project in them (see [Dev container](#dev-container)).

`.github/workflows/eddy-mirror-tooling.yml` mirrors `.eddy/tooling/` to the same-named branch of `drevops/eddy-tooling` on every push to `main` and to a branch whose name contains `eddy-tooling`. It pushes as the `DrevOps Eddy Publisher` GitHub App. A push to `main` reads the App key from the `tooling-mirror-main` environment with no approval, and a push to another branch from `tooling-mirror-branch`, whose required reviewer approves the run.

A manual run of `eddy-mirror-tooling.yml` on `main` mirrors the commit first, then releases that mirror commit. Its build job releases the mirror commit only when its tree matches `.eddy/tooling/` of the run's commit, and attests a `git archive` of that commit. Its create-release job runs in the `tooling-release` environment, whose required reviewer approves every release, and writes to the mirror with a token of the `DrevOps Eddy Publisher` GitHub App. Its verify job checks the provenance, GitHub's release attestation, the tag and the commit that Packagist lists. The mirror's `tags` ruleset lets only that App create a tag. `.eddy/docs/content/contributing/tooling-releases.mdx` lists the threats, the controls and the mirror settings.

`.github/workflows/eddy-release.yml` releases Eddy on a pushed version tag. It checks the tag, the tooling release and the dev container images, then attaches the signed and attested installer to the draft release and publishes it (see [Installer releases](#installer-releases)).

`.github/workflows/eddy-deploy-site.yml` deploys the dev site to Netlify on a push to `main` or a pull request, and the prod site to GitHub Pages on a version tag or a manual run (see [Documentation site](#documentation-site)).

`.github/workflows/audit.yml` uploads OpenSSF Scorecard, CodeQL (`actions`, plus `javascript-typescript` when the repository holds JavaScript or TypeScript outside its dot-directories) and Semgrep (`p/php` on the whole repository) results to code scanning. Scorecard runs on pushes to `main`, weekly and on branch protection changes, but not on pull requests, since most of its checks rate repository settings. The same workflow audits the scaffold and ships to generated projects as the `audit` tool. A `META` block adds the CodeQL `paths` of the scaffold, since the JavaScript extractor skips `.eddy/docs` and `.eddy/assets` otherwise.

The `eddy-*` workflows install npm packages with `npm ci --ignore-scripts`. So does `eddy-assemble` in a project. The tooling's `.npmrc`, which `eddy-assemble` copies into `build/`, sets `ignore-scripts=true` for any other install in the build. `renovate.json` holds every new version back for 3 days, offers no major updates, and never automerges npm `dependencies` or lock file maintenance, which moves them within their ranges. It ships to generated projects, so `RenovateConfigTest` pins that policy.

`.github/workflows/deploy.yml` deploys `main` and release tags to [`drevops/eddy_destination`](https://github.com/drevops/eddy_destination) the way it deploys a generated project to Drupal.org, through the `canary` and `release` environments that hold its `DEPLOY_*` secrets. The `DEPLOY_BRANCH` repository variable sends `main` to `5.x` there, and the `DEPLOY_PROCEED` repository variable set to `1` lets the push through. Until Eddy 5.7.0, the workflow falls back to a `DEPLOY_PROCEED` secret and warns about it, and `DeployWorkflowConfigurationTest` fails until `RELEASING.dist.md`, the deployment and environment variables pages and the update skill name the release that its warning names.

`install.php` deletes every `.github/workflows/eddy-*.yml` from a generated project, so a maintenance-only workflow takes the `eddy-` prefix and a workflow that ships to projects never does. It also deletes `.github/CODEOWNERS`, which requires a code owner's review for the workflows and their scripts, the installer source, `.gitattributes`, `.eddy/tooling/`, `.eddy/tooling-version`, `scripts/eddy-tooling`, the dev container and the release check.

<!-- cspell:ignore ignorecontent -->
