# Release Eddy

Follow this guide to release Eddy, release the tooling on its own, or deploy the site. It's for maintainers of `drevops/eddy`. To change Eddy itself, follow [`CONTRIBUTING.md`](CONTRIBUTING.md).

A release creates a version: a git tag and a GitHub release, which can't change afterward. A deploy puts the site online from a version or a branch, and you can repeat it.

The installer deletes this file from generated projects.

## How it fits together

Every push to `main` mirrors the tooling, deploys the dev site and builds the devcontainer images. You release Eddy in 4 steps: release the tooling, release the devcontainer images, merge the release preparation, then push the version tag. Outside a release, you can release the tooling, build the devcontainer images or deploy the site from the **Actions** tab.

```
 FILE / WORKFLOW LABEL               JOB ID                                     JOB LABEL
 ═══════════════════════════════════════════════════════════════════════════════════════════════

 ══ A. AUTOMATIC: every push to main (deploy only, no versions) ═════════════════════════════

 eddy-mirror-tooling.yml
 "Eddy - Mirror tooling"           eddy-mirror-tooling-push-branch .......... Push branch to mirror
                                     main: tooling-mirror-main, automatic
                                     *eddy-tooling* branch: tooling-mirror-branch, [YOU APPROVE]
                                     App ──> drevops/eddy-tooling, branch of the same name

 eddy-deploy-site.yml
 "Eddy - Deploy site"              eddy-deploy-site-build-dev ............... Build dev site
                                   eddy-deploy-site-dev ..................... Deploy dev site
                                     ──> main--drevops-eddy-docs.netlify.app: site + /install of this commit
                                     (a pull request gets a preview from the same jobs)

 eddy-publish-devcontainer.yml
 "Eddy - Publish devcontainer"     eddy-publish-devcontainer-check-version .. Check version
                                   eddy-publish-devcontainer-lint-dockerfile  Lint Dockerfile
                                   eddy-publish-devcontainer-push-digest .... Push digest (PHP <php>, <arch>)
                                   eddy-publish-devcontainer-build-image .... Build image (PHP <php>, <arch>)
                                   eddy-publish-devcontainer-push-image ..... Push image (<php>) ──> ghcr.io :canary
                                     (a pull request runs only lint, build and test)

 ══ B. RELEASE EDDY: 4 steps, by you ════════════════════════════════════════════════════════

 1. Actions > "Eddy - Mirror tooling" > Run workflow (version required)
 eddy-mirror-tooling.yml
 "Eddy - Mirror tooling"           eddy-mirror-tooling-push-branch .......... Push branch to mirror (main)
                                   eddy-mirror-tooling-build-archive ........ Build and attest archive
                                   eddy-mirror-tooling-create-github-release  Create GitHub release
                                     [YOU APPROVE: tooling-release], App ──> drevops/eddy-tooling 1.3.0
                                   eddy-mirror-tooling-verify-github-release  Verify GitHub release

 2. Actions > "Eddy - Publish devcontainer" > Run workflow (main, version 5.4.0)
 eddy-publish-devcontainer.yml
 "Eddy - Publish devcontainer"     eddy-publish-devcontainer-check-version .. Check version
                                   eddy-publish-devcontainer-lint-dockerfile  Lint Dockerfile
                                   eddy-publish-devcontainer-push-digest .... Push digest (PHP <php>, <arch>)
                                   eddy-publish-devcontainer-build-image .... Build image (PHP <php>, <arch>)
                                   eddy-publish-devcontainer-push-image ..... Push image (<php>)
                                     [YOU APPROVE: devcontainer-release] ──> ghcr.io :5.4.0, :latest
                                     (a patch version can skip it and keep the images of its minor)

 3. Merge the prepare-eddy-release pull request ("~1.3.0", ":5.4.0@sha256:...")

 4. git push origin 5.4.0  ──┬───────────────────────────────────────────────────────────────
                             │
 eddy-release.yml            ▼
 "Eddy - Release"                  eddy-release-check-tag-and-tooling ....... Check tag and tooling
                                     + ghcr.io images of every PHP version under the tag that
                                       devcontainer.json names, attested, from the tag
                                   eddy-release-build-installer ............. Build installer
                                     Box build of install.php, no secret
                                   eddy-release-sign-installer .............. Sign installer
                                     [YOU APPROVE: installer-signing], GPG key
                                   eddy-release-verify-signature ............ Verify signature
                                   eddy-release-create-github-release ....... Create GitHub release
                                     ──> drevops/eddy 5.4.0 with installer, archive, signed checksums
                                   eddy-release-verify-github-release ....... Verify GitHub release
                             │
 eddy-deploy-site.yml        ▼  (same tag push)
 "Eddy - Deploy site"              eddy-deploy-site-build-prod .............. Build prod site
                                   eddy-deploy-site-prod .................... Deploy prod site
                                     ──> eddy.drevops.com, footer 5.4.0
                             │
 test.yml "Test" ────────────▼─ passes ──> deploy.yml "Deploy" ──> drevops/eddy_destination

 ══ C. AD HOC: Actions > Run workflow ═══════════════════════════════════════════════════════

 "Eddy - Mirror tooling"   a new tooling version, the same as B.1 (version required)
 "Eddy - Publish devcontainer"
                           with a version: the images of a version, the same as B.2
                           with no version: lint, build and test only, on any branch
 "Eddy - Deploy site"      builds and deploys the prod site of main, footer = the version
                           you enter (a tag on main, version required)
 installer                 no ad hoc run, because it's served from a release
                           - run failed before the release was published: Re-run failed jobs
                             on the tag's "Eddy - Release" run (the draft is still open)
                           - release already published: it's final, so release a new version
```

