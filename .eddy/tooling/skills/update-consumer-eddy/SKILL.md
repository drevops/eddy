---
name: update-consumer-eddy
description: Update a Drupal extension project to the latest version of Eddy
user-invocable: true
---

# Update Eddy

When this skill is triggered, follow the steps below to update the current project's infrastructure to the latest version of [Eddy](https://github.com/drevops/eddy).

The installer of the release does the rendering. This skill reads the project's answers to the installer's questions from the project's own files, runs the installer with them, and copies what it renders over the project. The release's files replace the project's, and the update then works from `git diff`: each change the project made to a template file is put back where the release's copy dropped it, and each release's post-update tasks run. The extension's own code and the files git ignores, such as `.env` and `build/`, are never touched.

## Step 0: Ensure required permissions

This skill requires several Bash commands to run without prompts. Before doing anything else, read `.claude/settings.local.json` (create it if it does not exist) and ensure the following entries are present in `permissions.allow`. Add only the missing ones:

```json
[
  "Bash(ahoy:*)",
  "Bash(cat:*)",
  "Bash(cd:*)",
  "Bash(chmod:*)",
  "Bash(composer:*)",
  "Bash(cp:*)",
  "Bash(curl:*)",
  "Bash(find:*)",
  "Bash(gh:*)",
  "Bash(git:*)",
  "Bash(grep:*)",
  "Bash(ls:*)",
  "Bash(make:*)",
  "Bash(mkdir:*)",
  "Bash(mv:*)",
  "Bash(npm:*)",
  "Bash(php:*)",
  "Bash(rm -rf .artifacts/tmp/eddy-update)",
  "Bash(rm -rf .claude/skills/convert-drupal-project-page)",
  "Bash(rm -rf .claude/skills/update-consumer-drupal-extension-scaffold)",
  "Bash(rm -rf .claude/skills/update-consumer-eddy)",
  "Bash(rm -f scripts/.eddy-tooling-version)"
]
```

Each `rm` entry is 1 exact command the skill runs, with no wildcard, so none of them approves removing anything else: the scratch directory in Steps 2 and 11, the downloaded skill copies and the old update skill directory in Step 7, and the tooling constraint in Step 8. When `permissions.allow` also holds `Bash(rm:*)`, tell the user that the skill doesn't need it, so they can remove it if nothing else does.

If any entries were added, tell the user what was added and ask them to restart the session. Permissions are loaded at startup, so changes made mid-session do not take effect. **STOP here and do not continue** - the user must restart Claude Code and re-invoke the skill for the new permissions to apply.

Claude Code can refuse the write: its auto mode blocks an agent from granting itself permissions. In that case, print the missing entries as a JSON list for the user to add to `permissions.allow` themselves. If the session runs commands without asking for approval anyway, as auto mode does, proceed to Step 1 without them. Otherwise stop, and ask the user to add the entries and restart Claude Code.

If all entries are already present, proceed to Step 1.

## Step 1: Discover the installer's answers

The installer asks a question for each choice the project made when it was created, such as the Drupal majors and the tools. It doesn't read them from an existing project, so read each one here, from the project's files. The update applies to the default branch as it is on the remote, so read every answer from there, not from whatever happens to be checked out.

Detect the **default branch** of the repository (not the current checkout):

```bash
git symbolic-ref --short refs/remotes/origin/HEAD
```

Strip the `origin/` prefix from the result. If `origin/HEAD` is not set, fall back to the branch configured in `.github/workflows/test.yml`.

Check that nothing is pending:

```bash
git status --porcelain
```

The only lines allowed are untracked paths (`??`) under `.claude/` or `.idea/`. Anything else - a change to a tracked file anywhere, or an untracked file elsewhere - would mix with the release's changes in Step 5 or end up in the update commit, so stop and ask the user to commit or stash it first. Files git ignores, such as `.env` and `build/`, do not show up here, and the update never touches them.

Switch to the default branch and pull the latest changes:

```bash
git checkout <main_branch>
```

```bash
git pull
```

Then read the project to determine the answers for the installer:

