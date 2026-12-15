---
name: update-consumer-eddy
description: Update a Drupal extension project to the latest version of Eddy
user-invocable: true
---

# Update Eddy

When this skill is triggered, follow the steps below to update the current project's infrastructure to the latest version of [Eddy](https://github.com/drevops/eddy).

The update is a 3-way merge. It renders the release the project is on and the new release with the project's own answers, then applies the difference between the 2 renders to the project. What the project changed on top of the template stays - its own files, the versions Renovate bumped, notes in its docs - and only lines that both sides changed come up as conflicts. Files git ignores, such as `.env` and `build/`, are never touched.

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
  "Bash(rm -rf .artifacts/tmp/eddy-update/base)",
  "Bash(rm -rf .claude/skills/convert-drupal-project-page)",
  "Bash(rm -rf .claude/skills/update-consumer-drupal-extension-scaffold)",
  "Bash(rm -rf .claude/skills/update-consumer-eddy)",
  "Bash(rm -f scripts/.eddy-tooling-version)",
  "Bash(tar:*)"
]
```

Each `rm` entry is 1 exact command the skill runs, with no wildcard, so none of them approves removing anything else: the scratch directory in Steps 4 and 12, the base render in Step 5, the downloaded skill copies and the tooling constraint in Step 8 and the old update skill directory in Step 9. When `permissions.allow` also holds `Bash(rm:*)`, tell the user that the skill doesn't need it, so they can remove it if nothing else does.

If any entries were added, tell the user what was added and ask them to restart the session. Permissions are loaded at startup, so changes made mid-session do not take effect. **STOP here and do not continue** - the user must restart Claude Code and re-invoke the skill for the new permissions to apply.

Claude Code can refuse the write: its auto mode blocks an agent from granting itself permissions. In that case, print the missing entries as a JSON list for the user to add to `permissions.allow` themselves. If the session runs commands without asking for approval anyway, as auto mode does, proceed to Step 1 without them. Otherwise stop, and ask the user to add the entries and restart Claude Code.

If all entries are already present, proceed to Step 1.

## Step 1: Detect current project settings

The update applies to the default branch as it is on the remote, so read every answer from there, not from whatever happens to be checked out. A pull can bring in new settings, or a newer scaffold update that changes the base of the merge.

Detect the **default branch** of the repository (not the current checkout):

```bash
git symbolic-ref --short refs/remotes/origin/HEAD
```

Strip the `origin/` prefix from the result. If `origin/HEAD` is not set, fall back to the branch configured in `.github/workflows/test.yml`.

Check that nothing is pending:

```bash
git status --porcelain
```

The only lines allowed are untracked paths (`??`) under `.claude/` or `.idea/`. Anything else - a change to a tracked file anywhere, or an untracked file elsewhere - would block the merge in Step 7 or end up in the update commit, so stop and ask the user to commit or stash it first. Files git ignores, such as `.env` and `build/`, do not show up here, and the update never touches them.

Switch to the default branch and pull the latest changes:

```bash
git checkout <main_branch>
```

```bash
git pull
```

Then read the project to determine the answers for the installation script:

1. **Name**: Read from `*.info.yml` - the `name` field.
2. **Machine name**: The `*.info.yml` filename without extension.
3. **Type**: `module` or `theme` - from the `type` field in `*.info.yml`.
4. **CI provider**: `gha` if `.github/workflows/` exists, `circleci` if `.circleci/` exists. Only an installer whose `--help` lists a CI provider variable reads it.
5. **Command wrapper**: `ahoy` if `.ahoy.yml` exists and `makefile` if `Makefile` exists - `ahoy,makefile` when both exist, and an empty string when neither does.
6. **Drupal versions**: the Drupal majors in the CI matrix - the `drupal-version` values in `.github/workflows/test.yml`, or the `DRUPAL_VERSION` values in `.circleci/config.yml` for a project that still uses CircleCI - as a comma-separated list (e.g. `10,11`).
7. **Tools**: every tool that one of its marks still shows. Releases that ship the tool configuration in the tooling leave no configuration file in the project, so a tool's CI step in `.github/workflows/test.yml` or its line in the tool list of `CONTRIBUTING.md` marks it there. Older releases keep the file. The tools and their marks are `phpcs` (`phpcs.xml`, or the `Lint code with PHPCS` step), `phpstan` (`phpstan.neon`, or the `Lint code with PHPStan` step), `rector` (`rector.php`, or the `Lint code with Rector` step), `twigcs` (`.twig-cs-fixer.php`, or the `Lint code with Twig CS Fixer` step), `sdc_devel` (`drupal/sdc_devel` in the `require-dev` of `composer.dev.json`, or the `Validate Single Directory Components` step), `eslint` (`.eslintrc.json`, or the `- ESLint checks JavaScript code.` line of `CONTRIBUTING.md`), `stylelint` (`.stylelintrc.js`, or the `- Stylelint checks CSS code.` line of `CONTRIBUTING.md`), `cspell` (`.cspell.json`, or the `Lint code with CSpell` step), `jest` (`jest.config.js`, or the `Run JavaScript tests` step), `phpunit` (`phpunit.xml`, or the `Run tests` step), `functional_javascript` (a `tests/src/FunctionalJavascript/` directory), `renovate` (`renovate.json`), `audit` (`.github/workflows/audit.yml`), `release_drafter` (`.github/workflows/draft-release-notes.yml`), `assign_author` (`.github/workflows/assign-author.yml`) and `pr_template` (`.github/PULL_REQUEST_TEMPLATE.md`). The `functional-javascript` test suite in `phpunit.xml` doesn't tell whether the project has FunctionalJavascript tests: some releases ship it with or without them, and a project can delete its tests and keep the suite.
8. **Renovate automerge**: `false` if the top-level `automerge` of `renovate.json` is `false`, `true` otherwise, including a project without `renovate.json`. Read only the top-level key: the `automerge` inside `lockFileMaintenance` and the package rules is `false` in every project. Releases before the one that added the question don't ask, so the base render always turns automerge on.
9. **Dev container**: `true` if `.devcontainer/devcontainer.json` exists, `false` otherwise. Releases before the one that added the question don't ask, so the base render never has the file.
10. **Agent files**: `true` if `AGENTS.md` exists, `false` otherwise. Releases before the one that added the question don't ask, so their base render always has `AGENTS.md`, `CLAUDE.md` and `.claude/settings.json`. Their deletion in the project then merges cleanly against the new render, which lacks them too.
11. **Cloudflare**: `true` if `scripts/start-cloudflared.sh` exists, `false` otherwise. Only an installer whose `--help` lists a Cloudflare variable reads it. Later releases run the tunnel from the tooling package.
12. **GitHub repository**: the `owner/name` of the project's GitHub repository, such as `AlexSkrypnyk/drupal_helpers`, which the README badges point to:

```bash
gh repo view --json nameWithOwner --jq .nameWithOwner
```

13. **Workflow branches**: the branches that the `push` trigger of `.github/workflows/test.yml` filters on, the entries under `on.push.branches`, as a comma-separated list (e.g. `1.x,2.x`). Take each entry as written, quotes included, the way `install.php` reads it: a pattern such as `'*.x'` is not valid YAML without its quotes. Use an empty string when there's no such filter, such as in a project that still uses CircleCI.

These answers describe the project as it is now, and Step 5 renders the installed version with them unchanged. When the user asks to add a Drupal major, such as "include Drupal 12", or to drop one, change the Drupal versions for Step 4 only. Step 7 applies the difference between the 2 renders, so the project gains or loses the major's CI jobs, badges and docs only when the 2 renders disagree on it. For Drupal 10 that includes `phpunit.d10.xml`, so dropping Drupal 10 removes the file.

Also detect the **installed version** - the Eddy release the project was created from or last updated to, which Step 5 renders as the base of the merge. Take `extra.eddy.version` from `composer.dev.json`, which older releases record. Otherwise list the commits that updated the scaffold, newest first:

```bash
git log -i --grep=scaffold --format='%h %s'
```

Take the version from the newest subject that names one, such as `Updated scaffold to X.Y.Z.`, with or without a pull request number after it. When neither source names a version, the installed version is unknown.

Also note whether the project comes from a release before the tooling package: it has a `.devtools/` directory, and git tracks no `scripts/eddy-tooling`. A project with `scripts/eddy-tooling` is on a release with the tooling package, so a `.devtools/` directory there is its own. Steps 9 and 12 depend on this.

A version that ends in `-<count>-g<hash>`, such as `X.Y.Z-3-g1a2b3c4`, comes from a branch download rather than a release. `git describe` printed it for the commit the project was created from: the last tag before that commit (`X.Y.Z`), the number of commits after the tag (`3`) and, after the `g`, the abbreviated hash of the commit (`1a2b3c4`). Wherever a later step compares the installed version with a release, compare the tag: the project already has the release with that tag, and a later release is newer. No release carries such a version, so Steps 4 and 5 download the archive of the commit instead.

## Step 2: Get the latest published scaffold version

```bash
gh release list --repo drevops/eddy --exclude-drafts --exclude-pre-releases --limit 10
```

`--exclude-drafts` is mandatory. Draft releases are unpublished work in progress and must never be selected, even when they carry the highest version number. `--exclude-pre-releases` skips the releases marked as pre-releases on GitHub, so a project moves to one only when its maintainer asks for it. It goes by that mark, not by the tag: the list still includes a release published without the mark, even when its tag carries a pre-release suffix such as `-alpha2` or `-rc1`.

Take the release with the highest version from that list. It is usually the topmost, but the list is ordered by publication date, and a patch for an older line can be published after a newer release. Use its tag **verbatim** - exactly as printed, including any prefix - for the branch name, the download and the commit message. Never reformat, shorten or normalise it.

Do not ask the user to confirm the version. If the user named a version when invoking the skill, use that version verbatim and skip the lookup, whether or not it is a pre-release.

Compare the version with the installed version from Step 1, or with its tag when it comes from a branch download. When the project is already on that release or a newer one - such as a pre-release it moved to on purpose - tell the user there is nothing newer to update to and stop: a merge from a newer base would apply the difference backwards. The exception is a user who asked to add or drop a Drupal major, to add the dev container, or to add or drop the agent files: take the installed version as the release instead, so the update changes only what the user asked for.

## Step 3: Create the feature branch

Create and switch to a new feature branch off the default branch that Step 1 checked out and pulled. Use the release tag verbatim, as printed in Step 2 (e.g., `X.Y.Z`):

```bash
git checkout -b feature/update-eddy-<version>
```

This step is **mandatory** - never apply scaffold changes directly to the default branch.

## Step 4: Render the release

The installer rewrites every file under the directory it runs in, so it never runs in the project root. It runs on a copy of the release in a scratch directory instead, and Step 7 merges the result into the project.

1. Remove any scratch directory an earlier run left behind, then create the scratch directories. Renders extracted over old ones would keep files that the releases never shipped:

```bash
rm -rf .artifacts/tmp/eddy-update
```

```bash
mkdir -p .artifacts/tmp/eddy-update/base .artifacts/tmp/eddy-update/new
```

2. Write `.artifacts/tmp/eddy-update/.gitignore` with the single line `*`. Git then ignores the scratch directory, so `git status` never lists it and `git add -A` never stages it.

3. Download the release archive and extract it into `new` (not a git clone - the archive expands the version in `install.php`):

```bash
gh release download <version> --repo drevops/eddy --archive tar.gz --output .artifacts/tmp/eddy-update/new.tar.gz
```

Step 2 takes a version from a branch download as the release only when the user asks to add or drop a Drupal major, to add the dev container, or to add or drop the agent files. That version has no release, so download the archive of its commit instead, with `<commit>` the hash after the `g` (see Step 1):

```bash
curl -fsSL -o .artifacts/tmp/eddy-update/new.tar.gz https://github.com/drevops/eddy/archive/<commit>.tar.gz
```

Then extract the archive:

```bash
tar -xzf .artifacts/tmp/eddy-update/new.tar.gz --strip-components=1 -C .artifacts/tmp/eddy-update/new
```

When the extracted release holds no `scripts/eddy-tooling`, it comes from before the tooling package, and Steps 8 and 9 need that file. Stop and tell the user that this skill updates a project only to a release with the tooling package.

4. Run the installer from the root of the render, with `INSTALL_REMOVE_SELF=true` and `INSTALL_PROCEED=true` to auto-accept the confirmations, then return to the project root. The commands below run `.eddy/installer/install.php`. When the render holds no such file, run the script that the paragraphs after them name instead. Run these 3 commands one after another, never in parallel, so the installer starts only once the shell is inside the render:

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
php .eddy/installer/install.php
```

