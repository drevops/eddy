---
name: prepare-eddy-release
description: Use when preparing a release of Eddy, before its version tag is pushed, or when checking whether the tooling needs a release before Eddy. Checks for tooling release runs that wait for approval on an older commit. Updates the dependencies that generated projects get from the tooling (`.eddy/tooling/assets/composer.dev.json`, and `.eddy/tooling/assets/package.json` with its lock file), raises the `drevops/eddy-tooling` constraint to its latest release after writing that release's notes with the `create-eddy-tooling-release-notes` skill, and pins the dev container image in `.devcontainer/devcontainer.json` to the released images of the version, or keeps the images of an earlier release of the minor for a patch version. Then regenerates the snapshot fixtures, records the install demo as the version being released and opens a pull request. Triggers on phrases like 'prepare release', 'prepare eddy release', 'prepare the 5.4.0 release', 'release prep', 'do we need to release the tooling first', 'tooling is released'.
user-invocable: true
---

# Prepare Eddy Release

Prepare `main` of `drevops/eddy` for a release: the pull request this skill opens holds every change the release needs before its tag is pushed. [`RELEASING.md`](../../../RELEASING.md) covers what comes after it merges: the tag, the workflows it starts and the checks on the published installer.

The skill changes up to 4 things, each in a commit of its own:

| Change | Files |
|---|---|
| The `drevops/eddy-tooling` constraint, raised to the latest tooling release | `.eddy/tooling-version`, `.eddy/tooling/README.md`, `.eddy/docs/content/development/tooling.mdx` |
| The other dependencies that projects get | `composer.dev.json`, `package.json` and `package-lock.json` in `.eddy/tooling/assets/` |
| The dev container image, pinned to the released images of the version, unless a patch version keeps the images of its minor | `.devcontainer/devcontainer.json` |
| The install demo, recorded as the version being released, unless it's a pre-release | `.eddy/assets/install.svg` |

Before the constraint raise, it writes the notes of that tooling release with the `create-eddy-tooling-release-notes` skill, while the release still holds the default notes of the workflow.

It doesn't touch Eddy's own manifests in `.eddy/tests`, `.eddy/docs` and `.eddy/assets`, which Renovate keeps up to date.

Run it from a clone of `drevops/eddy` with `git`, `composer`, `npm`, `curl`, `jq`, `asciinema` 3, `expect`, Docker with Buildx and an authenticated GitHub CLI (`gh`).

## Step 1: Pick the version

Use the version the maintainer named. Otherwise read the tag of Release Drafter's draft, which is its guess from the merged pull request labels:

```bash
gh release list --repo drevops/eddy --json tagName,isDraft --jq '.[] | select(.isDraft) | .tagName'
```

**Confirm the version with the maintainer before changing anything.** A version is 3 numbers with an optional suffix, such as `5.4.0` or `5.4.0-rc.1`, with no `v`. It must be higher than the highest release tag. Fetch the tags, then list the release tags with the highest first:

```bash
git fetch --tags origin
```

```bash
git tag --list --sort=-version:refname '[0-9]*.[0-9]*.[0-9]*'
```

The first line is the highest release. The pattern leaves out the Drupal.org tags of the old module, such as `8.x-2.7`.

Call the confirmed version `VERSION` in the following steps.

## Step 2: Create the branch

Start from an up-to-date `main` with a clean tree:

```bash
git fetch origin
```

Name the branch after the version with hyphens, such as `feature/release-5-4-0` for `5.4.0`:

```bash
git switch -c feature/release-5-4-0 origin/main
```

## Step 3: Raise the tooling constraint

`.eddy/tooling-version` holds the lowest tooling release that the template calls, and `Eddy - Release`, `ToolingConstraintTest` and `DocumentationTest` read it. Generated projects don't get the file. Each records the newest tooling release in its own `scripts/.eddy-tooling-version` on its first run of `scripts/eddy-tooling`, and each scaffold update refreshes that file.

### Check the tooling release runs

A run of `Eddy - Mirror tooling` releases the commit it started on, not the commit that `main` holds when the maintainer approves it. A run can wait for approval for days, and a published release never changes, so approving an old run uses up its version without the newer changes. Do this check before you advise on a tooling release, before you ask the maintainer to start or approve one, and again when they say that it's published:

1. List the release runs that haven't finished:

   ```bash
   gh run list --repo drevops/eddy --workflow eddy-mirror-tooling.yml --event workflow_dispatch --limit 1000 --json databaseId,status,headSha,createdAt,url --jq '.[] | select(.status != "completed")'
   ```

2. For each run, list the tooling changes on `main` that its commit doesn't hold. Fetch first, every time, because a stale `origin/main` hides the newer changes:

   ```bash
   git fetch origin
   ```

   ```bash
   git log --oneline HEAD_SHA..origin/main -- .eddy/tooling/
   ```

   When the list isn't empty, the run is stale. Tell the maintainer at once, with the link to the run, that they must not approve it. Ask them to agree to cancel it, then run `gh run cancel RUN_ID --repo drevops/eddy`.
