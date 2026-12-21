---
name: update-consumer-eddy
description: Use when the user asks to update the scaffold or update Eddy in a Drupal extension project, or to add or drop a Drupal major, the dev container or the agent files of such a project
user-invocable: true
---

# Update Eddy

Render the new release with the installer in a scratch directory, copy it over the project, then go through every changed file and decide, line by line, what to keep. Commands run from the project root. A command that needs the scratch directory changes into it on the same line, because a shell can start each call in the project root again.

What this skill does:

1. **Prepare** - check the project is clean and pull the default branch.
2. **Get and verify the installer** - download the release's `install.php`, check its checksum and GPG signature, read the release version and the installer's questions.
3. **Answer every question** - find each answer in the project itself.
4. **Render and copy** - run the installer in a scratch directory and copy the result over the project.
5. **Resolve each change** - go through every changed file and keep or discard each line.
6. **Tooling and post-update tasks** - refresh the tooling version, then do what the release notes ask of a project that updates.
7. **README and project page** - bring the README into the release's structure, then write the Drupal.org project page from it.
8. **Build, lint, test** - build and check everything passes.
9. **Check the GitHub repository** - compare the required checks, the deployment environments and the secrets with the updated workflows.
10. **Commit** - commit the update, then open a pull request or leave it to the user.

## 1. Prepare

```bash
git rev-parse --show-toplevel                      # the project root: <project_root> below
git symbolic-ref --short refs/remotes/origin/HEAD  # default branch, without "origin/"
git remote show origin                             # when origin/HEAD isn't set: the "HEAD branch" line
git status --porcelain                             # must be clean; untracked .claude/ and .idea/ are fine
git checkout <default_branch>
git pull
```

## 2. Get and verify the installer

```bash
rm -rf <project_root>/.artifacts/tmp/eddy-update
mkdir -p <project_root>/.artifacts/tmp/eddy-update/new
rm -f <project_root>/.artifacts/eddy-release-notes.md                                 # notes of an earlier update
printf '*\n' > <project_root>/.artifacts/tmp/eddy-update/.gitignore                   # keeps the scratch directory out of git
curl -fsSL --output-dir <project_root>/.artifacts/tmp/eddy-update/new -O https://github.com/drevops/eddy/releases/latest/download/install.php   # named version: .../releases/download/<version>/install.php
curl -fsSL --output-dir <project_root>/.artifacts/tmp/eddy-update/new -O https://github.com/drevops/eddy/releases/latest/download/SHA256SUMS    # named version: .../releases/download/<version>/SHA256SUMS
cd <project_root>/.artifacts/tmp/eddy-update/new && sha256sum --ignore-missing -c SHA256SUMS   # must print "install.php: OK" (macOS: shasum -a 256 --ignore-missing -c SHA256SUMS)
```

Verify `install.php` before anything runs it. Any failed check: stop.

**With `gpg`** - the release signs `SHA256SUMS` with the Eddy key, fetched from keys.openpgp.org by its fingerprint:

```bash
curl -fsSL --output-dir <project_root>/.artifacts/tmp/eddy-update/new -O https://github.com/drevops/eddy/releases/latest/download/SHA256SUMS.asc   # named version: .../releases/download/<version>/SHA256SUMS.asc
gpg --keyserver hkps://keys.openpgp.org --recv-keys 7B8D3C9793E0FF52EAABFEC8E5322FD0EC15511E
cd <project_root>/.artifacts/tmp/eddy-update/new && gpg --verify SHA256SUMS.asc SHA256SUMS   # must be a good signature from 7B8D 3C97 93E0 FF52 EAAB FEC8 E532 2FD0 EC15 511E
```

**Without `gpg`** - the checksum alone proves only that the download is complete and matches the release: `install.php` and `SHA256SUMS` come from the same place, so it can't catch a tampered release. Tell the user so, and run the installer only when they agree.

Then keep a copy of the verified installer, and read the release and the questions:

```bash
cp <project_root>/.artifacts/tmp/eddy-update/new/install.php <project_root>/.artifacts/tmp/eddy-update/install.php   # the render removes new/install.php, and step 9 runs this copy
php <project_root>/.artifacts/tmp/eddy-update/new/install.php --version   # the release to update to
php <project_root>/.artifacts/tmp/eddy-update/new/install.php --help      # the questions: 1 INSTALL_* variable each
cd <project_root>
```

## 3. Answer every question

The questions are the variables in the "Environment variables (to pre-fill prompts)" section of `--help`. Skip the `INSTALL_GITHUB_*` questions of the GitHub repository setup, which `INSTALL_GITHUB=false` turns off, apart from `INSTALL_GITHUB_REPOSITORY` below. Leave the variables of the other sections unset, apart from `INSTALL_BRANCHES` below.

For each question, find the project's answer in the project itself: the `.info.yml` file, `.github/workflows/`, `.gitattributes`, the config files in the root, `CONTRIBUTING.md`, `AGENTS.md`. Map it onto the values `--help` accepts, such as a CI matrix entry `11.4.0` or `11@beta` meaning Drupal `11`. Apply what the user asked to add or drop.

- A choice the project shows no sign of, such as a tool added in a later release: take the default that `--help` names, and tell the user. For `INSTALL_TOOLS`, a tool kept by default goes in the list.
- A Drupal major the project targets that `INSTALL_DRUPAL_VERSION` no longer accepts: leave it out, and tell the user that the update removes its CI jobs, badges and files. When none of the project's majors is left, stop and tell the user that the release doesn't support the project.

Always set:

- `INSTALL_EXAMPLES=false`
- `INSTALL_GITHUB=false`
- `INSTALL_REMOVE_SELF=true`
- `INSTALL_PROCEED=true`
- `INSTALL_GITHUB_REPOSITORY`: `owner/name` from `git remote get-url origin` when it's a github.com URL, else from the github.com URLs of the README badges
- `INSTALL_BRANCHES`: the entries under `on.push.branches` of `.github/workflows/test.yml`, comma-separated and in their order, without the ones that name a major branch, such as `2.x`, or are `[0-9]+.x`. Insert `[0-9]+.x` before the first entry that starts with `!`, or at the end when none does. A major branch is a number followed by `.x`, and `[0-9]+.x` matches all of them. GitHub applies the entries in order, so an exclusion such as `!2.x` stays after the pattern it excludes from, and a branch listed after an exclusion stays included

## 4. Render and copy over the project

Run the installer in the scratch directory with every variable from step 3. Build the command from the answers - this is its shape, not a command to copy:

```text
cd <project_root>/.artifacts/tmp/eddy-update/new && INSTALL_<VARIABLE>='<answer>' INSTALL_<VARIABLE>='<answer>' ... php install.php
```

Then:

```bash
cd <project_root>
git checkout -b feature/update-eddy-<version>  # the branch exists from an earlier run: ask the user before reusing or deleting it
cp -R .artifacts/tmp/eddy-update/new/. .       # the release's files replace the project's
```

## 5. Resolve each change

Go through every changed and new file. For each line, keep the project's version or take the release's.

```bash
git status --porcelain                       # changed files, and new files (??) from the release
git diff -- <file>                           # "-" is the project's line, "+" the release's
git log -p -- <file>                         # why the project changed a line
```

The release's copy of each file stays in `.artifacts/tmp/eddy-update/new` while you work.