1. **Name**: Read from `*.info.yml` - the `name` field.
2. **Machine name**: The `*.info.yml` filename without extension.
3. **Type**: `module` or `theme` - from the `type` field in `*.info.yml`.
4. **Command wrapper**: `ahoy` if `.ahoy.yml` exists and `makefile` if `Makefile` exists - `ahoy,makefile` when both exist, and an empty string when neither does.
5. **Drupal versions**: the Drupal majors in the CI matrix - the `drupal-version` values in `.github/workflows/test.yml`, or the `DRUPAL_VERSION` values in `.circleci/config.yml` for a project that still uses CircleCI - as a comma-separated list of unique majors (e.g. `10,11`). A value such as `11.1.0` or `11@beta` counts as its major, `11`.
6. **Tools**: every tool that one of its marks still shows. Releases that ship the tool configuration in the tooling leave no configuration file in the project, so a tool's CI step in `.github/workflows/test.yml` or its line in the tool list of `CONTRIBUTING.md` marks it there. Older releases keep the file. The tools and their marks are `phpcs` (`phpcs.xml`, or the `Lint code with PHPCS` step), `phpstan` (`phpstan.neon`, or the `Lint code with PHPStan` step), `rector` (`rector.php`, or the `Lint code with Rector` step), `twigcs` (`.twig-cs-fixer.php`, or the `Lint code with Twig CS Fixer` step), `sdc_devel` (`drupal/sdc_devel` in the `require-dev` of `composer.dev.json`, or the `Validate Single Directory Components` step), `eslint` (`.eslintrc.json`, or the `- ESLint checks JavaScript code.` line of `CONTRIBUTING.md`), `stylelint` (`.stylelintrc.js`, or the `- Stylelint checks CSS code.` line of `CONTRIBUTING.md`), `cspell` (`.cspell.json`, or the `Lint code with CSpell` step), `jest` (`jest.config.js`, or the `Run JavaScript tests` step), `phpunit` (`phpunit.xml`, or the `Run tests` step), `functional_javascript` (a `tests/src/FunctionalJavascript/` directory), `renovate` (`renovate.json`), `audit` (`.github/workflows/audit.yml`), `release_drafter` (`.github/workflows/draft-release-notes.yml`), `assign_author` (`.github/workflows/assign-author.yml`) and `pr_template` (`.github/PULL_REQUEST_TEMPLATE.md`). The `functional-javascript` test suite in `phpunit.xml` doesn't tell whether the project has FunctionalJavascript tests: some releases ship it with or without them, and a project can delete its tests and keep the suite.
7. **Renovate automerge**: `false` if the top-level `automerge` of `renovate.json` is `false`, `true` otherwise, including a project without `renovate.json`. Read only the top-level key: the `automerge` inside `lockFileMaintenance` and the package rules is `false` in every project.
8. **Dev container**: `true` if `.devcontainer/devcontainer.json` exists, `false` otherwise.
9. **Agent files**: `true` if `AGENTS.md` exists, `false` otherwise.
10. **GitHub repository**: the `owner/name` of the project's GitHub repository, such as `AlexSkrypnyk/drupal_helpers`, which the README badges point to:

```bash
gh repo view --json nameWithOwner --jq .nameWithOwner
```

11. **Workflow branches**: the branches that the `push` trigger of `.github/workflows/test.yml` filters on, the entries under `on.push.branches`, as a comma-separated list (e.g. `1.x,2.x`). Take each entry as written, quotes included, the way `install.php` reads it: a pattern such as `'*.x'` is not valid YAML without its quotes. Use an empty string when there's no such filter, such as in a project that still uses CircleCI.

When the user asks to add a Drupal major, such as "include Drupal 12", or to drop one, change the Drupal versions here. The render then holds the major's CI jobs, badges and docs, or lacks them. For Drupal 10 that includes `phpunit.d10.xml`, so dropping Drupal 10 removes the file in Step 5.

Also detect the **installed version** - the Eddy release the project was created from or last updated to. Step 2 compares it with the release, and Step 7 runs the post-update tasks of each release after it. Take `extra.eddy.version` from `composer.dev.json`, which older releases record. Otherwise list the commits that updated the scaffold, newest first:

```bash
git log -i --grep=scaffold --format='%h %s'
```

Take the version from the newest subject that names one, such as `Updated scaffold to X.Y.Z.`, with or without a pull request number after it. When neither source names a version, the installed version is unknown: run every post-update task in Step 7 whose condition the project meets.

A version that ends in `-<count>-g<hash>`, such as `X.Y.Z-3-g1a2b3c4`, comes from a branch download rather than a release. `git describe` printed it for the commit the project was created from: the last tag before that commit (`X.Y.Z`), the number of commits after the tag (`3`) and, after the `g`, the abbreviated hash of the commit (`1a2b3c4`). Wherever a later step compares the installed version with a release, compare the tag.

Also note the **scaffold commit**: the newest commit whose subject names the installed version, as the listing above shows it, or the project's first commit when no subject names one:

```bash
git rev-list --max-parents=0 HEAD
```

The template files hold what that commit gave them plus the project's own changes since. Step 6 reads those changes with `git diff <scaffold_commit> HEAD -- <file>`.

## Step 2: Download the installer of the release

The installer does the release work itself. Run in an empty directory, it downloads the template of its own release, checks the template against the checksum it holds and renders it with the answers from Step 1.

1. Remove any scratch directory an earlier run left behind, then create it:

```bash
rm -rf .artifacts/tmp/eddy-update
```

```bash
mkdir -p .artifacts/tmp/eddy-update/new
```

2. Write `.artifacts/tmp/eddy-update/.gitignore` with the single line `*`. Git then ignores the scratch directory, so `git status` never lists it and `git add -A` never stages it.

3. Download the installer of the latest release. `https://eddy.drevops.com/install` serves it, and it's never a draft or a pre-release:

```bash
curl -fsSL -o .artifacts/tmp/eddy-update/new/install.php https://eddy.drevops.com/install
```

When the user named a version when invoking the skill, download that release's installer instead, with the version verbatim:

```bash
curl -fsSL -o .artifacts/tmp/eddy-update/new/install.php https://github.com/drevops/eddy/releases/download/<version>/install.php
```

