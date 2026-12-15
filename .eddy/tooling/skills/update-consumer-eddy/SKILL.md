---
name: update-consumer-eddy
description: Use when the user asks to update the scaffold or update Eddy in a Drupal extension project, or to add or drop a Drupal major, the dev container or the agent files of such a project
user-invocable: true
---

# Update Eddy

Render the new release with the installer, copy it over the project, then resolve each change. Run 1 command per call. Every `cd` takes an absolute path, so a shell that starts each call in another directory still runs each command where it belongs.

What this skill does:

1. **Prepare** - check the project is clean, pull the default branch, find the installed version and the commit it came in with.
2. **Get and verify the installer** - download the release's `install.php`, check its checksum and GPG signature, read the release version and the installer's questions.
3. **Answer every question** - find each answer in the project itself.
4. **Render and copy** - run the installer in a scratch directory, copy the result over the project, put the extension's own code back.
5. **Resolve each change** - go through `git diff`, put back what the project changed, remove what the release dropped.
6. **Tooling and post-update tasks** - refresh the tooling version, then do what the release notes ask of a project that updates.
7. **Build, lint, test** - build and check everything passes.
8. **Commit** - commit the update, then open a pull request or leave it to the user.

## 1. Prepare

```bash
pwd                                                # the project root: <project_root> below
git symbolic-ref --short refs/remotes/origin/HEAD  # default branch, without "origin/"
git remote show origin                             # when origin/HEAD isn't set: the "HEAD branch" line
git status --porcelain                             # must be clean; untracked .claude/ and .idea/ are fine
git checkout <default_branch>
git pull
git log -i --grep=scaffold --format='%h %s'        # installed version: newest "Updated scaffold to X.Y.Z."
                                                   # else extra.eddy.version in composer.dev.json
git rev-list --max-parents=0 HEAD                  # scaffold commit, when no update commit names the version
```

Scaffold commit = the newest "Updated scaffold to <installed version>." commit, or the first commit.

## 2. Get and verify the installer

```bash
rm -rf .artifacts/tmp/eddy-update
mkdir -p .artifacts/tmp/eddy-update/new
printf '*\n' > .artifacts/tmp/eddy-update/.gitignore                                  # keeps the scratch directory out of git
cd <project_root>/.artifacts/tmp/eddy-update/new
curl -fsSLO https://github.com/drevops/eddy/releases/latest/download/install.php      # named version: .../releases/download/<version>/install.php
curl -fsSLO https://github.com/drevops/eddy/releases/latest/download/SHA256SUMS       # named version: .../releases/download/<version>/SHA256SUMS
sha256sum --ignore-missing -c SHA256SUMS    # must print "install.php: OK" (macOS: shasum -a 256 --ignore-missing -c SHA256SUMS)
```

Verify `install.php` before anything runs it. Any failed check: stop.

**With `gpg`** - the release signs `SHA256SUMS` with the Eddy key, fetched from keys.openpgp.org by its fingerprint:

```bash
curl -fsSLO https://github.com/drevops/eddy/releases/latest/download/SHA256SUMS.asc   # named version: .../releases/download/<version>/SHA256SUMS.asc
gpg --keyserver hkps://keys.openpgp.org --recv-keys 7B8D3C9793E0FF52EAABFEC8E5322FD0EC15511E
gpg --verify SHA256SUMS.asc SHA256SUMS      # must be a good signature from 7B8D 3C97 93E0 FF52 EAAB FEC8 E532 2FD0 EC15 511E
```

**Without `gpg`** - the checksum alone proves only that the download is complete and matches the release: `install.php` and `SHA256SUMS` come from the same place, so it can't catch a tampered release. Tell the user so, and run the installer only when they agree.

Then read the release and the questions:

```bash
php install.php --version    # the release to update to
php install.php --help       # the questions: 1 INSTALL_* variable each
```

- Project already on that release or newer: stop, unless the user asked to add or drop a Drupal major, the dev container or the agent files.

## 3. Answer every question

The questions are the variables in the "Environment variables (to pre-fill prompts)" section of `--help`. Skip the questions of the GitHub repository setup, which `INSTALL_GITHUB=false` turns off. Leave the variables of the other sections unset, apart from `INSTALL_BRANCHES` below.

For each question, find the project's answer in the project itself: the `.info.yml` file, `.github/workflows/`, the config files in the root, `CONTRIBUTING.md`, `AGENTS.md`. Map it onto the values `--help` accepts, such as a CI matrix entry `11.1.0` or `11@beta` meaning Drupal `11`. Apply what the user asked to add or drop.