The following table lists the workflows in the **Actions** tab that take part:

| Workflow | File | Runs on | Does |
|---|---|---|---|
| `Eddy - Mirror tooling` | `eddy-mirror-tooling.yml` | A push to `main` or to a branch whose name contains `eddy-tooling`, or a manual run on `main` | A push mirrors `.eddy/tooling/` to the branch of the same name in `drevops/eddy-tooling`. A manual run on `main` mirrors the commit, then creates a GitHub release of that mirror commit. Both write through the `DrevOps Eddy Publisher` App |
| `Eddy - Deploy site` | `eddy-deploy-site.yml` | A push to `main`, a pull request, a version tag or a manual run | Deploys the dev site to Netlify, or the prod site to [eddy.drevops.com](https://eddy.drevops.com) |
| `Eddy - Publish devcontainer` | `eddy-publish-devcontainer.yml` | A push to `main`, a pull request or a manual run | Builds and tests the devcontainer images. A push to `main` pushes them as `canary`, and a manual run on `main` with a version pushes them as the version |
| `Eddy - Release` | `eddy-release.yml` | A pushed version tag | Checks the tag and the tooling, builds and signs the installer, then creates the GitHub release |
| `Draft release notes` | `draft-release-notes.yml` | A push to `main` | Keeps a draft release with the merged pull requests, through Release Drafter |
| `Deploy` | `deploy.yml` | `Test` passing on a tag | Pushes the tag to [`drevops/eddy_destination`](https://github.com/drevops/eddy_destination) |

## Before you begin

Make sure you have the following:

- The maintain or admin role on `drevops/eddy`. The `tags` ruleset in [Repository settings](#repository-settings) lets only those roles push a tag.
- A `main` with every change of the release merged and every required check passing.
- The signing key in the `installer-signing` environment, as [Store the signing key](#store-the-signing-key) describes.
- The `DrevOps Eddy Publisher` App key in the `tooling-mirror-main`, `tooling-mirror-branch` and `tooling-release` environments, as [Set up the release](https://eddy.drevops.com/contributing/tooling-releases#set-up-the-release) describes.
- The `devcontainer-release` environment, with the settings that [Environments](#environments) lists.
- The deploy secrets in the `release` and `canary` environments, with the settings that [Environments](#environments) lists, and no `DEPLOY_*` repository secret.

## Release Eddy

A version tag is 3 numbers with an optional suffix, such as `5.2.1` or `5.3.0-rc.1`, with no `v`. A published release is immutable, so it takes no new assets. Follow 5 rules for every release:

- Release the tooling first. For a minor or major version, `Eddy - Release` fails unless the newest tooling release that the constraint allows holds `.eddy/tooling/` of the tag, `README.md` aside. That release must also pass its provenance check.
- Release the devcontainer images before the tag. `Eddy - Release` fails unless the image of every PHP version exists under the tag that `.devcontainer/devcontainer.json` names and passes its provenance check. A minor or major version names its own version there. A patch version can keep the images of an earlier release of its minor, such as `5.4.0` for `5.4.2`. Each image must come from `.eddy/devcontainer/` of the tag, so merge no change to that directory between the 2 releases.
- Release only by pushing the tag. The **Publish release** button publishes the draft without the installer, and the only fix is a new version.
- Push the tag from `main`. `Eddy - Release` stops on a tag whose commit isn't on `main`.
- Push 1 version tag at a time. Every release starts from the same Release Drafter draft.

To release a version:

1. Release the tooling, as [Release the tooling](#release-the-tooling) describes. For a patch version, skip this step when projects need no tooling change.
2. Release the devcontainer images under the version, as [Release the devcontainer images](#release-the-devcontainer-images) describes. For a patch version, skip this step when `.devcontainer/devcontainer.json` names an earlier published release of the minor whose images match `.eddy/devcontainer/`.
3. Ask Claude Code to follow `.eddy/skills/prepare-eddy-release/SKILL.md` with the version, then merge the pull request it opens. When the latest tooling release still holds the default notes of its workflow, the skill first writes its notes and puts them on that release. Notes that the release already holds stay as they are. The pull request raises the `drevops/eddy-tooling` constraint to that release, updates the dependencies of `.eddy/tooling/assets/composer.dev.json` and `.eddy/tooling/assets/package.json`, and sets the devcontainer image in `.devcontainer/devcontainer.json` to the version and its digest. For a patch version that keeps the images of its minor, the pull request keeps the image. Unless the version is a pre-release, the pull request also records the install demo as the version, because the tag deploys the docs site that shows it. When a change to the installer merges after that pull request and before the tag, record the demo again on a new branch from the latest `main` with `composer --working-dir=.eddy/assets update-assets -- install --version=X.Y.Z`, with the version being released in place of `X.Y.Z`, and merge the new `.eddy/assets/install.svg` into `main` before you push the tag. A pre-release keeps the demo of the latest release, since the command in the demo installs that one.
4. On the **Releases** page, click **Edit** on the draft release and edit its notes. `Eddy - Release` sets the tag and the title to the version you push. The edit is optional, unless the release renames or removes a job of `test.yml` or `audit.yml`. Then list each old check name and the name that replaces it under **What to do**, because a project ruleset that still requires an old name blocks every pull request.
5. On an up-to-date `main`, tag the commit and push the tag:

   ```bash
   git tag 5.2.1
   git push origin 5.2.1
   ```

6. On the **Actions** tab, open the `Eddy - Release` run for the tag. Click **Review deployments**, select `installer-signing` and click **Approve and deploy**, so `Sign installer` can read the signing key.
7. Confirm that the `Eddy - Release` and `Eddy - Deploy site` runs for the tag pass.
8. Open the release. Confirm that it's published with these assets, where `TAG` is the version:
   - `install.php`
   - `eddy-TAG.tar.gz`
   - `SHA256SUMS`
   - `SHA256SUMS.asc`
   - `eddy-TAG.intoto.jsonl`

`Eddy - Release` publishes a tag with a suffix as a pre-release, which never becomes the latest release. A version older than the latest release leaves "latest" on the newer one.

## Release the tooling

The tooling release needs a version, such as `1.3.0`, that's higher than every published tooling release. It stops when the tag already exists on `drevops/eddy-tooling`. The run first mirrors the commit with `Push branch to mirror`, then its `Create GitHub release` job writes to the mirror through the `DrevOps Eddy Publisher` GitHub App, after you approve the `tooling-release` environment.

To release the tooling:

1. On the **Actions** tab, select `Eddy - Mirror tooling`, click **Run workflow**, enter the version and click **Run workflow**.
2. Open the run, check the mirror commit, the source commit and the checksum in the summary of `Build and attest archive`, then approve the `tooling-release` deployment.
3. Confirm that `Verify GitHub release` passes.

[Tooling releases](https://eddy.drevops.com/contributing/tooling-releases#release-the-package) covers the version rules, the release notes and the checks the workflow makes.

## Release the devcontainer images

A project installed from a release names the devcontainer image that the release's `.devcontainer/devcontainer.json` names, such as `ghcr.io/drevops/eddy-devcontainer-php8.3:5.4.0`. A minor or major version names its own version, and a patch version can name an earlier release of its minor. `Eddy - Publish devcontainer` releases the images of every PHP version under the version you enter. It stops when the version isn't a version, or when a published Eddy release already has it. The images take `latest` too when the version has no suffix and is newer than every Eddy tag and every released image.

To release the images:

1. On the **Actions** tab, select `Eddy - Publish devcontainer`, click **Run workflow**, keep the `main` branch, enter the version and click **Run workflow**.
2. Open the run. After the images pass their tests, check the source commit and the tags in the summary of `Check version`, then approve the `devcontainer-release` deployment.
3. Confirm that each `Push image` job passes.

A run with no version builds and tests the images of any branch, and pushes nothing.

## Deploy the site

Every push to `main` deploys the dev site to Netlify, and every version tag deploys the prod site to `eddy.drevops.com`. To deploy a site change between releases, run `Eddy - Deploy site` from the **Actions** tab with a version. The version is required and must be a tag on `main`, such as `5.2.1`. The footer shows it, and the run builds the site of the branch you run it from. The commit of that branch must be on `main`.

## Fix a failed release run

The installer is served from its release, so it has no run of its own. The fix depends on the job that failed:

- After `Check tag and tooling` fails, nothing is built. When the tooling release or the devcontainer images it names are missing, release them, then click **Re-run failed jobs**. For any other cause, fix it on `main` and release a new version.
- After `Build installer`, `Sign installer`, `Verify signature` or `Create GitHub release` fails before the release is published, the draft is still open. Click **Re-run failed jobs** on the tag's `Eddy - Release` run.
- When `Create GitHub release` reports assets that the run didn't build, delete them from the draft, then re-run the job.
- A re-run of `Create GitHub release` passes when the published release already holds the same `install.php`.
- After the release is published, it's final and takes no new file. When `Verify GitHub release` fails, fix the cause on `main` and release a new version.
- After `Build prod site` or `Deploy prod site` fails, click **Re-run failed jobs** or run `Eddy - Deploy site` with the version.

`Create GitHub release` stops on a release published without its files, such as one published with the **Publish release** button. Delete that release, because `https://eddy.drevops.com/install` serves the installer of whichever release is the latest. Then release a new version.

## What each workflow checks

`Eddy - Release` runs 6 jobs. Only `Sign installer` reads the signing key, and only `Create GitHub release` writes to the repository:

1. `Check tag and tooling` checks that the tag is a version and that its commit is on `main`. It checks that the release of `drevops/eddy-tooling` that the constraint in `.eddy/tooling-version` starts from is published. For a minor or major version, it also checks that the newest tooling release the constraint allows holds `.eddy/tooling/` of the tag, `README.md` aside. That release must also pass its provenance check. Then it reads the image tag that `.devcontainer/devcontainer.json` names. For a minor or major version, the tag must be the version. For a patch version, the tag can also be an earlier published release of the same minor with no suffix. `Eddy - Publish devcontainer` refuses the version of a published release, so the images of that tag can't change. It checks that the devcontainer image of every PHP version exists under that tag, with an attestation from a `main` run of `Eddy - Publish devcontainer` whose `.eddy/devcontainer/` matches the tag's. `.devcontainer/devcontainer.json` must name the digest of its image when it pins one.
2. `Build installer` holds no secret, because the build runs Box and the packages of 2 Composer locks. It builds `eddy-TAG.tar.gz` from the tag with `git archive`, since GitHub's own archives carry no promise that their bytes stay the same. It writes the version and the archive's URL and SHA-256 checksum into the `replacements` of `.eddy/installer/box.json`, because an edit after the build breaks the signature of the PHAR. Then it builds `install.php` with `composer build`. It stops unless the build reports the tag as its version and holds the archive's URL and checksum. Then it runs the installer against the local archive in an empty directory, and hands the installer and the archive to the next job as an artifact.
3. `Sign installer` runs in the `installer-signing` environment and installs no package and no tool. Its token reads the source and writes only the attestations. It writes `SHA256SUMS` and signs it as `SHA256SUMS.asc`, but only with the key that keys.openpgp.org has confirmed for `EDDY_INSTALLER_GPG_KEY_EMAIL`. Then it checks the signature with `gpgv`, and attests the files into `eddy-TAG.intoto.jsonl`, where OpenSSF Scorecard reads provenance.
4. `Verify signature` checks the signature again with `.eddy/installer/verify-release.php`, which pins the fingerprint of the key.
5. `Create GitHub release` holds a token that writes releases, and no secret. It waits in the `release-drafter` concurrency group, which `Draft release notes` runs in too, because Release Drafter sets its draft's tag back to its own guess. It checks the files and that the tag still points to the commit they came from. It moves the draft to the tag, or creates one, uploads the 5 files and publishes the release only when the draft holds exactly those files.
6. `Verify GitHub release` downloads the published files and checks the signature, the checksums and the attestations again. For the latest release, it checks that `https://github.com/drevops/eddy/releases/latest/download/install.php` and `https://eddy.drevops.com/install` serve the published installer byte for byte. Then it runs the published installer, which downloads the archive from the release and verifies it.

`Build prod site` of `Eddy - Deploy site` checks that the version is a tag on `main` and that the commit it builds is on `main`. It fails when the built site holds `/install`. `Deploy prod site` runs no code of the repository and deploys the built site to the `github-pages` environment.

`Eddy - Publish devcontainer` pushes the images that a project installed with a devcontainer names, such as `ghcr.io/drevops/eddy-devcontainer-php8.3:5.2.1`. A release run first checks that it runs on `main` and that no published Eddy release has the version. Then it lints the `Dockerfile`, builds the image of each PHP version on an amd64 and an arm64 runner and pushes it with no tag. Other jobs, whose token can't write packages, pull and test the pushed images. They test each image with goss, and build, lint and test a generated project in the images of PHP 8.3 and 8.5. After you approve the `devcontainer-release` environment, it checks again that no Eddy release has published the version. Then it tags each image with the version and attests it. It adds `latest` when the version has no suffix and is newer than every Eddy tag and every version tag of the image. Each image is built in the run and passes every test before it gets a tag. The images go out without provenance or SBOM manifests, so a package lists only the `canary`, `latest` and version tags. Each package of `ghcr.io/drevops/eddy-devcontainer-php<version>` must be public, so projects can pull its images.

## Verify an installer

To check the files of a release by hand, run these commands in a clone of `drevops/eddy`, with the version in place of `5.2.1`:

1. Download the release files:

   ```bash
   gh release download 5.2.1 --repo drevops/eddy --dir release-check
   ```

2. Check the GPG signature and the checksums, with the same script as the workflow:

   ```bash
   php .eddy/installer/verify-release.php release-check
   ```

3. Check the attestation of the installer against the attached bundle:

   ```bash
   gh attestation verify release-check/install.php --bundle release-check/eddy-5.2.1.intoto.jsonl --repo drevops/eddy --signer-workflow drevops/eddy/.github/workflows/eddy-release.yml --source-ref refs/tags/5.2.1
   ```

[Verify the installer](https://eddy.drevops.com/installation#verify-the-installer) shows the checks for users.

## Manage the signing key

The `Eddy Release Signing` key has the fingerprint `7B8D 3C97 93E0 FF52 EAAB  FEC8 E532 2FD0 EC15 511E` and expires on 2028-11-09. Its public half is on [keys.openpgp.org](https://keys.openpgp.org/search?q=7B8D3C9793E0FF52EAABFEC8E5322FD0EC15511E), confirmed for `alex+eddy@drevops.com`. `Eddy - Release` signs with the private half, which it reads from the `EDDY_INSTALLER_GPG_PRIVATE_KEY` secret. `VerifyReleaseTest` fails until `SIGNING_KEY_FINGERPRINT` in `.eddy/installer/verify-release.php` and the fingerprint in `.eddy/CLAUDE.md`, `README.md` and `.eddy/docs/content/installation.mdx` agree.

keys.openpgp.org returns 1 key for an address, so the signing address belongs to Eddy alone. A plus address such as `alex+eddy@drevops.com` reaches the same mailbox.

### Store the signing key

To publish the key and store its secrets in the `installer-signing` environment:

1. Add the signing address to the key as a user ID, unless the key already has it:

   ```bash
   gpg --quick-add-uid 7B8D3C9793E0FF52EAABFEC8E5322FD0EC15511E 'Eddy Release Signing <alex+eddy@drevops.com>'
   ```

2. Upload the public half to keys.openpgp.org:

   ```bash
   gpg --export 7B8D3C9793E0FF52EAABFEC8E5322FD0EC15511E | curl -T - https://keys.openpgp.org
   ```

3. Open the link that the upload prints, and request verification of `alex+eddy@drevops.com`. Confirm the address from the email that keys.openpgp.org sends.
4. Create the `installer-signing` environment:

   ```bash
   gh api -X PUT repos/drevops/eddy/environments/installer-signing
   ```

5. Store the private key as `EDDY_INSTALLER_GPG_PRIVATE_KEY`:

   ```bash
   gpg --armor --export-secret-keys 7B8D3C9793E0FF52EAABFEC8E5322FD0EC15511E | gh secret set EDDY_INSTALLER_GPG_PRIVATE_KEY --env installer-signing --repo drevops/eddy
   ```

6. Store the confirmed address as `EDDY_INSTALLER_GPG_KEY_EMAIL`, and the passphrase as `EDDY_INSTALLER_GPG_PASSPHRASE`. Each command prompts for its value:

   ```bash
   gh secret set EDDY_INSTALLER_GPG_KEY_EMAIL --env installer-signing --repo drevops/eddy
   gh secret set EDDY_INSTALLER_GPG_PASSPHRASE --env installer-signing --repo drevops/eddy
   ```

7. Set the protection rules of the `installer-signing` environment, as [Environments](#environments) lists.

### Extend the signing key

Extend the key before it expires. The fingerprint stays the same, so `verify-release.php` needs no change.

To extend the key by 2 years:

1. Set the new expiry date:

   ```bash
   gpg --quick-set-expire 7B8D3C9793E0FF52EAABFEC8E5322FD0EC15511E 2y
   ```

2. Upload the extended public half to keys.openpgp.org:

   ```bash
   gpg --export 7B8D3C9793E0FF52EAABFEC8E5322FD0EC15511E | curl -T - https://keys.openpgp.org
   ```

3. Store the extended private key again. `EDDY_INSTALLER_GPG_PRIVATE_KEY` still holds the copy with the old expiry date:

   ```bash
   gpg --armor --export-secret-keys 7B8D3C9793E0FF52EAABFEC8E5322FD0EC15511E | gh secret set EDDY_INSTALLER_GPG_PRIVATE_KEY --env installer-signing --repo drevops/eddy
   ```

4. Update the expiry date in [Manage the signing key](#manage-the-signing-key) and in `.eddy/CLAUDE.md`.

### Replace the signing key

To replace the key with a new one:

1. Create the new key. `verify-release.php` pins the fingerprint of its primary key, and accepts a signature from that key or from one of its subkeys.
2. Confirm a second address on the retiring key at keys.openpgp.org. The address moves to the new key in the next step. A key left with no user ID fails to import into older GnuPG releases, so older Eddy releases stop verifying.
3. Publish the new key and store its secrets with the steps in [Store the signing key](#store-the-signing-key), with its fingerprint in place of the old one. keys.openpgp.org links the address to the newly confirmed key, and releases stop until both secrets hold that key.
4. Put the new fingerprint in `verify-release.php`, in this file, in `.eddy/CLAUDE.md`, in `README.md` and in `.eddy/docs/content/installation.mdx`.
5. Add a note about the new key to the release notes of the next version.

## Environments

Each job that holds a credential runs in an environment, in **Settings > Environments** of `drevops/eddy`. The following table lists their settings:

| Environment | Holds | Required reviewer | Deployment branches and tags |
|---|---|---|---|
| `installer-signing` | `EDDY_INSTALLER_GPG_PRIVATE_KEY`, `EDDY_INSTALLER_GPG_PASSPHRASE`, `EDDY_INSTALLER_GPG_KEY_EMAIL` | You | Tags that match `[0-9]*` |
| `tooling-mirror-main` | `EDDY_PUBLISHER_APP_CLIENT_ID`, `EDDY_PUBLISHER_APP_PRIVATE_KEY` | None | The `main` branch |
| `tooling-mirror-branch` | `EDDY_PUBLISHER_APP_CLIENT_ID`, `EDDY_PUBLISHER_APP_PRIVATE_KEY` | You | The `*eddy-tooling*`, `**/*eddy-tooling*` and `**/*eddy-tooling*/**` branch patterns |
| `tooling-release` | `EDDY_PUBLISHER_APP_CLIENT_ID`, `EDDY_PUBLISHER_APP_PRIVATE_KEY` | You | The `main` branch |
| `devcontainer-release` | None | You | The `main` branch |
| `release` | `DEPLOY_SSH_KEY`, `DEPLOY_REMOTE`, `DEPLOY_USER_NAME`, `DEPLOY_USER_EMAIL` | You, with administrator bypass off | The `main` branch |
| `canary` | `DEPLOY_SSH_KEY`, `DEPLOY_REMOTE`, `DEPLOY_USER_NAME`, `DEPLOY_USER_EMAIL` | None | The `main` branch |
| `github-pages` | None | None | Tags of the **Tag** ref type, and the `main` branch |

## Repository settings

The release flow relies on these settings of `drevops/eddy`:

| Setting                         | Value                                                          |
|---------------------------------|----------------------------------------------------------------|
| Immutable releases              | On                                                             |
| Secret scanning                 | On                                                             |
| Push protection                 | On                                                             |
| Private vulnerability reporting | On                                                             |
| Dependabot alerts               | On                                                             |
| Default workflow token          | Read-only                                                      |
| `main` ruleset                  | Pull requests with a code owner review, required checks on an up-to-date branch, no deletion and no force push |
| `tags` ruleset                  | Only the maintain and admin roles create, move or delete a tag |

The `main` ruleset requires no approval other than the code owner review of the paths in `.github/CODEOWNERS`. Those paths hold everything that ships to projects or runs in a release, `renovate.json` included. Your own pull requests to them, and Renovate's updates of them, merge through the bypass of the maintain role or after your approval. OpenSSF Scorecard rates the ruleset 4 out of 10 in its Branch-Protection check, since a higher score needs a second reviewer (see [The Scorecard score](https://eddy.drevops.com/continuous-integration/branch-protection#the-scorecard-score)).

Scaffold's `install.sh github` command applies the security settings and both rulesets. It reads a token with **Administration: write** from `SCAFFOLD_GITHUB_TOKEN`. Its labels and general settings are Scaffold's, so leave them out.

To apply the settings:

1. Download the script, and read it before you give it the token:

   ```bash
   curl -fsSL --create-dirs -o .artifacts/tmp/scaffold-install.sh https://getscaffold.dev/install.sh
   ```

2. Preview the changes:

   ```bash
   bash .artifacts/tmp/scaffold-install.sh github --github-owner=drevops --github-repo=eddy --no-github-labels --no-github-settings --dry-run
   ```

3. Run the command of step 2 again without `--dry-run`.

The settings of the tooling mirror, `drevops/eddy-tooling`, are in [Mirror settings](https://eddy.drevops.com/contributing/tooling-releases#mirror-settings).

<!-- cspell:ignore CODEOWNERS goss intoto EAAB gpgv keyserver openpgp SBOM subkey subkeys -->