```bash
cd ../../../..
```

If the installer fails, still `cd` back to the project root, then stop and report the error: there is nothing to merge without the render.

Wrap every value in single quotes, never double quotes. The values come from the project's own files, and double quotes still expand `$(...)`, backticks and `$VAR`. Write a single quote inside a value as `'\''`, so `O'Brien` becomes `'O'\''Brien'`.

**Every one of these variables is mandatory.** A prompt with no matching variable is not silently defaulted - it falls through to the interactive input loop and reads `STDIN`, which never returns under automation. Derive each value from the project's detected settings, and run `php .eddy/installer/install.php --help` for the full list and accepted values if the prompts change in a future release.

When the render holds no `.eddy/installer/install.php`, the release ships its installer under another name. Take the first of these that the render's root holds: `install.php`, then `init.php`. Run it with `--help` first, and run it with the variable prefix its help lists in place of `INSTALL_`. When its help lists a variable that the command above doesn't set, such as the CI provider or the Cloudflare tunnel scripts, pass it too, with the value from Step 1. A variable that an installer doesn't list is one it ignores.

`INSTALL_EXAMPLES=false` drops the scaffold's example lifecycle scripts. The project's own hooks in `scripts/` never take part in the merge, so they stay as they are.

`INSTALL_GITHUB=false` keeps the render off GitHub when `EDDY_GITHUB_TOKEN` is set in your shell. A release that doesn't read it ignores it.