3. Leave at most 1 unfinished run. When several hold the current tooling, keep the newest and ask to cancel the others. Never ask the maintainer to start a release while another run is unfinished.
4. Read the version of the run that's left from the archive name in its `SHA256SUMS`, since the run list doesn't show it. The artifact exists once the build job passes:

   ```bash
   gh run download RUN_ID --repo drevops/eddy --name eddy-mirror-tooling --dir .artifacts/tmp/tooling-run-RUN_ID
   ```

   Give the maintainer the direct link to that run, its version and its source commit, and ask them to approve that run only.

When a published release turns out to lack a change, it can't be fixed: the changes need the next patch version. Say so before any other step.

### Raise it to the latest release

Start these steps only when no release run is unfinished.

1. Read the latest release of the tooling:

   ```bash
   gh release view --repo drevops/eddy-tooling --json tagName --jq '.tagName'
   ```

   Call it `TOOLING_VERSION`.

2. Find the Eddy commit the release came from. The mirror commit body holds a `Source: drevops/eddy@<SHA>` line:

   ```bash
   gh api repos/drevops/eddy-tooling/commits/TOOLING_VERSION --jq '.commit.message'
   ```

3. Fetch again, then list the tooling changes on `main` that the release doesn't hold:

   ```bash
   git fetch origin
   ```

   ```bash
   git log --oneline SOURCE_SHA..origin/main -- .eddy/tooling/
   ```

   When the list isn't empty, stop and tell the maintainer. Name the source commit of the release and each change that it lacks. Those changes reach projects only after a tooling release, so the usual path is to release the tooling first, as the "Release the package" section of `.eddy/docs/content/contributing/tooling-releases.mdx` describes, then run this step again. For a minor or major version, `Eddy - Release` stops on such a tag anyway. Go on without them only when the maintainer says so.

4. Write the notes of the tooling release. The maintainer publishes `TOOLING_VERSION` before running this skill, and the workflow gives it default notes, so read them:

   ```bash
   gh release view TOOLING_VERSION --repo drevops/eddy-tooling --json body --jq .body
   ```

   When the body is empty, holds the `<!-- release-tooling:default-notes -->` marker or holds only a `**Full Changelog**` line, follow `.eddy/skills/create-eddy-tooling-release-notes/SKILL.md` with `TOOLING_VERSION` as the release. It writes the full body of the release to `.artifacts/release-notes-tooling-TOOLING_VERSION.md` and replaces the release's body with it. When the release already holds its own notes, keep them.

   When `.eddy/tooling-version` already holds `~TOOLING_VERSION`, skip the rest of this step.

5. Write `~TOOLING_VERSION`, such as `~1.2.1`, as the only line of `.eddy/tooling-version`. Make the same change in the examples in `.eddy/tooling/README.md` and `.eddy/docs/content/development/tooling.mdx`. `DocumentationTest` fails until all 3 agree.

6. Build the installer, which the tests run, then run the constraint tests:

   ```bash
   composer --working-dir=.eddy/tests build-installer
   ```

   ```bash
   composer --working-dir=.eddy/tests test -- --filter='ToolingConstraintTest|DocumentationTest'
   ```

7. Commit the change on its own, with a message such as `Raised the 'drevops/eddy-tooling' constraint to '~1.2.1'.`.

## Step 4: Update the tooling dependencies

The dependency manifests live in `.eddy/tooling/assets/`, so projects get an update only with a tooling release that holds it. The updates of this step reach projects with the next tooling release that the constraint allows, not with this Eddy release. To ship them with this release, run this step in a pull request of its own before the tooling release, then raise the constraint to that release in Step 3. Say in the pull request description which tooling release carries the updates.

Follow 3 rules for every dependency, the same policy that `renovate.json` sets for projects:

- Take only a release that is at least 3 days old.
- Never cross a major version on your own. List each new major for the maintainer, who decides whether it goes in this release.
- Keep every alternative of an `||` constraint. Each alternative serves a Drupal major that CI tests, so dropping one breaks that major's builds.

### Composer

`.eddy/tooling/assets/composer.dev.json` holds the development packages that `eddy-assemble` adds to the build of every Drupal major. Its constraints are floors that every major's build must meet, so update them with care:

1. For each package in `require-dev`, read its releases from Packagist:

   ```bash
   curl -fsSL https://packagist.org/packages/VENDOR/PACKAGE.json
   ```

   `package.versions` maps each version to its `time` and its `require`. The `repo.packagist.org/p2/` files leave out the keys that match the previous release, so read this endpoint instead. Keep the stable releases that are at least 3 days old and whose `require.php`, when set, accepts PHP 8.3, the lowest PHP version that CI runs.

   Packagist answers 404 for a Drupal project that only Drupal.org hosts, such as `drupal/sdc_devel`. Read that project's release history from Drupal.org instead, with the project name after `drupal/`:

   ```bash
   curl -fsSL https://updates.drupal.org/release-history/PROJECT/current
   ```

   Each `<release>` holds a `<version>`, a `<date>` as a Unix timestamp and a `<core_compatibility>`. Leave out the `-dev` releases. Keep the releases that are at least 3 days old and whose `<core_compatibility>` accepts every Drupal major that CI tests.

2. Decide each constraint from the newest release that's left:
   - A constraint with 1 alternative, such as `^3.14.0`, takes the newest release in its major as its new floor, such as `^3.15.2`. For a `0.x` package, the minor is the major.
   - A constraint with several alternatives, such as `^8 || ^9`, keeps its floors.
   - A constraint with a stability flag, such as `^1@beta`, stays as it is.
   - A newest release outside every alternative is a new major. List it with its release date for the maintainer.

3. Edit the constraints in `.eddy/tooling/assets/composer.dev.json`, keeping its formatting.

4. Commit the change on its own, with a message that names the packages, such as `Updated 'vincentlanglet/twig-cs-fixer' and 'drevops/phpcs-standard' in the tooling dev dependencies.`.

### npm

`.eddy/tooling/assets/package.json` holds the linters and the test runner that projects with ESLint, Stylelint, CSpell or Jest get. Update it in a scratch directory, so the update leaves no `node_modules/` in the tooling.

1. Copy both files into an empty scratch directory:

   ```bash
   mkdir -p .artifacts/tmp/prepare-release-npm
   ```

   ```bash
   cp .eddy/tooling/assets/package.json .eddy/tooling/assets/package-lock.json .artifacts/tmp/prepare-release-npm/
   ```

2. Install the locked packages there, so `npm outdated` can compare them:

   ```bash
   npm --prefix .artifacts/tmp/prepare-release-npm ci --ignore-scripts --no-audit --no-fund
   ```

3. Work out the date 3 days before today, such as `2026-11-28`, and call it `BEFORE`. List the outdated packages as of that date:

   ```bash
   npm --prefix .artifacts/tmp/prepare-release-npm outdated --json --before=BEFORE
   ```

   `npm outdated` exits with 1 when it lists anything, which isn't an error here. In its output, `wanted` is the newest release in the range and `latest` the newest release of all.

4. For each package whose `wanted` is above the floor of its range, raise the range to `^WANTED`. List every package whose `latest` is a new major for the maintainer. Leave `engines` as it is. Install the raised ranges in 1 call:

   ```bash
   npm --prefix .artifacts/tmp/prepare-release-npm install --ignore-scripts --before=BEFORE PACKAGE@^WANTED PACKAGE@^WANTED
   ```

5. Refresh the transitive dependencies in the lock file:

   ```bash
   npm --prefix .artifacts/tmp/prepare-release-npm update --ignore-scripts --before=BEFORE
   ```

6. Copy both files back to the tooling's assets:

   ```bash
   cp .artifacts/tmp/prepare-release-npm/package.json .artifacts/tmp/prepare-release-npm/package-lock.json .eddy/tooling/assets/
   ```

7. Commit the change on its own, with a message such as `Updated the npm dependencies of the tooling.`.

## Step 5: Set the dev container image

The template's `.devcontainer/devcontainer.json` names the PHP 8.3 image of a release, never `canary`. `install.php` renders the image of each project's PHP version from it, with the template's tag. `Eddy - Release` checks the images under that tag, and the digest when the template pins one:

- A minor or a major version, such as `5.5.0` or `5.5.0-rc.1`, names images of its own. The template must name `VERSION`.
- A patch version, such as `5.4.2`, can keep the images of an earlier release of its minor, such as `5.4.0`. Those images must be built from the `.eddy/devcontainer/` of the tag. The template must name `VERSION` or an earlier published `X.Y.N` release of the minor with no suffix.

For a patch version, check the images that the template names first:

1. Read the tag and the digest of the `image` line of `.devcontainer/devcontainer.json`, such as `5.4.0` and `sha256:3f1c...`. Call the tag `TAG`. When `TAG` belongs to another minor, has a suffix or is later than `VERSION`, skip to the release steps after this list.
2. Check that `TAG` is a published Eddy release. The command prints `false` for one, and fails for a missing release or a draft:

   ```bash
   gh release view TAG --repo drevops/eddy --json isDraft --jq .isDraft
   ```

   When it prints anything but `false`, skip to the release steps after this list.
3. Read the Eddy commit that the image was built from, with the command of release step 2 and that digest.
4. Compare `.eddy/devcontainer/` of that commit with `main`:

   ```bash
   git diff --stat IMAGE_SHA origin/main -- .eddy/devcontainer/
   ```