- The extension's own code, such as `src/`, `tests/` and `<machine_name>.*`: keep the project's lines, and take only the release's fixes. With no fix to take, `git checkout HEAD -- <file>`.
- `core_version_requirement` in `<machine_name>.info.yml`: keep the majors of the render, and for each one the higher lowest version of the project's and the release's, such as `^11.4` over `^11` and `^11.5` over `^11.4`. Tell the user when the project's lowest version rises.
- A new file that is example code the project doesn't use: delete it.
- `scripts/eddy-tooling`: the release's copy, always.
- `LICENSE`: the release's copy, the GPL-2.0 text, always. Tell the user when the project's copy held another text, such as GPL-3.0, or when the `license` of `composer.json` isn't `GPL-2.0-or-later`, which Drupal.org requires. A committed `LICENSE.txt`, `LICENSE.md` or `COPYING` repeats `LICENSE`, and Drupal.org replaces `LICENSE.txt` in every release: ask the user before you `git rm` it.
- Version pins (npm ranges, action and image digests): keep the newer one.
- A tracked file that the render doesn't have: `git rm` it only when the release notes, which step 6 shows how to read, say the release dropped it or moved it into the tooling. First check `git log -p -- <file>` for the project's own lines: when the tooling supplies the file, run `ahoy eject <file>` or `make eject <file>` after step 6 installs the tooling and put those lines back, otherwise ask the user how to keep them. Keep any other such file, and ask the user when its origin is unclear.
- `README.md`: take the release's logo, title, badges, `## Contributing`, `## Security` line and footer, and keep the project's own sections and their content. Step 7 restructures the rest.
- A section that the release adds with placeholder text to another file the project has filled in: keep the project's own sections as they are, add the new section, and ask the user to fill it in or remove it.

## 6. Tooling and post-update tasks

The tasks can call the tooling's commands, so install it first:

```bash
rm -f scripts/.eddy-tooling-version
php scripts/eddy-tooling       # must print "Recorded ~X.Y.Z in scripts/.eddy-tooling-version."
```

The release notes list the tasks a project needs when it updates to that release. The installer writes the notes of its release to `.artifacts/eddy-release-notes.md`, which the copy in step 4 brought into the project. A project that skipped releases also needs their notes. `git log -i --grep=scaffold --oneline` shows the last update:

```bash
cat .artifacts/eddy-release-notes.md                                            # missing for an installer that doesn't write it: use the next commands
curl -fsSL https://api.github.com/repos/drevops/eddy/releases                   # every published release, newest first: the "tag_name" fields
curl -fsSL https://api.github.com/repos/drevops/eddy/releases/tags/<version>    # the "body" field holds the notes
```

- Do what the notes ask, oldest release first. When 2 releases ask for different things, the later release wins.
- A task that changes the repository's settings, secrets or variables on GitHub: step 9 covers the required checks, the deployment environments and the deploy secrets. Tell the user what else to change.

## 7. README and project page

The tooling that step 6 installed ships the skills that keep the README and the Drupal.org project page in the release's structure:

1. Follow `vendor/drevops/eddy-tooling/skills/update-readme/SKILL.md`. It moves the project's sections into the structure of the release's `README.md`, fills in the parts that hold placeholder text and asks the user about the rest.
2. Follow `vendor/drevops/eddy-tooling/skills/create-drupalorg-project-page/SKILL.md`. It writes the page to `.artifacts/drupalorg-project-page.html`. Tell the user to paste it into the project's description on Drupal.org after the update merges.

When either file is missing, the tooling release predates the skill: tell the user. Without `update-readme`, keep the project's README sections as they are, add each section of the release's `README.md` that the project lacks, and ask the user to fill it in or remove it. Then go on to step 8.

## 8. Build, lint, test

```bash
ahoy build                     # or make build, or the commands CONTRIBUTING.md lists
ahoy lint                      # or make lint
ahoy test                      # or make test
```

- Fix what lint and tests report in the extension's code.

## 9. Check the GitHub repository

A release can rename or drop a CI job, deploy through environments the repository lacks, or read a value from a variable in place of a secret. Those settings live on GitHub, so compare them with the updated project. `<owner>/<name>` is the `INSTALL_GITHUB_REPOSITORY` of step 3. When `gh` isn't installed or logged in, tell the user to compare them under **Settings > Rules**, **Settings > Branches**, **Settings > Environments** and **Settings > Secrets and variables > Actions**.

