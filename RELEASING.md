# Release Eddy

Follow this guide to release Eddy, or to release 1 of its parts on its own: the tooling, the installer or the docs. It's for maintainers of `drevops/eddy`. To change Eddy itself, follow [`CONTRIBUTING.md`](CONTRIBUTING.md).

`php install.php` deletes this file from generated projects.

## How a release fits together

You release Eddy by pushing a version tag, which starts the `Release Eddy` workflow. `Release Eddy` calls the installer and docs releases with that version. The tooling has a release of its own, which you run by hand first, so the `drevops/eddy-tooling` constraint in `composer.dev.json` can point at it.

```
 RELEASE EDDY   (you do the 3 numbered steps)
 ════════════
 1. Actions > Release Eddy tooling > Run workflow, version 1.3.0
      eddy-release-tooling.yml           [you approve: tooling-release]
        ├─ checks: version higher than every release, tag doesn't exist
        └─ publishes drevops/eddy-tooling 1.3.0
             through the DrevOps Eddy Publisher App, attested

 2. Merge the prepare-eddy-release pull request (by hand)
      composer.dev.json: "drevops/eddy-tooling": "~1.3.0"

 3. git push origin 5.4.0
      eddy-release.yml "Release Eddy"
        ├─ checks: tag on main, tooling released and attested
        ├─ eddy-release-installer.yml    [you approve: release]
        │    └─ publishes the 5.4.0 release: install.php, eddy-5.4.0.tar.gz,
        │       SHA256SUMS signed with GPG, attestation bundle
        └─ eddy-release-docs.yml         [no approval]
             └─ deploys eddy.drevops.com, footer 5.4.0

      the same push also starts:
        eddy-devcontainer.yml ── ghcr.io images tagged 5.4.0
        Test ── Deploy ── drevops/eddy_destination

 RELEASE 1 PART ON ITS OWN   (Actions > <workflow> > Run workflow on main)
 ═════════════════════════
 Release Eddy tooling     version required    new tag on drevops/eddy-tooling
 Release Eddy installer   version optional    assets of an existing Eddy tag
 Release Eddy docs        version optional    site of the branch you run from
 An empty version means the nearest version tag of the branch.
```

The following table lists the workflows in the **Actions** tab that take part in a release:

| Workflow | File | Runs on | Does |
|---|---|---|---|
| `Draft release notes` | `draft-release-notes.yml` | Every push to `main` | Keeps a draft release with the merged pull requests, through Release Drafter |
| `Mirror Eddy tooling` | `eddy-mirror-tooling.yml` | Every push to `main` | Copies `.eddy/tooling/` to the `main` branch of `drevops/eddy-tooling`. It creates no tag and no release |
| `Release Eddy tooling` | `eddy-release-tooling.yml` | A manual run | Tags a mirror commit as a tooling version and publishes its release |
| `Release Eddy` | `eddy-release.yml` | A pushed version tag | Checks the tag and the tooling, then calls the installer and docs releases |
| `Release Eddy installer` | `eddy-release-installer.yml` | `Release Eddy`, or a manual run | Signs, attests and attaches the installer to the release, then publishes it |
| `Release Eddy docs` | `eddy-release-docs.yml` | `Release Eddy`, or a manual run | Deploys the documentation site to [eddy.drevops.com](https://eddy.drevops.com) |
| `Eddy dev container` | `eddy-devcontainer.yml` | A pushed version tag, among others | Publishes the dev container images of the version |
| `Deploy` | `deploy.yml` | `Test` passing on a tag | Pushes the tag to [`drevops/eddy_destination`](https://github.com/drevops/eddy_destination) |

## Before you begin

Make sure you have the following:

- The maintain or admin role on `drevops/eddy`. The `tags` ruleset in [Repository settings](#repository-settings) lets only those roles push a tag.
- A `main` with every change of the release merged and every required check passing.
- The signing key in the `release` environment, as [Store the signing key](#store-the-signing-key) describes.
- The `DrevOps Eddy Publisher` App key in the `tooling-release` environment, as [Set up the release](https://eddy.drevops.com/contributing/tooling-releases#set-up-the-release) describes.

## Release Eddy

A version tag is 3 numbers with an optional suffix, such as `5.2.1` or `5.3.0-rc.1`, with no `v`. A published release is immutable, so it takes no new assets. Follow 4 rules for every release:

- Release the tooling first. For a minor or major version, `Release Eddy` fails unless the newest tooling release that the constraint allows holds `.eddy/tooling/` of the tag, `README.md` aside. That release must also pass its provenance check.
- Release only by pushing the tag. The **Publish release** button publishes the draft without the installer, and the only fix is a new version.
- Push the tag from `main`. `Release Eddy` stops on a tag whose commit isn't on `main`.
- Push 1 version tag at a time. Every release starts from the same Release Drafter draft.

To release a version:

1. Release the tooling, as [Release the tooling](#release-the-tooling) describes. For a patch version, skip this step when projects need no tooling change.
2. Ask Claude Code to follow `.eddy/skills/prepare-eddy-release/SKILL.md` with the version, then merge the pull request it opens. The pull request raises the `drevops/eddy-tooling` constraint to the latest tooling release, updates the dependencies of `composer.dev.json` and the root `package.json`, and sets the dev container image tag in `.devcontainer/devcontainer.json` to the version.
3. Optional: On the **Releases** page, click **Edit** on the draft release and edit its notes. `Release Eddy installer` sets the tag and the title to the version you push.
4. On an up-to-date `main`, tag the commit and push the tag:

   ```bash
   git tag 5.2.1
   git push origin 5.2.1
   ```

5. On the **Actions** tab, open the `Release Eddy` run for the tag. Click **Review deployments**, select `release` and click **Approve and deploy**, so the installer's build job can read the signing key.
6. Confirm that the `Release Eddy` and `Eddy dev container` runs pass.
7. Open the release. Confirm that it's published with these assets, where `TAG` is the version:
   - `install.php`
   - `eddy-TAG.tar.gz`
   - `SHA256SUMS`
   - `SHA256SUMS.asc`
   - `eddy-TAG.intoto.jsonl`

The installer release publishes a tag with a suffix as a pre-release, which never becomes the latest release. A version older than the latest release leaves "latest" on the newer one.

## Release 1 part on its own

Each part has a workflow that you run from the **Actions** tab: select the workflow, click **Run workflow** and keep **Use workflow from** on `main`. The installer and docs releases take an optional version. Without one, they take the nearest version tag of the branch, which on `main` is the latest Eddy release.

### Release the tooling

The tooling release needs a version, such as `1.3.0`, that's higher than every published tooling release. It stops when the tag already exists on `drevops/eddy-tooling`. Its publish job writes to the mirror through the `DrevOps Eddy Publisher` GitHub App, after you approve the `tooling-release` environment.

To release the tooling:

1. Run `Release Eddy tooling` with the version.
2. Open the run, check the mirror commit, the source commit and the checksum in the summary of its build job, then approve the `tooling-release` deployment.
3. Confirm that the verify job passes.

[Tooling releases](https://eddy.drevops.com/contributing/tooling-releases#release-the-package) covers the version rules, the release notes and the checks the workflow makes.

### Release the installer

Run `Release Eddy installer` to finish the installer of a version whose `Release Eddy` run didn't publish it. The version must be a tag on `main`, and the workflow builds the installer from that tag, whatever branch you run it from. It needs the same approval of the `release` environment as a release of Eddy. A published release takes no new assets, so the run passes only when the release has no installer yet or already has the same one.

### Release the docs

Run `Release Eddy docs` to deploy a docs change between releases. The workflow builds the site from the branch you run it from. The footer shows the version you enter, which must be a tag on `main`, such as `5.2.1`. An empty version shows the nearest version tag of the branch.

## Fix a failed release run

The fix depends on the job that failed:

- After the `Release Eddy` check fails, nothing is built. When the tooling release it names is missing, release the tooling, then re-run the failed jobs. For any other cause, fix it on `main` and release a new version.
- After the installer's build job fails, the draft holds no new file. Re-run the failed jobs, or run `Release Eddy installer` with the version.
- A re-run of the installer's publish job passes when the published release already holds the same `install.php`.
- After the installer's verify job fails, the release stays published and takes no new file. Fix the cause on `main` and release a new version.
- After the docs release fails, run `Release Eddy docs` with the version.

The installer's publish job stops on a release published without its files, such as one published with the **Publish release** button. Release a new version.

## What each workflow checks

`Release Eddy` checks the tag before it calls anything:

1. Checks that the tag is a version and that its commit is on `main`.
2. Checks that the release of `drevops/eddy-tooling` that the constraint in `composer.dev.json` starts from is published. For a minor or major version, it also checks that the newest tooling release the constraint allows holds `.eddy/tooling/` of the tag, `README.md` aside. That release must also pass its provenance check.

`Release Eddy installer` runs 3 jobs. Only the first job reads the signing key, and only the second one writes to the repository:

1. `eddy-release-installer-build` runs in the `release` environment with a read-only token. It builds `eddy-TAG.tar.gz` from the tag with `git archive`, since GitHub's own archives carry no promise that their bytes stay the same. It stamps `install.php` with the version and the archive's URL and SHA-256 checksum through `.eddy/docs/scripts/stamp-installer.mjs`, and runs the stamped installer against the local archive in an empty directory. It writes `SHA256SUMS` and signs it as `SHA256SUMS.asc`, but only with the key that keys.openpgp.org has confirmed for `RELEASE_GPG_KEY_EMAIL`. Then it checks the signature with `gpgv` and `.eddy/installer/verify-release.php`, and attests the files into `eddy-TAG.intoto.jsonl`, where OpenSSF Scorecard reads provenance.
2. `eddy-release-installer-publish` holds a token that writes releases, and no secret. It waits in the `release-drafter` concurrency group, which `Draft release notes` runs in too, because Release Drafter sets its draft's tag back to its own guess. It checks the files and that the tag still points to the commit they came from. It moves the draft to the tag, or creates one, uploads the 5 files and publishes the release.
3. `eddy-release-installer-verify` downloads the published files and checks the signature, the checksums and the attestations again. For the latest release, it checks that `https://github.com/drevops/eddy/releases/latest/download/install.php` and `https://eddy.drevops.com/install` serve the published installer byte for byte. Then it runs the published installer, which downloads the archive from the release and verifies it.

`Release Eddy docs` checks that the version is a tag on `main` and fails when the built site holds `/install`. It deploys to the `github-pages` environment.

`Eddy dev container` publishes the images that a project installed with a dev container names, such as `ghcr.io/drevops/eddy-devcontainer-php8.3:5.2.1`. On the tag, it lints the `Dockerfile` and builds the image of each PHP version on an amd64 and an arm64 runner. It tests each image with goss, and builds, lints and tests a generated project in the images of PHP 8.3 and 8.5. It checks that the tag is a version on `main`. Then it tags each image with the version, adds `latest` when the version is the newest release without a suffix, and attests the image. Each image is built again from the tag, so it passes every test before it gets a tag. The images go out without provenance or SBOM manifests, so a package lists only the `canary`, `latest` and version tags. Each package of `ghcr.io/drevops/eddy-devcontainer-php<version>` must be public, so projects can pull its images.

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
   gh attestation verify release-check/install.php --bundle release-check/eddy-5.2.1.intoto.jsonl --repo drevops/eddy
   ```

[Verify the installer](https://eddy.drevops.com/installation#verify-the-installer) shows the checks for users.

## Manage the signing key

The `Eddy Release Signing` key has the fingerprint `7B8D 3C97 93E0 FF52 EAAB  FEC8 E532 2FD0 EC15 511E` and expires on 2028-11-09. Its public half is on [keys.openpgp.org](https://keys.openpgp.org/search?q=7B8D3C9793E0FF52EAABFEC8E5322FD0EC15511E), confirmed for `alex+eddy@drevops.com`. The installer release signs with the private half, which it reads from the `GPG_PRIVATE_KEY` secret. `VerifyReleaseTest` fails until `SIGNING_KEY_FINGERPRINT` in `.eddy/installer/verify-release.php` and the fingerprint in `.eddy/CLAUDE.md`, `README.md` and `.eddy/docs/content/installation.mdx` agree.

keys.openpgp.org returns 1 key for an address, so the signing address belongs to Eddy alone. A plus address such as `alex+eddy@drevops.com` reaches the same mailbox.

### Store the signing key

To publish the key and store its secrets in the `release` environment:

1. Add the signing address to the key as a user ID, unless the key already has it:

   ```bash
   gpg --quick-add-uid 7B8D3C9793E0FF52EAABFEC8E5322FD0EC15511E 'Eddy Release Signing <alex+eddy@drevops.com>'
   ```

2. Upload the public half to keys.openpgp.org:

   ```bash
   gpg --export 7B8D3C9793E0FF52EAABFEC8E5322FD0EC15511E | curl -T - https://keys.openpgp.org
   ```

3. Open the link that the upload prints, and request verification of `alex+eddy@drevops.com`. Confirm the address from the email that keys.openpgp.org sends.
4. Create the `release` environment:

   ```bash
   gh api -X PUT repos/drevops/eddy/environments/release
   ```

5. Store the private key as `GPG_PRIVATE_KEY`:

   ```bash
   gpg --armor --export-secret-keys 7B8D3C9793E0FF52EAABFEC8E5322FD0EC15511E | gh secret set GPG_PRIVATE_KEY --env release --repo drevops/eddy
   ```

6. Store the confirmed address as `RELEASE_GPG_KEY_EMAIL`, and the passphrase as `GPG_PASSPHRASE`. Each command prompts for its value:

   ```bash
   gh secret set RELEASE_GPG_KEY_EMAIL --env release --repo drevops/eddy
   gh secret set GPG_PASSPHRASE --env release --repo drevops/eddy
   ```

7. Set the protection rules of the `release` environment, as [Environments](#environments) lists.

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

3. Store the extended private key again. `GPG_PRIVATE_KEY` still holds the copy with the old expiry date:

   ```bash
   gpg --armor --export-secret-keys 7B8D3C9793E0FF52EAABFEC8E5322FD0EC15511E | gh secret set GPG_PRIVATE_KEY --env release --repo drevops/eddy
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

Each release job that holds a credential runs in an environment, in **Settings > Environments** of `drevops/eddy`. The following table lists their settings:

| Environment | Holds | Required reviewer | Deployment branches and tags |
|---|---|---|---|
| `release` | `GPG_PRIVATE_KEY`, `GPG_PASSPHRASE`, `RELEASE_GPG_KEY_EMAIL` | You | Tags that match `[0-9]*`, and the `main` branch for a manual installer release |
| `tooling-release` | `EDDY_PUBLISHER_APP_CLIENT_ID`, `EDDY_PUBLISHER_APP_PRIVATE_KEY` | You | The `main` branch |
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
| `main` ruleset                  | Pull requests and required checks, with no deletion and no force push |
| `tags` ruleset                  | Only the maintain and admin roles create, move or delete a tag |

Scaffold's `install.sh github` command applies the security settings and both rulesets. It reads a token with **Administration: write** from `SCAFFOLD_GITHUB_TOKEN`. Its labels and general settings are Scaffold's, so leave them out. Preview the changes with `--dry-run`:

```bash
curl -fsSL https://getscaffold.dev/install.sh | bash -s -- github --github-owner=drevops --github-repo=eddy --no-github-labels --no-github-settings --dry-run
```

To apply the changes, run the command again without `--dry-run`.

The settings of the tooling mirror, `drevops/eddy-tooling`, are in [Mirror settings](https://eddy.drevops.com/contributing/tooling-releases#mirror-settings).

<!-- cspell:ignore goss intoto EAAB gpgv keyserver openpgp SBOM subkey subkeys -->