4. Read the release that the installer installs:

```bash
php .artifacts/tmp/eddy-update/new/install.php --version
```

Use the version it prints **verbatim** for the branch name and the commit message. Do not ask the user to confirm it.

Compare it with the installed version from Step 1. When the project is already on that release or a newer one, tell the user there is nothing newer to update to and stop: the copy in Step 5 would take the project back. The exception is a user who asked to add or drop a Drupal major, to add the dev container, or to add or drop the agent files: download the installed version's installer in place of the latest one, so the update changes only what the user asked for.

## Step 3: Create the feature branch

Create and switch to a new feature branch off the default branch that Step 1 checked out and pulled. Use the version from Step 2 verbatim (e.g., `X.Y.Z`):

```bash
git checkout -b feature/update-eddy-<version>
```

This step is **mandatory** - never apply scaffold changes directly to the default branch.

## Step 4: Render the release

The installer refuses to run in a directory that holds a project, so it renders into `new`, which holds nothing but the installer. Step 5 copies the result over the project.

Run the installer there with the answers from Step 1, then return to the project root. `INSTALL_REMOVE_SELF=true` and `INSTALL_PROCEED=true` accept the confirmations. Run these 3 commands one after another, never in parallel, so the installer starts only once the shell is inside `new`:

```bash
cd .artifacts/tmp/eddy-update/new
```

```bash
INSTALL_NAME='<Name>' \
INSTALL_MACHINE_NAME='<machine_name>' \
INSTALL_TYPE='<type>' \
INSTALL_DRUPAL_VERSION='<drupal_version>' \
INSTALL_COMMAND_WRAPPER='<command_wrapper>' \
INSTALL_TOOLS='<tools>' \
INSTALL_RENOVATE_AUTOMERGE='<renovate_automerge>' \
INSTALL_EXAMPLES=false \
INSTALL_DEVCONTAINER='<devcontainer>' \
INSTALL_AGENTS='<agents>' \
INSTALL_GITHUB=false \
INSTALL_REMOVE_SELF=true \
INSTALL_PROCEED=true \
INSTALL_GITHUB_REPOSITORY='<repository>' \
INSTALL_BRANCHES='<branches>' \
php install.php
```

```bash
cd ../../../..
```

If the installer fails, still `cd` back to the project root, then stop and report the error: there is nothing to copy without the render.

Wrap every value in single quotes, never double quotes. The values come from the project's own files, and double quotes still expand `$(...)`, backticks and `$VAR`. Write a single quote inside a value as `'\''`, so `O'Brien` becomes `'O'\''Brien'`.

**Every one of these variables is mandatory.** Without a terminal, a prompt with no variable takes its default, which can drop a tool or a file the project has. Derive each value from Step 1, and run `php install.php --help` in `new` for the full list and accepted values when the prompts change in a future release.

`INSTALL_EXAMPLES=false` drops the scaffold's example lifecycle scripts. The project's own hooks in `scripts/` stay as they are.

`INSTALL_GITHUB=false` keeps the render off GitHub when `EDDY_GITHUB_TOKEN` is set in your shell.

`<renovate_automerge>` is the Renovate automerge answer from Step 1: `false` keeps `"automerge": false` in the render's `renovate.json`. The installer asks only when `<tools>` holds `renovate`, and ignores the variable otherwise.

`<devcontainer>` is the dev container answer from Step 1: `true` keeps `.devcontainer/devcontainer.json` and `false` leaves it out. When the user asks to add the dev container, pass `true`.

`<agents>` is the agent files answer from Step 1: `true` keeps `AGENTS.md`, `CLAUDE.md` and `.claude/settings.json`, and `false` leaves them out. When the user asks to add or drop the agent files, pass `true` or `false`. When they drop them, remove the 3 files from the project after Step 5.

`<command_wrapper>` accepts a comma-separated list (`ahoy`, `makefile`, or `ahoy,makefile`), or an empty string for neither.

`<drupal_version>` is the comma-separated list of Drupal majors from Step 1 (e.g. `11`, `10,11` or `11,12`). `<tools>` is a comma-separated list of the tools to keep - list every tool the project still uses, since anything omitted is removed.

`<repository>` is the GitHub repository from Step 1, and `<branches>` the workflow branches from Step 1. The installer reads both from the git repository it runs in, and `new` sits inside the project's repository, where that lookup doesn't apply. Without them, the badges name the machine name as both the owner and the repository, and the branch filters name `1.x`.

When the render holds no `scripts/eddy-tooling`, the release comes from before the tooling package, and Step 8 needs that file: stop and tell the user that this skill updates a project only to a release with the tooling package.

## Step 5: Copy the render over the project

The render holds the example extension under the project's machine name, so the copy leaves the extension's own code out: `src`, `tests`, `config`, `css`, `js`, `composer.json`, `logo.png` and the files named after the machine name, such as its `.info.yml`, `.module` and `.services.yml`.

1. List the files that the project holds and the release doesn't ship. This dry run changes nothing, and each `remove '<path>'` line it prints names such a file:

```bash
git -C .artifacts/tmp/eddy-update/new --git-dir=../../../../.git --work-tree=. -c core.excludesFile=/dev/null add -A --dry-run -- . ':!src' ':!tests' ':!config' ':!css' ':!js' ':!composer.json' ':!logo.png' ':!<machine_name>.*'
```

Note them for Step 6.

2. Stage every file of the render into the project's index, in place of the project's copy. `--ignore-removal` leaves the files from the listing above alone:

```bash
git -C .artifacts/tmp/eddy-update/new --git-dir=../../../../.git --work-tree=. -c core.excludesFile=/dev/null add --ignore-removal -- . ':!src' ':!tests' ':!config' ':!css' ':!js' ':!composer.json' ':!logo.png' ':!<machine_name>.*'
```

Each `add` runs inside `new`, with the project's `.git` 4 levels up, so the paths resolve against the render's root. The empty `core.excludesFile` keeps a pattern in the user's global excludes file, such as `CLAUDE.md`, from leaving a release file out.

3. Write the staged files into the project, then unstage them, so `git diff` shows each change against the project's last commit:

```bash
git checkout -- .
```

```bash
git reset -q
```

When `git diff --stat` and `git status --porcelain` show nothing, the release changes nothing for this project. When the user asked to add or drop the agent files, make that change first, as Step 4 describes for `<agents>`. Then tell the user that the release changes nothing else and stop.

## Step 6: Work from the diff

`git diff` now shows every line that the release changed, and every line of the project that the release's copy dropped. Go through it file by file:

```bash
git diff --stat
```

For each changed file, read what the project itself changed in it since the scaffold commit from Step 1:

```bash
git diff <scaffold_commit> HEAD -- <file>
```

A line that the project added or changed there is the project's own, so put it back into the release's copy, next to the release's change. A line that the scaffold commit already had is template text from an older release, so the release's copy replaces it. The usual project changes are its own sections in `README.md` and `CONTRIBUTING.md`, extra steps or jobs in a workflow, and its own entries in `.gitignore` or `.gitattributes`.

These files follow their own rules:

- **Version pins**: when the release and the project moved the same pin - an npm range, or the digest of a GitHub Action or a Docker image - keep the newer one. Renovate updates the project after the release is cut, so it is usually the project's. This lists the commits that moved the project past the release's pin, if there are any:

```bash
git log -S'<release_pin>' --oneline -- <file>
```

- **Branch filters**: the installer wrote the branches from Step 1 into every filter it sets, such as the `pull_request` filter of `test.yml` and the `push` filter of `draft-release-notes.yml`. Keep that, unless the project changed the filter since the scaffold commit: then keep the project's filter.
- **`scripts/eddy-tooling`**: take the release's copy as it is: projects use it from Eddy and never modify it. When the project had changed it, `git diff <scaffold_commit> HEAD -- scripts/eddy-tooling` shows the change: list it for the pull request description, as one that belongs in a patch for the `drevops/eddy-tooling` package in a `composer.dev.json` in the project root.
- **`package-lock.json`**: when the project keeps its own `package.json`, restore its lock file, then bring the lock file in line when `git diff -- package.json` prints anything:

```bash
git checkout HEAD -- package-lock.json
```

```bash
npm install --package-lock-only
```

- **A file that both the project and the release added**, such as a `.devcontainer/devcontainer.json` the project wrote before turning on Eddy's dev container: take the release's file, then carry over each setting the project's file adds, such as a feature, a mount or a step of its `postCreateCommand`.
- **A template file the project removed** shows up as a new file: remove it again, unless the release changed what it's for.

Then go through the files that Step 5 listed as ones the release doesn't ship. For each, list the commits that touched it:

```bash
git log --format='%h %s' -- <file>
```

A file that only the scaffold commit or an earlier scaffold update added is a template file the release dropped: remove it with `git rm`, and list the change the project made in it, if any, for the pull request. A file that a commit of the project's own added is the project's: keep it. Step 7 settles the files that the tooling supplies.

## Step 7: Run the post-update tasks

Each release below lists the tasks that a project needs once, when its update crosses that release: the installed version from Step 1 is older, and the release from Step 2 is that release or newer. Run them in order, oldest release first. With an unknown installed version, run each task whose condition the project meets.

### 5.0.0: The tooling package replaced `.devtools/`