```bash
gh api --paginate repos/<owner>/<name>/rules/branches/<default_branch> --jq '.[] | select(.type == "required_status_checks") | .parameters.required_status_checks[].context'   # checks the rulesets require
gh api --paginate repos/<owner>/<name>/rules/branches/<default_branch> --jq '.[] | select(.type == "code_scanning") | .parameters.code_scanning_tools[].tool'   # code scanning tools the rulesets require
gh api repos/<owner>/<name>/branches/<default_branch>/protection/required_status_checks --jq '.contexts[]'   # checks the branch protection requires: a 404 means none, or a login that can't read it
gh api --paginate repos/<owner>/<name>/environments --jq '.environments[].name'   # the deployment environments
gh api --paginate repos/<owner>/<name>/actions/secrets --jq '.secrets[].name'     # the repository secrets
```

A 404 for the branch protection reads the same as no branch protection, so when the login isn't an admin of the repository, ask the user to check **Settings > Branches**.

The workflows report a check for each job of `.github/workflows/test.yml` and `.github/workflows/audit.yml` that runs on a pull request. Its name is the job's `name`, with the values of each `matrix.include` entry in place of its `${{ matrix.* }}` expressions. Work out the names twice: from the updated files, and from the default branch's copies, which `git show <default_branch>:.github/workflows/test.yml` prints.

- A required check that a job of the default branch's copies reports, and no job of the updated files reports, blocks every pull request, the update's too. Tell the user to remove it now, and name the ruleset or the branch protection that requires it. A required check that neither reports comes from elsewhere, such as a GitHub App: leave it.
- A check that nothing requires: tell the user to require it after the update merges, because a pull request opened before the merge never reports it. Once it's required, each pull request opened before the merge reports the check only after its next push, such as a merge of the default branch into it. The installer manages the ruleset named `default-branch`: its [`github` command](https://eddy.drevops.com/installation#configure-an-existing-project) with `INSTALL_GITHUB_SETTINGS=branch_ruleset`, run on the default branch after the merge, replaces that ruleset's checks with the workflow checks. The command drops every other check, and on a private repository it leaves out the `audit.yml` check. Suggest it only when every check that `default-branch` requires is one the command keeps. Otherwise, tell the user to add the new checks by hand.
- No `CodeQL` among the code scanning tools, on a public repository whose updated `.github/workflows/audit.yml` runs `github/codeql-action/analyze`: tell the user to require CodeQL results after the update merges. Until then, the rule blocks every pull request, because CodeQL analyzes none of them. The `github` command of the bullet above adds the rule. When it doesn't suit the project, tell the user to open the `default-branch` ruleset under **Settings > Rules > Rulesets** and turn on **Require code scanning results** for CodeQL, with **High or higher** security alerts and **Errors** alerts.
- An environment that `.github/workflows/deploy.yml` names and the repository lacks, or a `DEPLOY_` secret in the repository: the installer's `github` command creates `release` and `canary` and names the secrets to move. It changes the repository, so ask the user first. It needs a token in `EDDY_GITHUB_TOKEN` with the permissions that [the installation guide](https://eddy.drevops.com/installation#before-you-begin) lists. With the user's agreement, run the copy of step 2 from the project root:

  ```bash
  EDDY_GITHUB_TOKEN=<token> INSTALL_GITHUB_REPOSITORY=<owner>/<name> INSTALL_GITHUB_SETTINGS=release_environment php .artifacts/tmp/eddy-update/install.php github
  ```

  Pass its `Deploy secrets` line on to the user. GitHub never returns a secret's value, so the user sets each secret again from its original value. Tell them to delete the repository copies only after the update merges, because the default branch deploys with them until then. Without the user's agreement, tell them the environments to create and the secrets to move.
- A `DEPLOY_PROCEED` secret while `deploy.yml` reads `vars.DEPLOY_PROCEED`: tell the user to create a `DEPLOY_PROCEED` repository variable with the secret's value, then delete the secret after the update merges.

## 10. Commit and open the PR

```bash
git add -u
git add scripts/.eddy-tooling-version
git add <each new file to keep>              # not untracked files under .claude/ or .idea/
git commit -m "Updated scaffold to <version>."
rm -rf .artifacts/tmp/eddy-update
```

When the `/open-pr` command is available, open the pull request with it. Otherwise, tell the user that the branch needs to be pushed and a pull request opened.