`<renovate_automerge>` is the Renovate automerge answer from Step 1: `false` keeps `"automerge": false` in the render's `renovate.json`, so the update leaves the project's choice alone. The installer asks only when `<tools>` holds `renovate`, and ignores the variable otherwise.

`<devcontainer>` is the dev container answer from Step 1: `true` keeps `.devcontainer/devcontainer.json` and `false` leaves it out. When the user asks to add the dev container, pass `true` here only.

`<agents>` is the agent files answer from Step 1: `true` keeps `AGENTS.md`, `CLAUDE.md` and `.claude/settings.json`, and `false` leaves them out. When the user asks to add or drop the agent files, pass `true` or `false` here only. A release that doesn't ask renders the files whatever the answer, so the merge can miss the change. After Step 7, take any of the 3 files the project still lacks from `new` when the user asked to add them, and remove any it still has when the user asked to drop them.

`<command_wrapper>` accepts a comma-separated list (`ahoy`, `makefile`, or `ahoy,makefile`), or an empty string for neither.

`<drupal_version>` is a comma-separated list of Drupal majors to target (e.g. `11`, `10,11` or `11,12`): the list from Step 1, with any major the user asked to add or drop. `<tools>` is a comma-separated list of the tools to keep - list every tool the project still uses, since anything omitted is removed.

`<repository>` is the GitHub repository from Step 1. Without it, the badges in the render name the machine name as both the owner and the repository, and every release that changes a badge conflicts with the project's real values. A release that doesn't read `INSTALL_GITHUB_REPOSITORY` ignores it and renders the machine name.

`<branches>` is the list of workflow branches from Step 1. The render runs where `install.php` finds no committed `test.yml`, so without the list it writes `1.x` into the branch filters it sets, and a filter that the release adds there would bring `1.x` into the project. A release that doesn't read `INSTALL_BRANCHES` ignores it and filters on `1.x`.

## Step 5: Render the installed version

Step 7 merges against a render of the version the project is on, which is how it tells the project's own changes to the template's files apart from the new release's.

Skip this step and leave `base` empty when Step 1 found no installed version. Step 7 then merges without a base. Also leave `base` empty when the installer of that version lists no variables in its `--help`: it reads no answers from the environment, so it can't render without prompts.

Otherwise render the installed version into `base` the way Step 4 renders the new release:

```bash
gh release download <installed_version> --repo drevops/eddy --archive tar.gz --output .artifacts/tmp/eddy-update/base.tar.gz
```

For a version from a branch download, render its commit, not its tag: a render of the tag lacks the commits after it, so the merge would count their changes as the project's own. Download the archive of the commit instead, as Step 4 does:

```bash
curl -fsSL -o .artifacts/tmp/eddy-update/base.tar.gz https://github.com/drevops/eddy/archive/<commit>.tar.gz
```

Then extract the archive and enter the render:

```bash
tar -xzf .artifacts/tmp/eddy-update/base.tar.gz --strip-components=1 -C .artifacts/tmp/eddy-update/base
```

```bash
cd .artifacts/tmp/eddy-update/base
```

Run the installer of that version here with the answers from Step 1 as they are, `INSTALL_GITHUB_REPOSITORY` and `INSTALL_BRANCHES` included, under the script name and prefix that version uses (see Step 4), then return to the project root. As in Step 4, run each command only after the previous one finishes:

```bash
cd ../../../..
```

The Drupal versions stay the ones the project tests now, even when Step 4 adds or drops a major. With the change in both renders, the merge would apply none of it. Pass only the majors and the tools that the `--help` of the installed version's installer lists (see Step 4 for the script name and prefix). An installer can reject a value it doesn't know, such as a newer Drupal major or a tool added later, and Step 7 then runs without a base.

With the same branches in both renders, the merge leaves the project's branch filters alone. An installer that doesn't list `INSTALL_BRANCHES` filters on `1.x`, so with such a base, a branch filter that differs from the project's `push` branches, such as a `pull_request` filter, can conflict in Step 8.

If the download or the installer fails, return to the project root, empty `base` and carry on without a base:

```bash
rm -rf .artifacts/tmp/eddy-update/base
```

```bash
mkdir .artifacts/tmp/eddy-update/base
```

## Step 6: Keep the extension's own files out of the merge

The scaffold ships a complete example extension - sample service, form, tests, assets, config schema and lifecycle scripts - so that the template runs standalone. Those paths hold the project's own code, so Step 7 leaves them out of both renders' commits with these exclude pathspecs, `<machine_name>` replaced:

```text
':!src' ':!tests' ':!config' ':!css' ':!js' ':!composer.json' ':!logo.png' ':!<machine_name>.*' ':!scripts/*-example.sh'
```