- A choice the installed release didn't offer, such as a tool added since: take the default that `--help` names.

Always set:

- `INSTALL_EXAMPLES=false`
- `INSTALL_GITHUB=false`
- `INSTALL_REMOVE_SELF=true`
- `INSTALL_PROCEED=true`
- `INSTALL_GITHUB_REPOSITORY`: `owner/name` from `git remote get-url origin` when it's a github.com URL, else from the github.com URLs of the README badges
- `INSTALL_BRANCHES`: the entries under `on.push.branches` of `.github/workflows/test.yml`, comma-separated, as written

## 4. Render and copy over the project

In `<project_root>/.artifacts/tmp/eddy-update/new`, run the installer with every variable from step 3. Build the command from the answers - this is its shape, not a command to copy:

```text
INSTALL_<VARIABLE>='<answer>' INSTALL_<VARIABLE>='<answer>' ... php install.php
```

Then, listing in `<own_paths>` only the paths the project has: `src`, `tests`, `config`, `templates`, `components`, `css`, `js`, `composer.json`, `logo.png` and each file that `git ls-files '<machine_name>.*'` lists:

```bash
cd <project_root>
git checkout -b feature/update-eddy-<version>  # the branch exists from an earlier run: ask the user before reusing or deleting it
cp -R .artifacts/tmp/eddy-update/new/. .       # the release's files replace the project's
git checkout HEAD -- <own_paths>               # put the extension's own code back
git clean -fd -- <own_paths>                   # drop example files the project doesn't have
```

## 5. Resolve each change

```bash
git status --porcelain
git diff --stat
git diff <scaffold_commit> HEAD -- <file>    # what the project itself changed in <file>: put it back
git ls-tree -r --name-only <scaffold_commit> # the files the scaffold gave the project
```

- A line the project added or changed since the scaffold commit: put it back into the release's copy.
- A line that came with the scaffold commit: the release's copy wins.
- Branch filters: keep each one as the project's copy has it. The installer writes `INSTALL_BRANCHES` into every filter, `pull_request` included.
- Version pins (npm ranges, action and image digests): keep the newer one.
- `scripts/eddy-tooling`: the release's copy, always.
- A file the scaffold commit has, that isn't the extension's own code and isn't in `.artifacts/tmp/eddy-update/new`: the release dropped it. `git rm` it when the project never changed it since the scaffold commit. Keep a file the project changed: the post-update tasks decide what happens to it.
- Docs that name example files the project doesn't have, such as `<MachineName>FunctionalJavascriptTestBase`: point them at the project's own, or remove them.

## 6. Tooling and post-update tasks

The tasks can call the tooling's commands, so install it first:

```bash
rm -f scripts/.eddy-tooling-version
php scripts/eddy-tooling       # must print "Recorded ~X.Y.Z in scripts/.eddy-tooling-version."
```

The release notes list the tasks a project needs when it updates to that release. The installer writes the notes of its release to `.artifacts/eddy-release-notes.md`, which the copy in step 4 brought into the project. Read the notes of each release after the installed version too:

```bash
cat .artifacts/eddy-release-notes.md                                            # missing for an installer that doesn't write it: use the next command
curl -fsSL https://api.github.com/repos/drevops/eddy/releases                   # every release, newest first: the "tag_name" fields
curl -fsSL https://api.github.com/repos/drevops/eddy/releases/tags/<version>    # the "body" field holds the notes
```

- Do what the notes ask, oldest release first. When 2 releases ask for different things, the later release wins.
- A task that changes the repository's settings, secrets or variables on GitHub: tell the user what to change.

## 7. Build, lint, test

```bash
ahoy build                     # or make build, or the commands CONTRIBUTING.md lists
ahoy lint                      # or make lint
ahoy test                      # or make test
```

- Fix what lint and tests report in the extension's code.
- Bring a removed config back only when the code can't absorb the change: `ahoy eject <file>` or `make eject <file>`, then reapply only that change.

## 8. Commit and open the PR

```bash
git add -u
git add scripts/.eddy-tooling-version
git add <each new file the release added>    # not untracked files under .claude/ or .idea/
git commit -m "Updated scaffold to <version>."
rm -rf .artifacts/tmp/eddy-update
```

When the `/open-pr` command is available, open the pull request with it. Otherwise, tell the user that the branch needs to be pushed and a pull request opened.