Run this when the project has a `.devtools/` directory and git tracks no `scripts/eddy-tooling` in the scaffold commit. [The upgrade guide](https://eddy.drevops.com/updating/upgrading-from-4x) describes what changed:

```bash
git rm -r -q --ignore-unmatch .devtools .circleci 'scripts/*-cloudflared.sh'
```

```bash
rm -rf .claude/skills/update-consumer-drupal-extension-scaffold
```

The last directory holds the old update skill, or the 404 page the old `AGENTS.md` saved in its place. A change the project made in these files needs a new home: a `.devtools/` or Cloudflare hook change becomes a lifecycle script in `scripts/` or a patch for the `drevops/eddy-tooling` package in `composer.dev.json`, and CircleCI's deployment settings become GitHub Actions secrets and variables. Do not move them here - list the changed files in the pull request description. This lists the commits that touched them:

```bash
git log --oneline -- .devtools .circleci 'scripts/*-cloudflared.sh'
```

When the project has FunctionalJavascript tests, also bring their base class in line with the release's copy in `.artifacts/tmp/eddy-update/new/tests/src/FunctionalJavascript/<MachineName>FunctionalJavascriptTestBase.php`. Step 5 left `tests/` alone, so the class is still the one the project was created with. An old class either sends the local Chrome to an address that doesn't reach the webserver, or is a fatal error on Drupal 12. Find the class the template generated: `<MachineName>JsTestBase`, `<MachineName>FunctionalJavascriptTestBase` or, when the project renamed it, the class in `tests/src/FunctionalJavascript/` whose `setUp()` checks `CIRCLECI`. Change it as the "FunctionalJavascript tests" section of [the upgrade guide](https://eddy.drevops.com/updating/upgrading-from-4x#functionaljavascript-tests) describes:

- A class without `getMinkDriverArgs()`: replace the `CIRCLECI` check in `setUp()`, the comment above it included, with the release's base URL setup, and add the release's `getMinkDriverArgs()`.
- A class with `getMinkDriverArgs()`: declare `string|false` as its return type, drop the `CIRCLECI` check in `setUp()` but keep the base URL setup inside it, and change `.devtools/browser` to `eddy-browser-start` in a comment.

Keep the class's name, its `$modules` and `$defaultTheme`, and everything else the project added to it. Commit the change on its own after Step 11.

### 5.5.0: The tooling supplies the tool configuration

The tooling package supplies `.cspell.json`, `.eslintignore`, `.eslintrc.json`, `.npmrc`, `.prettierignore`, `.prettierrc.json`, `.stylelintrc.js`, `.twig-cs-fixer.php`, `jest.config.js`, `package-lock.json`, `package.json`, `phpcs.xml`, `phpstan.neon`, `phpunit.d10.xml`, `phpunit.xml` and `rector.php`, and the standard dev dependencies of `composer.dev.json`. A project copy of such a file replaces the tooling's copy as a whole, so a kept copy stays on the old template's configuration and never picks up the tooling's fixes.

Try removing every one of them in favour of the tooling's copy:

1. For each of these files that the project still holds, note what the project changed in it with `git diff <scaffold_commit> HEAD -- <file>`, such as a `testVersion`, an `ignoreErrors` entry or a skipped Rector rule. Then remove it with `git rm`, and `package-lock.json` with `package.json`.
2. `composer.dev.json`: keep a file that holds only what the project added or changed since the scaffold commit: its own packages and constraints in `require-dev`, a package it sets to `false`, its `extra.patches` and its `config`. Leave out the `drevops/eddy-tooling` constraint and `extra.eddy`, which nothing reads, and remove the file when nothing is left.
3. The project's own CSpell words: take the `words` of `git show HEAD:.cspell.json` that the scaffold commit's `.cspell.json` doesn't hold. Start the project's copy of the words file once Step 8 has installed the tooling, with `php vendor/bin/eddy-eject .cspell-project-words.txt`, add each word in lowercase, 1 per line, then remove duplicates and sort the lines byte by byte, as `LC_ALL=C sort -u` does.

Step 10 builds against the tooling's copies, and "Settle the tool configuration overrides" there brings back only the changes that the extension's code can't absorb.

### 5.6.0: The tooling ships the agent skills

`AGENTS.md` now points agents at the skills in `vendor/drevops/eddy-tooling/skills/`. An older `AGENTS.md` downloaded copies into `.claude/skills/`, where Claude Code still finds them, so a copy that git doesn't track goes. List the files git tracks there:

```bash
git ls-files .claude/skills
```

Remove the converter skill, which the tooling replaced with `create-drupalorg-project-page`, unless the listing names a file in it:

```bash
rm -rf .claude/skills/convert-drupal-project-page
```

Remove the update skill unless the listing names a file in it. You already read these steps, so removing the file you read them from changes nothing:

```bash
rm -rf .claude/skills/update-consumer-eddy
```

A directory that git tracks is the project's own copy: leave it, and list it for the pull request.

## Step 8: Refresh the tooling constraint

`scripts/.eddy-tooling-version` holds the `drevops/eddy-tooling` constraint that the project installs. The release doesn't ship it, so Step 5 left the project's copy alone. Refresh it to the newest tooling release on every update, after Step 7, since `scripts/eddy-tooling` reads `composer.dev.json`.

1. Note the old constraint, or that the project has no such file:

   ```bash
   cat scripts/.eddy-tooling-version
   ```

2. Remove the file:

   ```bash
   rm -f scripts/.eddy-tooling-version
   ```

3. Run the release's `scripts/eddy-tooling`. It installs the newest stable tooling release and records `~X.Y.Z` of it in the file:

   ```bash
   php scripts/eddy-tooling
   ```

   Confirm that it prints `Recorded ~X.Y.Z in scripts/.eddy-tooling-version.` When the install fails, such as on a patch for the package in `composer.dev.json` that no longer applies, stop and tell the user.

Note the old and the new constraint for the pull request description.

## Step 9: Repoint references to the example extension

Step 5 kept the example files out of the project, but the release's docs and configs can still name them. The generated `CONTRIBUTING.md`, for one, tells readers to extend `<MachineName>FunctionalJavascriptTestBase`, which a project whose base class has another name does not have. Grep the docs and the configs for every example name:

```bash
git grep -n -F -e '<MachineName>Service' -e '<MachineName>Form' -e '<MachineName>FunctionalTest' -e '<MachineName>FunctionalJavascriptTestBase' -e '<MachineName>SmokeFunctionalJavascriptTest' -e '<machine_name>.schema.yml' -e '<machine_name>.css' -e '<machine_name>.js' -e '<machine_name>.test.js' -e '-example.sh' -- CONTRIBUTING.md AGENTS.md README.md package.json jest.config.js .stylelintrc.js
```

`git grep` skips a listed file the project doesn't have, such as the `package.json` of a project without its own Node tooling. It exits 1 when no file names an example, and then there is nothing to repoint.

For each hit that names a file the project does not have, repoint it to the project's equivalent - such as its own FunctionalJavascript base class - or remove it. Do this on every update: no lint or test checks a class name in the docs, so Step 10 will not surface a stale one.

## Step 10: Build, lint, and test

Run the full build pipeline through the command wrapper detected in Step 1. With Ahoy, alone or next to a Makefile:

```bash
ahoy build
```

For a Makefile-only project:

```bash
make build
```

With neither wrapper, run the tooling commands separately. They are PHP scripts, so run them through `php` to match the permissions from Step 0:

```bash
php vendor/bin/eddy-assemble
```

```bash
php vendor/bin/eddy-start
```

```bash
php vendor/bin/eddy-provision
```

Then run linting and tests through the same wrapper - `ahoy lint` and `ahoy test`, or `make lint` and `make test` for a Makefile-only project:

```bash
ahoy lint
```

```bash
ahoy test
```

A project with neither wrapper has no local lint or test command, so its lint and tests run only in the pull request's CI (Step 12).

Both lint **warnings** and **errors** must be fixed - warnings are not accepted. Same applies to tests: all warnings and failures must be resolved before proceeding. Fix the issues in commits after Step 11.

### Settle the tool configuration overrides

When Step 7 removed a changed file that the tooling supplies, the build above ran against the tooling's copies, and the lint and the tests report what the project's changes used to allow. Make the extension pass them before bringing any change back. When the build itself fails on a removed file, such as a `package.json` that held an npm package the build needs, bring that change back first as step 3 describes, then build again:

1. Fix what they report in the extension's code, each kind of fix in a commit of its own. The usual ones are syntax newer than the PHP version that PHPCS checks with PHPCompatibility, such as `new Foo()->bar()` where `(new Foo())->bar()` works on every version; a function newer than that version, such as `array_any()`; Rector's changes, which `ahoy lint-fix` or `make lint-fix` applies; and PHPStan findings, such as an always-true `instanceof` that `treatPhpDocTypesAsCertain: false` was hiding.
2. For a finding the code has on purpose, such as a test fixture trait that the tests read through reflection, put an inline ignore with the identifier and the reason next to it, in place of the project's config-level ignore: `@phpstan-ignore trait.unused (read through reflection)` for PHPStan, `// phpcs:ignore <Sniff.Name> -- <reason>` for PHPCS.
3. Bring back a change only when the extension can't pass without it, or when it holds something the build needs that the tooling doesn't provide, such as a test suite, an environment variable or a bootstrap file of the project's own, or an npm package that the project's code uses. Start the file from the tooling's copy and reapply only that change, never the rest of the old copy:

   ```bash
   php vendor/bin/eddy-eject <file>
   ```

   `package.json` and `package-lock.json` come back as a pair: eject both, add the project's change to `package.json`, then bring the lock file in line with `npm install --package-lock-only`. Run the build, the lint and the tests again, and commit each file you brought back on its own.

A change that only makes a check stricter than the tooling's, such as a higher PHPStan level, passes without its file, so drop it too. A change for a path the extension doesn't have, such as an exclusion for a missing directory, goes too. Note each dropped change for the pull request, with the code changes that replaced it or that it needed none.

An override that the project kept in an earlier update stays as it is, unless the lint or the tests fail inside it, such as a `rector.php` that calls `withSetProviders()`, which the tooling's Rector no longer has. Then settle it the same way: note what it changes against the tooling's copy in `vendor/drevops/eddy-tooling/assets/`, remove it with `git rm`, run the build, the lint and the tests again, and follow the steps above.

Without a wrapper, the pull request's CI is the first to run the lint and the tests against the tooling's copies. Apply the same steps to what it reports.

### PHPStan baseline

The release's `phpstan.neon` includes `phpstan-baseline.neon` from the project root, the file that Drupal.org GitLab CI reads. When the project kept a baseline under another name, rename it to `phpstan-baseline.neon` with `git mv`, and list the rename for the pull request. After the fixes above, regenerate it with the `phpstan-baseline` command, so its paths are relative to the extension. Regenerated any earlier, it takes in the findings that the tooling's `phpstan.neon` reports, which belong in the code.

### A new Drupal major

The build above uses the project's default major, the newest major in the `core_version_requirement` of its `.info.yml` that has a stable release. When the user asked to add a major, first add `^<major>` to `core_version_requirement` in every `*.info.yml` the project tracks, submodules and test modules included, in a commit of its own. A submodule the tests enable fails to install without it. This lists them:

```bash
git ls-files '*.info.yml'
```

For Drupal 12, also make the other changes in the "Drupal 12" section of [the upgrade guide](https://eddy.drevops.com/updating/upgrading-from-4x#drupal-12): `string|false` as the return type of every `getMinkDriverArgs()` override that the project's tests still have without it, and the PHPUnit attributes that the next section describes.

Then build, lint and test that major as well, with `DRUPAL_VERSION` set to it:

```bash
DRUPAL_VERSION=<major> ahoy build
```

Then run `ahoy lint` and `ahoy test` again. Without a wrapper, put `DRUPAL_VERSION=<major>` in front of `php vendor/bin/eddy-assemble`.

Drupal 12 requires PHP 8.5. On an older PHP, the build stops before it changes anything and says which PHP the release needs. Don't work around it: tell the user, and leave that major to the pull request's CI. A dropped major needs no change for the build, so leave `core_version_requirement` as it is and mention the choice in the pull request.

### PHPUnit doc-comment deprecations

Drupal 10 runs PHPUnit 9.6, which reads only doc-comment annotations such as `@covers`, `@group` and `@dataProvider`. PHPUnit 11 (used by Drupal 11) reports those annotations as deprecated, and PHPUnit 12 (used by Drupal 12) ignores them entirely. **Keep both forms** of the 2 annotations that affect which tests run and how, the way the scaffold's example tests do: `@group` with `#[Group]`, and `@dataProvider` with `#[DataProvider]`. Do not drop the attributes: a test that relies on a doc-comment `@dataProvider` alone loses its data provider on Drupal 12. `@covers` and `@coversDefaultClass` only narrow code coverage, so the example tests keep them as annotations without an attribute. Kernel, Functional and FunctionalJavascript test classes also need `#[RunTestsInSeparateProcesses]`, which the example tests carry without an annotation: Drupal 11.3 deprecates a test class without it, and Drupal 12 throws an exception.

## Step 11: Review and commit

Review all changes with `git diff` and `git status`. Pay attention to:

- **PHP versions**: the `drevops/eddy-tooling` package requires the PHP version that the `require.php` of `vendor/drevops/eddy-tooling/composer.json` names, so a job in `.github/workflows/test.yml` with a lower `php-version` fails at "Install the tooling". List those jobs for the pull request and tell the user about them. Leave them as they are: raising them drops a PHP version the extension tests, and that's the user's call.
- **README.md and CONTRIBUTING.md**: they follow the release's structure, with the project's values and sections. The project's own sections (e.g., "Use case", "How it works", "Installation") sit between the header and the "Contributing" section, badges appear only for the tools the project uses, the Drupal majors it tests and the PHP versions those majors support, and the Eddy link at the bottom points to the Eddy repo. A stub section that the release added, such as "Post-installation", stays for the maintainer to fill.

Stage every change to a tracked file and every removal, `.claude/settings.json` included:

```bash
git add -u
```

Then list the untracked files:

```bash
git status --porcelain
```

Stage each `??` path that the release added, such as `RELEASING.md`, by its path with `git add <path>`. Leave the untracked files under `.claude/` and `.idea/` out: they are the user's local files.

Commit with this message:

```text
Updated scaffold to <version>.
```

Keep this message as it is: the next update reads the installed version from it in Step 1. Commit each fix that Steps 7 and 10 make on its own after it.

Then remove the scratch directory:

```bash
rm -rf .artifacts/tmp/eddy-update
```

```bash
find .artifacts -type d -empty -delete
```

## Step 12: Open PR

### Check what the pull request deploys

Run this when `.github/workflows/deploy.yml` on the default branch, as `git show origin/<main_branch>:.github/workflows/deploy.yml` prints it with the default branch from Step 1, reads the `DEPLOY_PROCEED` secret but not `vars.DEPLOY_PROCEED`. Some releases with such a workflow deploy after every successful test run, a pull request's included: they push the default branch to a branch of the deploy remote named after the pull request's branch, or to the branch a `DEPLOY_BRANCH` repository variable names. GitHub runs that workflow from the copy on the default branch, so this update's own pull request deploys the old way until it merges.

List the repository's Actions secrets, then the organization secrets the repository can read:

```bash
gh secret list
```

```bash
gh api 'repos/{owner}/{repo}/actions/organization-secrets' --jq '.secrets[].name'
```

`gh` fills in `{owner}` and `{repo}` from the current repository. A name in either list counts as a secret below. When `DEPLOY_REMOTE` isn't a secret, the project doesn't deploy, so carry on. When `DEPLOY_REMOTE` is a secret but `DEPLOY_PROCEED` isn't, the old `deploy.yml` can't push, so carry on too. Otherwise, or when either command fails, stop before pushing.

The old `deploy.yml` reads only the `DEPLOY_PROCEED` secret. What to ask the user depends on the updated `.github/workflows/deploy.yml`, which runs after the merge:

- When it reads `vars.DEPLOY_PROCEED`, ask the user to add a `DEPLOY_PROCEED` variable set to `1` under **Settings** -> **Secrets and variables** -> **Actions** -> **Variables**. Then ask them to delete the repository secret, or to remove the repository from the access of the organization secret, which other repositories share. Run both lists again after the user replies, and push once `DEPLOY_PROCEED` is gone from both.
- Otherwise, ask the user to set the `DEPLOY_PROCEED` secret to `0` now, and back to `1` just before merging.

The skill can't read a secret's value, so also push when the user confirms the secret is `0` or tells you to push anyway.

### Check where DEPLOY_PROCEED is set

Run this for every project whose updated `.github/workflows/deploy.yml` reads `vars.DEPLOY_PROCEED`. Run both lists from the check above, unless it just ran them. When either list still holds `DEPLOY_PROCEED`, the workflow reads the secret as a fallback until the release its warning names, and warns on every `Deploy` run. GitHub masks the secret's value in the log, so a value of `1` hides every `1` there.

### Open the pull request

Push the branch and open a pull request. Use the `/open-pr` skill or create the PR manually with a summary of all changes. Include the project changes you put back by judgment in Step 6, the template files it removed, the post-update tasks that Step 7 ran and what each changed, the old and the new tooling constraint from Step 8, each tool configuration override that Step 10 brought back with the reason the code couldn't absorb it, each change it dropped with the code changes that replaced it, the downloaded skill copies Step 7 left because git tracks them, the jobs below the tooling's PHP version from Step 11, and a new major that Step 10 left to CI.

Branch protection matches required checks by job label. When the update changes the label of a job in `.github/workflows/`, list each old label with its new label in the description. Tell the user to require the new labels and drop the old ones before merging, because an old required check never reports and blocks the pull request.

When the `DEPLOY_PROCEED` check above found the secret, end the description with: just before merging, add a `DEPLOY_PROCEED` repository variable set to `1`, or `0` to keep deployment off. Then delete the repository secret, or remove the repository from the access of the organization secret. When the updated `deploy.yml` doesn't read the variable and the user set the secret to `0`, end it with: set the `DEPLOY_PROCEED` secret back to `1` just before merging.

When the deployment check above found `DEPLOY_REMOTE`, also end the description with what's left after the merge:

- After merging, delete the branches that earlier pull requests left on the deploy remote. Each is named after a pull request's branch: `gh pr list --state all --limit 1000 --json headRefName --jq '.[].headRefName'` lists those names, and `git ls-remote --heads <deploy remote>` lists the remote's branches. Delete each match with `git push <deploy remote> --delete <branch>`, but keep the branches the project releases from, such as `1.x`, and the one `DEPLOY_BRANCH` names.

## Important notes

- The installer picks and verifies the release: `https://eddy.drevops.com/install` for the latest one, or the installer attached to the release the user named. Use the version that `--version` prints verbatim, start without asking the user to confirm it, and stop when the project is already on that release or a newer one, unless the user asked to add or drop a Drupal major.
- The installer refuses to run in the project root, so it runs in the scratch directory and Step 5 copies its render over the project.
- Never overwrite the extension's own code (`src/`, `tests/`, `config/`, `*.module`, etc.). Edit it only for the post-update tasks of Step 7, the code changes a new Drupal major needs and the fixes Step 10 calls for.
- After the copy, always verify branch references match the project.
- A project whose `deploy.yml` reads only the `DEPLOY_PROCEED` secret can deploy this update's pull request until it merges. Never push its branch while the `DEPLOY_PROCEED` secret exists, unless the user confirms it's `0` or says to push anyway (Step 12).
- Run the full test suite before opening the PR to catch regressions.
- Prefer `ahoy` or `Makefile` commands over running tools directly. For example, use `ahoy lint` instead of `composer lint`, `ahoy test` instead of `composer test`, `ahoy build` instead of running `vendor/bin/eddy-*` commands manually. Only fall back to direct commands when no `ahoy` or `Makefile` equivalent exists.

## Working directory rules

- **Never `cd` into the `build/` directory** to run commands. All commands (`ahoy lint`, `ahoy test`, `ahoy build`, etc.) must be run from the project root directory.
- The installer is the only command that runs outside the project root: Step 4 runs it from inside `new`, then `cd` back.
- **Never use absolute paths** to run commands. Use relative paths or let `ahoy`/`make` handle path resolution.

## Command pattern rules

Commands must start with a simple keyword that matches the allowed permission prefixes (e.g., `git`, `php`, `cp`, `ahoy`). The `rm` entries from Step 0 are exact commands, so run each `rm` command exactly as written. Avoid patterns that trigger CLI approval prompts:

NEVER use compound or composite commands in a single Bash tool call. Every Bash call must contain exactly ONE simple command. No exceptions.

**NEVER use:** `&&`, `||`, `;`, `|`, `<<<`, `$(...)`, heredocs.

**ALWAYS:**
- Use multiple separate Bash tool calls, one command per call
- Use non-interactive flags or env vars for scripts that support them (e.g. `composer --no-interaction`, `INSTALL_*` for `install.php`)
- For git commits, use: `git commit -m "Message here."`