The merge then never touches the project's code, none of the examples reach the project, and nothing has to be deleted from the renders. `<machine_name>.*` covers the renamed `.info.yml`, `.module`, `.install`, `.libraries.yml`, `.links.menu.yml`, `.routing.yml`, `.services.yml` and `.theme` files. `composer.json` holds the project's own dependencies, and `logo.png` is a placeholder the installer downloads.

## Step 7: Merge the release into the project

Commit the 2 renders to a throwaway repository - the installed version first, the new release on top - and cherry-pick the second commit into the project. Git merges every file 3 ways: it takes the lines only the release changed, keeps the lines only the project changed, and marks the lines both changed as conflicts. Files the release added appear, files it removed go, and files only the project has are never touched.

```bash
git -C .artifacts/tmp/eddy-update init -q
```

```bash
git -C .artifacts/tmp/eddy-update/base --git-dir=../.git --work-tree=. -c core.excludesFile=/dev/null add -A -- . ':!src' ':!tests' ':!config' ':!css' ':!js' ':!composer.json' ':!logo.png' ':!<machine_name>.*' ':!scripts/*-example.sh'
```

```bash
git -C .artifacts/tmp/eddy-update -c user.name=Eddy -c user.email=eddy@example.com commit -q --allow-empty --no-verify --no-gpg-sign -m 'Base'
```

```bash
git -C .artifacts/tmp/eddy-update/new --git-dir=../.git --work-tree=. -c core.excludesFile=/dev/null add -A -- . ':!src' ':!tests' ':!config' ':!css' ':!js' ':!composer.json' ':!logo.png' ':!<machine_name>.*' ':!scripts/*-example.sh'
```

```bash
git -C .artifacts/tmp/eddy-update -c user.name=Eddy -c user.email=eddy@example.com commit -q --no-verify --no-gpg-sign -m 'Eddy <version>'
```

```bash
git fetch -q .artifacts/tmp/eddy-update HEAD
```

```bash
git -c merge.conflictStyle=zdiff3 cherry-pick --no-commit -X no-renames FETCH_HEAD
```

The identity, the flags that skip commit hooks and signing, and the empty `core.excludesFile` keep the throwaway commits independent of the user's git setup. Without the last one, a pattern in the user's global excludes file that matches a template file, such as `CLAUDE.md`, keeps that file out of both commits, and the release's changes to it never reach the project. Each `add` runs inside its render, with the throwaway repository's `.git` 1 level up, so the pathspecs after `--` resolve against the render's root: `.` stages the whole render, and each `:!` entry leaves out a path from Step 6. Neither commit reaches the project's history: `--no-commit` stages the merged result instead. `-X no-renames` stops git from pairing a file the release removed with an unrelated file it added. The conflict style shows the base between the 2 sides of every conflict. It needs git 2.35 or newer - with an older git, set `merge.conflictStyle=diff3` instead, which shows the same base around larger regions. Without a base, run the cherry-pick without the `-c` option: there is no base to show, and the default style splits the differences in a file into separate conflicts instead of 1 conflict per file.

A cherry-pick with conflicts exits non-zero and lists them, and Step 8 resolves them. If the second commit finds nothing to commit, the 2 renders are identical, so the release changes nothing for this project. When the user asked to add or drop the agent files, first make that change as Step 4 describes for `<agents>`. Then tell the user that the release changes nothing else and stop.

Without a base, the first commit is empty. Every file the project shares with the release then conflicts wherever the 2 differ, and files the older release had but the new one dropped stay in the project: Step 9 removes the ones the tooling package replaced, and Step 11 lists the rest.

## Step 8: Resolve the conflicts

List the conflicted files:

```bash
git diff --name-only --diff-filter=U
```

In each conflict, the lines after `<<<<<<< HEAD` are the project's and the lines after `=======` are the release's. With a base, the lines after `|||||||` show the base between them. Resolve every conflict in place:

- With a base, compare each side with it to see what each side changed. Keep the project's change and apply the release's change next to it. Where the project's side only holds older template text - wording or formatting from an earlier release that the project never edited - take the release's side.
- Without a base, judge each difference from the 2 sides alone: keep what is specific to the project and take the release's text for the rest.
- When both sides moved the same version pin - an npm range, or the digest of a GitHub Action or a Docker image - keep the newer one. Renovate updates the project after the release is cut, so it is usually the project's. This lists the commits that moved the project past the release's pin, if there are any:

```bash
git log -S'<release_pin>' --oneline -- <file>
```

- In a workflow's branch filter, keep the project's branches. The installer writes the branches from Step 1 into both renders, or `1.x` into a base whose installer doesn't read `INSTALL_BRANCHES` (see Step 5), so the release never brings branches of its own.
- Leave `package-lock.json` to the lock file step below.
- A file the release removed and the project changed (`UD` in `git status --porcelain`) goes with the release: remove it with `git rm`, and note it for the pull request as a change that needs a new home (see Step 9).
- A file that the tooling now supplies goes too, even when the project changed it: `.cspell.json`, `.eslintignore`, `.eslintrc.json`, `.npmrc`, `.prettierignore`, `.prettierrc.json`, `.stylelintrc.js`, `.twig-cs-fixer.php`, `jest.config.js`, `package-lock.json`, `package.json`, `phpcs.xml`, `phpstan.neon`, `phpunit.d10.xml`, `phpunit.xml` and `rector.php`. A project copy replaces the tooling's copy as a whole, so a kept copy stays on the old template's configuration and never picks up the tooling's fixes. When the tooling moves a tool forward, it can break the build outright, such as a `rector.php` that calls a method the tooling's Rector no longer has. Before you remove a changed file, compare `git show HEAD:<file>` with the base render's copy in `.artifacts/tmp/eddy-update/base/<file>`, and note each change the project made, such as a `testVersion`, an `ignoreErrors` entry or a skipped Rector rule. Then remove it with `git rm`, and `package-lock.json` with `package.json`. Step 13 builds against the tooling's copies, fixes what they report in the extension's code, and brings back only the changes that code can't absorb (see "Settle the tool configuration overrides" there). `composer.dev.json` follows the next bullet instead.
- A release without `composer.dev.json` leaves the standard dev dependencies to the tooling. When the project's file differs from the base render, keep a `composer.dev.json` that holds only what the project added or changed against the base render: its own packages and constraints in `require-dev`, a package it sets to `false`, its `extra.patches` and its `config`. Leave out the `drevops/eddy-tooling` constraint and `extra.eddy`, which nothing reads. The refreshed `scripts/.eddy-tooling-version` replaces that constraint (see "Refresh the tooling constraint" below), so when the project set its own, note the dropped constraint for the pull request. Remove the file when nothing is left.
- A template file the project removed and the release changed (`DU`) stays removed: remove it with `git rm`.
- A file that both the project and the release added (`AA`), such as a `.devcontainer/devcontainer.json` the project wrote before turning on Eddy's dev container, has no base to compare with. Take the release's file, then carry over each setting the project's file adds, such as a feature, a mount or a step of its `postCreateCommand`.