5. When the diff is empty, the release keeps the images, so skip the rest of this step. Otherwise release the images of `VERSION` first, then follow the release steps.

The images of `VERSION` are released before this pull request, as the "Release the devcontainer images" section of `RELEASING.md` describes, so the template pins the digest of the image it names. To set the template to them:

1. Read the digest of the PHP 8.3 image of the version:

   ```bash
   docker buildx imagetools inspect ghcr.io/drevops/eddy-devcontainer-php8.3:VERSION --format '{{json .Manifest.Digest}}'
   ```

   It prints the digest in quotes, such as `"sha256:3f1c..."`. Call it `DIGEST`, without the quotes. When the image doesn't exist, stop and tell the maintainer to release the images first.

2. Read the Eddy commit that the image of `DIGEST` was built from:

   ```bash
   gh attestation verify oci://ghcr.io/drevops/eddy-devcontainer-php8.3@DIGEST --repo drevops/eddy --signer-workflow drevops/eddy/.github/workflows/eddy-publish-devcontainer.yml --source-ref refs/heads/main --format json --jq '.[0].verificationResult.signature.certificate.sourceRepositoryDigest'
   ```

   Call it `IMAGE_SHA`.

3. List the changes to the image definition on `main` that the image doesn't hold:

   ```bash
   git log --oneline IMAGE_SHA..origin/main -- .eddy/devcontainer/
   ```

   When the list isn't empty, stop and tell the maintainer. `Eddy - Release` stops on a tag whose `.eddy/devcontainer/` differs from the image's, so the images need releasing again from the current `main`.

4. Set the `image` line to `VERSION` and `DIGEST`:

   ```json
   "image": "ghcr.io/drevops/eddy-devcontainer-php8.3:VERSION@DIGEST",
   ```

5. Build the installer, which the tests run, then run the dev container tests:

   ```bash
   composer --working-dir=.eddy/tests build-installer
   ```

   ```bash
   composer --working-dir=.eddy/tests test -- --filter=DevcontainerTest
   ```

6. Commit the change on its own, with a message such as `Set the dev container image to '5.4.0'.`.

## Step 6: Regenerate the snapshots

The changes of steps 3 to 5 reach every generated project, so the snapshot fixtures change too. Follow "Regenerating snapshot fixtures" in `.eddy/CLAUDE.md`: with the changes committed, run `composer update-snapshots` from inside `.eddy/installer`. Then check that the fixture commit touches only the files those changes explain:

```bash
git show --stat HEAD
```

From the repository root, run the unit tests of the scaffold and of the installer, and the scaffold lint:

```bash
composer --working-dir=.eddy/tests test -- --group=p0
```

```bash
composer --working-dir=.eddy/installer test -- --testsuite=unit
```

```bash
composer --working-dir=.eddy/tests lint
```

## Step 7: Record the install demo

Skip this step for a version with a suffix, such as `5.5.0-rc.1`: the command in the demo installs the latest release, which a pre-release never becomes.

The version tag deploys the production docs site, so a demo recorded after the release would miss the site until the next one. Record it here, from an installer that the recorder builds from the committed `HEAD` as `VERSION`:

1. With every other change committed, record the demo:

   ```bash
   composer --working-dir=.eddy/assets update-assets -- install --version=VERSION
   ```

   The recording shows the installer downloading `VERSION`, although the release isn't published yet.

2. Check that only `.eddy/assets/install.svg` changed:

   ```bash
   git status --short
   ```

   Open the SVG in a browser and watch it to the end. It names `VERSION`, answers every question and ends with the extension ready.

3. Commit the change on its own, with a message such as `Recorded the install demo of '5.4.0'.`.

When a later change to the installer or its questions merges before the tag, record the demo again on a new branch from the latest `main`, since the recorder builds the commit that is checked out. Merge the new `install.svg` into `main` before the tag is pushed.

## Step 8: Open the pull request

Open the pull request with the `/open-pr` skill. Its description lists:

- The tooling release the constraint now names with a link to it, whether this run wrote its notes, and any tooling change on `main` left out of it.
- Each dependency update, with the old and the new constraint.
- Each new major left out, for the maintainer to decide.
- The dev container image, its digest and the commit it was built from, and whether a patch version keeps the images of an earlier release.
- The version that the install demo shows.

CI builds every Drupal major with the new dependencies, and the `Eddy - Publish devcontainer` workflow builds and tests the images under the new tag. After the pull request merges, push the tag as `RELEASING.md` describes.

## Command rules - CRITICAL

Every Bash tool call must contain exactly 1 simple command. No `&&`, `||`, `;`, `|`, command substitution `$(...)`, here-strings or heredocs. When you need several commands, make several separate Bash calls.