Resolve each conflict by editing it. Restoring a whole file, as the lock file step does or with `git checkout --ours` or `--theirs`, loses the changes that merged cleanly from the other side, so do it for nothing but the lock file and `scripts/eddy-tooling`. While `.gitattributes` holds conflicts, git warns that its conflict markers are not valid attribute names, so resolve it first.

Then settle `package-lock.json`, whether or not it conflicted, when the project keeps `package.json`. A lock file never merges as text: even a merge that found no conflict in it can leave it out of step with `package.json`. When the project has one, restore the project's copy:

```bash
git checkout HEAD -- package-lock.json
```

If the merged `package.json` differs from the project's (`git diff HEAD -- package.json` prints anything), bring the lock file in line with it:

```bash
npm install --package-lock-only
```

Then take `scripts/eddy-tooling` from the release, whether or not it conflicted: projects use it as-is from Eddy and never modify it. This shows what the project changed in it, if anything:

```bash
git diff FETCH_HEAD -- scripts/eddy-tooling
```

List any change it shows for the pull request description, as a change that belongs in a patch for the `drevops/eddy-tooling` package in a `composer.dev.json` in the project root. Then restore the release's copy:

```bash
git checkout FETCH_HEAD -- scripts/eddy-tooling
```

Then move the project's own CSpell words, when the project's `.cspell.json` holds a `words` list and the release keeps the words in `.cspell-project-words.txt`, in its render or in the tooling. The CSpell job of the Drupal.org GitLab CI templates also reads that file, and the `.cspell.json` loads it as the `project-words` dictionary. An older release has no such file, so leave the `words` list as it is:

1. List the project's own words: the `words` of `git show HEAD:.cspell.json` that the `words` of the base render's `.cspell.json` don't hold. Without a base, take every word.
2. Add each of them to `.cspell-project-words.txt` in lowercase, 1 per line. When the release's render has no such file, the tooling supplies it: start the project's copy with `php vendor/bin/eddy-eject .cspell-project-words.txt` after the tooling of the release is installed. When the project already had its own `.cspell-project-words.txt`, an `AA` conflict, keep every word of both sides.
3. Remove duplicates and sort the lines byte by byte, as `LC_ALL=C sort -u` does. The GitLab CI templates write their `_cspell_updated_project_words.txt` artifact in that order, so the artifact can later replace the file as it is.
4. When the bullet on the files that the tooling supplies removed the project's `.cspell.json`, leave it removed: the tooling's copy loads the words file. Note the project's other changes to it, such as its own `ignorePaths`, with that bullet's notes, so Step 13 settles them. When the project still holds its own `.cspell.json`, such as one kept in an earlier update, remove the `words` list from it, so the project keeps 1 word list. Then make it load the words file: add the `project-words` entry of the template's `.cspell.json` to its `dictionaryDefinitions` and `project-words` to its `dictionaries`, unless it holds them already.

Stage each file once it is resolved (`git add <file>`), until the listing above prints nothing.

### Remove the downloaded skill copies

The tooling package ships the project's agent skills, and `AGENTS.md` points agents at them in `vendor/drevops/eddy-tooling/skills/`. An older `AGENTS.md` downloaded copies into `.claude/skills/`, where Claude Code still finds them, so a copy that git doesn't track goes. List the files git tracks there:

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

### Refresh the tooling constraint

`scripts/.eddy-tooling-version` holds the `drevops/eddy-tooling` constraint that the project installs. The release doesn't ship it, so the merge leaves the project's copy alone: never remove it with `git rm`. Refresh it to the newest tooling release on every update, after every conflict is resolved, since `scripts/eddy-tooling` reads `composer.dev.json`.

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

4. Stage the file:

   ```bash
   git add scripts/.eddy-tooling-version
   ```

Note the old and the new constraint for the pull request description.

## Step 9: Remove what the tooling package replaced

Run this step only when Step 1 found that the project comes from a release before the tooling package, and [the upgrade guide](https://eddy.drevops.com/updating/upgrading-from-4x) describes what changed since. Skip it otherwise: no later release ships the paths below, so in such a project they are the project's own files, and the merge leaves them alone.

With a base, Step 7 already removed the paths below that the project kept unchanged. Without a base, nothing has removed them:

```bash
git rm -r -q --ignore-unmatch .devtools .circleci 'scripts/*-cloudflared.sh'
```

```bash
rm -rf .claude/skills/update-consumer-drupal-extension-scaffold
```

The last directory holds the old update skill, or the 404 page the old `AGENTS.md` saved in its place. The release no longer ignores it by name, so a project that commits its own skills would commit it too.

A change the project made in these files needs a new home: a `.devtools/` or Cloudflare hook change becomes a lifecycle script in `scripts/` or a patch for the `drevops/eddy-tooling` package in `composer.dev.json`, and CircleCI's deployment settings become GitHub Actions secrets and variables. [The upgrade guide](https://eddy.drevops.com/updating/upgrading-from-4x) explains each. Do not move them here - list the changed files in the pull request description. With a base, Step 8's modify/delete conflicts name them. Without one, this lists the commits that touched them, template updates included:

```bash
git log --oneline -- .devtools .circleci 'scripts/*-cloudflared.sh'
```

## Step 10: Repoint references to the example extension

Step 6 kept the example files out of the project, but the release's docs and configs can still name them. The generated `CONTRIBUTING.md`, for one, tells readers to extend `<MachineName>FunctionalJavascriptTestBase`, which a project whose base class has another name does not have. Grep the docs and the configs for every example name:

```bash
git grep -n -F -e '<MachineName>Service' -e '<MachineName>Form' -e '<MachineName>FunctionalTest' -e '<MachineName>FunctionalJavascriptTestBase' -e '<MachineName>SmokeFunctionalJavascriptTest' -e '<machine_name>.schema.yml' -e '<machine_name>.css' -e '<machine_name>.js' -e '<machine_name>.test.js' -e '-example.sh' -- CONTRIBUTING.md AGENTS.md README.md package.json jest.config.js .stylelintrc.js
```

`git grep` skips a listed file the project doesn't have, such as the `package.json`, `jest.config.js` and `.stylelintrc.js` of a project without Node tooling. It exits 1 when no file names an example, and then there is nothing to repoint.

For each hit that names a file the project does not have, repoint it to the project's equivalent - such as its own FunctionalJavascript base class - or remove it. Do this on every update: an empty glob is not an error for most of these tools, and no lint or test checks a class name in the docs, so Step 13 will not surface a stale one.

## Step 11: Review changes

Use `git diff HEAD` and `git status` to review all changes. Pay attention to:

- **Conflict markers**: none may be left. This lists any in tracked files:

```bash
git grep -n -e '^<<<<<<< ' -e '^>>>>>>> '
```

- **PHP versions**: the `drevops/eddy-tooling` package requires the PHP version that the `require.php` of `vendor/drevops/eddy-tooling/composer.json` names, so a job in `.github/workflows/test.yml` with a lower `php-version` fails at "Install the tooling". The merge keeps the project's matrix, so list those jobs for the pull request and tell the user about them. Leave them as they are: raising them drops a PHP version the extension tests, and that's the user's call.
- **Branch references**: both renders write the branches from Step 1 into the branch filters that `install.php` sets, so a filter that the release adds there names the project's branches too. Check every branch filter in `.github/workflows/`, a new workflow's included, and change any that lists other branches to the ones the project builds from. Where Step 1 found no branches, the release's filters read `1.x`.
- **README.md and CONTRIBUTING.md**: check them as described below.
- **PHPStan baseline**: the release's `phpstan.neon` includes `phpstan-baseline.neon` from the project root, the file that Drupal.org GitLab CI reads. When the project's `phpstan.neon` already included a baseline, keep 1 entry for it. Rename a baseline with another name to `phpstan-baseline.neon` with `git mv`, and list the rename for the pull request. After the build in Step 13, and after the fixes of "Settle the tool configuration overrides" there, regenerate it with the `phpstan-baseline` command, so its paths are relative to the extension. Regenerated any earlier, it takes in the findings that the tooling's `phpstan.neon` reports, which belong in the code.
- **Added files**: review the files the release added (`A` in `git status --porcelain`). Without a base, they can include template files the project once removed on purpose - remove those again.
- **Leftover template files**: without a base, files that older releases shipped and this one does not, such as `phpmd.xml`, stay in the project. Leave them, and list them in the pull request description so the maintainer can decide. The files that the tooling now supplies (see Step 8) are the exception: compare each with the tooling's copy in `vendor/drevops/eddy-tooling/assets/`, note what the project's copy changes, and remove it with `git rm`, as Step 8 does with a base. The tooling's copy holds `EXTENSION_MODULE` and `EXTENSION_THEME` blocks that `eddy-eject` renders for the extension, so read only the block of the extension's type. The template's own wording and formatting from an older release isn't a project change.

### README.md and CONTRIBUTING.md handling

The merge keeps the project's own content in both files and applies the release's changes around it. Check that the result still matches the release's structure:

1. `README.md` follows the release's `README.md`, with the project's values: badge URLs (GitHub org/repo), logo, and the project title and description (from `*.info.yml` and the existing README).
2. The project's own sections (e.g., "Use case", "How it works", "Installation") sit between the header and the "Contributing" section.
3. Badges appear only for the tools the project uses, the Drupal majors it tests and the PHP versions those majors support.
4. The Eddy link at the bottom points to the Eddy repo, not the project repo.
5. `CONTRIBUTING.md` holds the release's development sections (Local development, Building website, Drupal versions, Coding standards, Testing) and keeps the project-specific notes from the previous version (`git show HEAD:CONTRIBUTING.md`).

Without a base, the merge cannot tell the project's content from older template text, so rebuild both files from the release's copies in `.artifacts/tmp/eddy-update/new` against the same checklist, carrying the project's content over.

## Step 12: Commit

Stage the update. The merge already staged the files the release added, so staging the changes to tracked files completes it, and untracked files under `.claude/` and `.idea/` stay out of the commit. Add a file you created yourself by its path:

```bash
git add -u
```

Commit with this message:

```text
Updated scaffold to <version>.
```

Keep this message as it is: the next update reads the installed version from it in Step 1.

### The FunctionalJavascript base class

Skip this unless Step 9 ran and the project has FunctionalJavascript tests. Step 6 kept `tests/` out of the merge, so the base class those tests extend is still the one the project was created with. An old class either sends the local Chrome to an address that doesn't reach the webserver, so every FunctionalJavascript test fails in Step 13, or is a fatal error on Drupal 12. The render holds the release's copy, named for the project, at `.artifacts/tmp/eddy-update/new/tests/src/FunctionalJavascript/<MachineName>FunctionalJavascriptTestBase.php`.

Find the class the template generated: `<MachineName>JsTestBase`, `<MachineName>FunctionalJavascriptTestBase` or, when the project renamed it, the class in `tests/src/FunctionalJavascript/` whose `setUp()` checks `CIRCLECI`. A project without one needs nothing here. Bring the class in line with the release's copy, as the "FunctionalJavascript tests" section of [the upgrade guide](https://eddy.drevops.com/updating/upgrading-from-4x#functionaljavascript-tests) describes:

- A class without `getMinkDriverArgs()`, usually named `<MachineName>JsTestBase`: replace the `CIRCLECI` check in `setUp()`, the comment above it included, with the release's base URL setup, and add the release's `getMinkDriverArgs()`.
- A class with `getMinkDriverArgs()`, usually named `<MachineName>FunctionalJavascriptTestBase`: declare `string|false` as its return type, drop the `CIRCLECI` check in `setUp()` but keep the base URL setup inside it, and change `.devtools/browser` to `eddy-browser-start` in a comment.

Keep the class's name, its `$modules` and `$defaultTheme`, and everything else the project added to it. Step 10 already pointed `CONTRIBUTING.md` at the class. Commit the change on its own.

### Code changes for a new Drupal major

Skip this when Step 4 added no Drupal major. When it did, the merge brought in the major's CI jobs, badge and docs, but none of the changes the extension's own code needs: Step 6 kept `*.info.yml` and `tests/` out of the merge. Step 13 builds the new major too, so make them now, each in a commit of its own:

- Add `^<major>` to `core_version_requirement` in every `*.info.yml` the project tracks, submodules and test modules included. A submodule the tests enable fails to install without it. This lists them:

```bash
git ls-files '*.info.yml'
```

- For Drupal 12, also make the other changes in the "Drupal 12" section of [the upgrade guide](https://eddy.drevops.com/updating/upgrading-from-4x#drupal-12): `string|false` as the return type of every `getMinkDriverArgs()` override that the project's tests still have without it, and the PHPUnit attributes that the note at the end of Step 13 describes.

A dropped major needs no change for the build, so leave `core_version_requirement` as it is and mention the choice in the pull request.

### Remove the scratch directory

Do this whether or not the subsections above applied. No later step needs the renders or the throwaway repository:

```bash
rm -rf .artifacts/tmp/eddy-update
```

```bash
find .artifacts -type d -empty -delete
```

## Step 13: Build, lint, and test

Run the full build pipeline through the command wrapper detected in Step 1 to verify nothing is broken. With Ahoy, alone or next to a Makefile:

```bash
ahoy build
```

For a Makefile-only project:

```bash
make build
```

With neither wrapper, install the tooling and run its commands separately. They are PHP scripts, so run them through `php` to match the permissions from Step 0:

```bash
php scripts/eddy-tooling
```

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

A project with neither wrapper has no local lint or test command, so its lint and tests run only in the pull request's CI (Step 14).

Both lint **warnings** and **errors** must be fixed - warnings are not accepted. Same applies to tests: all warnings and failures must be resolved before proceeding. Fix the issues and create additional commits.

### Settle the tool configuration overrides

When Steps 8 and 11 removed a changed file that the tooling supplies, the build above ran against the tooling's copies, and the lint and the tests report what the project's changes used to allow. Make the extension pass them before bringing any change back. When the build itself fails on a removed file, such as a `package.json` that held an npm package the build needs, bring that change back first as step 3 describes, then build again:

1. Fix what they report in the extension's code, each kind of fix in a commit of its own. The usual ones are syntax newer than the PHP version that PHPCS checks with PHPCompatibility, such as `new Foo()->bar()` where `(new Foo())->bar()` works on every version; a function newer than that version, such as `array_any()`; Rector's changes, which `ahoy lint-fix` or `make lint-fix` applies; and PHPStan findings, such as an always-true `instanceof` that `treatPhpDocTypesAsCertain: false` was hiding.
2. For a finding the code has on purpose, such as a test fixture trait that the tests read through reflection, put an inline ignore with the identifier and the reason next to it, in place of the project's config-level ignore: `@phpstan-ignore trait.unused (read through reflection)` for PHPStan, `// phpcs:ignore <Sniff.Name> -- <reason>` for PHPCS.
3. Bring back a change only when the extension can't pass without it, or when it holds something the build needs that the tooling doesn't provide, such as a test suite, an environment variable or a bootstrap file of the project's own, or an npm package that the project's code uses. Start the file from the tooling's copy and reapply only that change, never the rest of the old copy:

   ```bash
   php vendor/bin/eddy-eject <file>
   ```

   `package.json` and `package-lock.json` come back as a pair: eject both, add the project's change to `package.json`, then bring the lock file in line with `npm install --package-lock-only`. Run the build, the lint and the tests again, and commit each file you brought back on its own.

A change that only makes a check stricter than the tooling's, such as a higher PHPStan level, passes without its file, so drop it too. Note each dropped change for the pull request, with the code changes that replaced it or that it needed none.

An override that the project kept in an earlier update isn't part of the merge, so it stays as it is. On every update, whether or not Steps 8 and 11 removed a file, when the lint or the tests fail inside it, such as a `rector.php` that calls `withSetProviders()`, which the tooling's Rector no longer has, settle it the same way: note what it changes against the tooling's copy in `vendor/drevops/eddy-tooling/assets/`, remove it with `git rm`, run the build, the lint and the tests again, and follow the steps above.

Without a wrapper, the pull request's CI is the first to run the lint and the tests against the tooling's copies. Apply the same steps to what it reports.

### A new Drupal major

The build above uses the project's default major, the newest major in the `core_version_requirement` of its `.info.yml` that has a stable release. When Step 4 added a major, build, lint and test that one as well, the same way, with `DRUPAL_VERSION` set to it:

```bash
DRUPAL_VERSION=<major> ahoy build
```

Then run `ahoy lint` and `ahoy test` again. Without a wrapper, put `DRUPAL_VERSION=<major>` in front of `php vendor/bin/eddy-assemble`.

Drupal 12 requires PHP 8.5. On an older PHP, the build stops before it changes anything and says which PHP the release needs. Don't work around it: tell the user, and leave that major to the pull request's CI. Failures that only the new major shows usually come from the breaks in the "Drupal 12" section of [the upgrade guide](https://eddy.drevops.com/updating/upgrading-from-4x#drupal-12), such as an update path test that names a database dump Drupal 12 no longer ships.

### PHPUnit doc-comment deprecations

Drupal 10 runs PHPUnit 9.6, which reads only doc-comment annotations such as `@covers`, `@group` and `@dataProvider`. PHPUnit 11 (used by Drupal 11) reports those annotations as deprecated, and PHPUnit 12 (used by Drupal 12) ignores them entirely. **Keep both forms** of the 2 annotations that affect which tests run and how, the way the scaffold's example tests do: `@group` with `#[Group]`, and `@dataProvider` with `#[DataProvider]`. Do not drop the attributes: a test that relies on a doc-comment `@dataProvider` alone loses its data provider on Drupal 12. `@covers` and `@coversDefaultClass` only narrow code coverage, so the example tests keep them as annotations without an attribute. Kernel, Functional and FunctionalJavascript test classes also need `#[RunTestsInSeparateProcesses]`, which the example tests carry without an annotation: Drupal 11.3 deprecates a test class without it, and Drupal 12 throws an exception. The `phpstan.neon` ignore for missing `PHPUnit\Framework\Attributes` classes keeps the Drupal 10 lint passing.

## Step 14: Open PR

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

The old `deploy.yml` reads only the `DEPLOY_PROCEED` secret. What to ask the user depends on the merged `.github/workflows/deploy.yml`, which runs after the merge:

- When it reads `vars.DEPLOY_PROCEED`, ask the user to add a `DEPLOY_PROCEED` variable set to `1` under **Settings** -> **Secrets and variables** -> **Actions** -> **Variables**. Then ask them to delete the repository secret, or to remove the repository from the access of the organization secret, which other repositories share. Run both lists again after the user replies, and push once `DEPLOY_PROCEED` is gone from both.
- Otherwise, as for a named release older than the variable, ask the user to set the `DEPLOY_PROCEED` secret to `0` now, and back to `1` just before merging.

The skill can't read a secret's value, so also push when the user confirms the secret is `0` or tells you to push anyway.

### Check where DEPLOY_PROCEED is set

Run this for every project whose merged `.github/workflows/deploy.yml` reads `vars.DEPLOY_PROCEED`. Run both lists from the check above, unless it just ran them. When either list still holds `DEPLOY_PROCEED`, the workflow reads the secret as a fallback until the release its warning names, and warns on every `Deploy` run. GitHub masks the secret's value in the log, so a value of `1` hides every `1` there.

### Open the pull request

Push the branch and open a pull request. Use the `/open-pr` skill or create the PR manually with a summary of all changes. Include the conflicts you resolved by judgment, the old and the new tooling constraint from Step 8, each tool configuration override that Step 13 brought back with the reason the code couldn't absorb it, each change it dropped with the code changes that replaced it, the changes from Step 9 that need a new home, the downloaded skill copies Step 8 left because git tracks them, the leftover template files and the jobs below the tooling's PHP version from Step 11, the code changes Step 12 made to the FunctionalJavascript base class and for a new Drupal major, and a new major that Step 13 left to CI.

Branch protection matches required checks by job label. When the merge changes the label of a job in `.github/workflows/`, list each old label with its new label in the description. Tell the user to require the new labels and drop the old ones before merging, because an old required check never reports and blocks the pull request.

When the `DEPLOY_PROCEED` check above found the secret, end the description with: just before merging, add a `DEPLOY_PROCEED` repository variable set to `1`, or `0` to keep deployment off. Then delete the repository secret, or remove the repository from the access of the organization secret. When the merged `deploy.yml` doesn't read the variable and the user set the secret to `0`, end it with: set the `DEPLOY_PROCEED` secret back to `1` just before merging.

When the deployment check above found `DEPLOY_REMOTE`, also end the description with what's left after the merge:

- After merging, delete the branches that earlier pull requests left on the deploy remote. Each is named after a pull request's branch: `gh pr list --state all --limit 1000 --json headRefName --jq '.[].headRefName'` lists those names, and `git ls-remote --heads <deploy remote>` lists the remote's branches. Delete each match with `git push <deploy remote> --delete <branch>`, but keep the branches the project releases from, such as `1.x`, and the one `DEPLOY_BRANCH` names.

## Important notes

- When the user names a version, use that tag verbatim. Otherwise take the published release with the highest version that is neither a draft nor marked as a pre-release. Either way, use the tag verbatim and start without asking the user to confirm it, and stop when the project is already on that release or a newer one, unless the user asked to add or drop a Drupal major.
- Never run the installer in the project root, and never copy the release's files over the project's: the merge keeps what the project changed. The 1 exception is `scripts/eddy-tooling`, which projects use as-is from Eddy, so Step 8 restores the release's copy.
- A Drupal major the user asks to add or drop changes the render of the new release only. The render of the installed version keeps the majors the project tests now.
- Always keep the scaffold's example extension and example scripts out of the merge - a real project never ships them. Step 7 leaves them out of both commits with the exclude pathspecs from Step 6.
- Never overwrite project-specific code (src/, tests/, config/, *.module, etc.). Edit it only for the FunctionalJavascript base class of a project from a release before the tooling package and the code changes a new Drupal major needs (Step 12), and for the fixes Step 13 calls for.
- After the merge, always verify branch references match the project.
- A project from a release before the tooling package keeps its build scripts in `.devtools/`. The release ships them as the `drevops/eddy-tooling` package instead, so Step 9 removes the directory - never restore `.devtools/` or merge changes into it. Customisations a project made there become a lifecycle hook in `scripts/` or a patch for the package in `composer.dev.json`.
- Such a project can also carry the Cloudflare tunnel hooks `scripts/provision-cloudflared.sh`, `scripts/start-cloudflared.sh` and `scripts/stop-cloudflared.sh`. The tooling package runs the tunnel now, so Step 9 removes the hooks, and a customisation made in them becomes a patch for the package in `composer.dev.json`.
- A project whose `deploy.yml` reads only the `DEPLOY_PROCEED` secret can deploy this update's pull request until it merges. Never push its branch while the `DEPLOY_PROCEED` secret exists, unless the user confirms it's `0` or says to push anyway (Step 14).
- Run the full test suite before opening the PR to catch regressions.
- Prefer `ahoy` or `Makefile` commands over running tools directly. For example, use `ahoy lint` instead of `composer lint`, `ahoy test` instead of `composer test`, `ahoy build` instead of running `vendor/bin/eddy-*` commands manually. Only fall back to direct commands when no `ahoy` or `Makefile` equivalent exists.

## Working directory rules

- **Never `cd` into the `build/` directory** to run commands. All commands (`ahoy lint`, `ahoy test`, `ahoy build`, etc.) must be run from the project root directory.
- The installer is the only command that runs outside the project root: Steps 4 and 5 run it from inside its render, then `cd` back.
- **Never use absolute paths** to run commands. Use relative paths or let `ahoy`/`make` handle path resolution.

## Command pattern rules

Commands must start with a simple keyword that matches the allowed permission prefixes (e.g., `git`, `php`, `cp`, `ahoy`). The `rm` entries from Step 0 are exact commands, so run each `rm` command exactly as written. Avoid patterns that trigger CLI approval prompts:

NEVER use compound or composite commands in a single Bash tool call. Every Bash call must contain exactly ONE simple command. No exceptions.

**NEVER use:** `&&`, `||`, `;`, `|`, `<<<`, `$(...)`, heredocs.

**ALWAYS:**
- Use multiple separate Bash tool calls, one command per call
- Use non-interactive flags or env vars for scripts that support them (e.g. `composer --no-interaction`, `INSTALL_*` for `install.php`)
- For git commits, use: `git commit -m "Message here."`
