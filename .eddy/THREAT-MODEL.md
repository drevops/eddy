# Threat model: Eddy (drevops/eddy)
<!-- threat-model-format: 1 -->

## System
Eddy is a template for a contributed Drupal module or theme. A developer downloads `install.php` from `https://eddy.drevops.com/install`, a 302 to the installer of the latest GitHub release, and runs it on their own machine. The installer downloads the template archive and rewrites it into a project.
Every generated project runs the shipped workflows, `scripts/eddy-tooling` and the `drevops/eddy-tooling` Composer package. That package is mirrored from `.eddy/tooling/` to `drevops/eddy-tooling` and served through Packagist. A project with a dev container runs the `ghcr.io/drevops/eddy-devcontainer-php<version>` images built from `.eddy/devcontainer/`.
1 maintainer operates the repository, the release environments, the mirror, the GHCR packages and the docs site. `.github/CODEOWNERS` names 1 owner.
`.eddy/`, `RELEASING.md` and the `eddy-*.yml` workflows don't ship: `scaffold_paths()` of the installer removes them, and `.gitattributes` marks them `export-ignore` apart from `.eddy/installer/install.php`, which every archive keeps. `.eddy/tests/`, `.eddy/ci/tests/`, `.eddy/assets/` and `.eddy/skills/` are maintainer tooling, apart from the update skill redirect that S4 describes, which projects download from `main`.
Repository and mirror settings, such as rulesets, environments and immutable releases, live in GitHub. `RELEASING.md` and `.eddy/docs/content/contributing/tooling-releases.mdx` document them.

## Principals
- P1 Download path: anyone who can serve or alter bytes between a release and the developer, such as a CDN, a redirect or a release asset host. Controls: the bytes of `install.php`, the template archive and `SHA256SUMS`. Trusted for: nothing.
- P2 Fork pull request author: any GitHub user. Controls: the code of a pull request, which `eddy-test.yml`, `test.yml`, the build legs of `eddy-publish-devcontainer.yml` and the dev job of `eddy-deploy-site.yml` run. Trusted for: nothing. Fork runs get no secrets and a read-only token, as GitHub runs them.
- P3 Upstream publishers: Packagist, the GitHub release assets of `php/pie`, `ahoy-cli/ahoy` and `goss-org/goss`, `krakjoe/pcov` through the `pecl/pcov` entry on Packagist, nodejs.org, `nodejs/release-keys`, Debian and Cloudflare apt, MCR, npm and Docker Hub. Controls: the artifacts that the builds and the tooling download. Trusted for: content that matches a pinned checksum, digest or signature. The pcov source and cloudflared are trusted with no pin.
- P4 Renovate bot: opens `deps/` pull requests that move versions, digests and pinned checksums. Controls: a version and the checksum on the line after it. Trusted for: an automerge after checks pass and the release is 3 days old. Updates of the Node.js release keys never automerge.
- P5 Project developer: runs `install.php` and the tooling on their own machine or in CI. Controls: prompt answers, `INSTALL_*` variables, `scripts/.eddy-tooling-version`, an optional `composer.dev.json`, the tool configuration files in the project root, `.env`, `WEBSERVER_HOST`, `CLOUDFLARE_TUNNEL` and `DEPLOY_*`. Trusted for: their own machine and project.
- P6 Collaborator with write access: pushes branches of `drevops/eddy`. A branch whose name contains `eddy-tooling` runs its own copy of `eddy-mirror-tooling.yml`. Trusted for: opening pull requests. A merge to `main` needs a code owner review for the paths in `.github/CODEOWNERS`.
- P7 Maintainer (code owner, maintain or admin role): merges to `main`, pushes version tags and approves the `installer-signing`, `tooling-mirror-branch`, `tooling-release`, `devcontainer-release` and `release` environments. Trusted for: everything.

## Assets
- A1 `install.php` and `eddy-<version>.tar.gz` of each release, and `/install` on eddy.drevops.com: code that every new project runs.
- A2 The `Eddy Release Signing` GPG key in the `installer-signing` environment: with it, any installer passes verification.
- A3 The `DrevOps Eddy Publisher` App key: it can create tags on `drevops/eddy-tooling`. Every project installs the newest tag within its `~` constraint on a fresh install.
- A4 The dev container images on GHCR: they run with the developer's workspace and credentials mounted.
- A5 Files that ship to every project: the workflows, `scripts/eddy-tooling`, `renovate.json` and the command wrappers. Their secrets in a project: `DEPLOY_SSH_KEY` for the Drupal.org push, in the `release` and `canary` environments, and `CODECOV_TOKEN`.
- A6 The docs sites on GitHub Pages (eddy.drevops.com) and Netlify, and `NETLIFY_AUTH_TOKEN`.
- A7 The developer's machine: the local Drupal site, its webserver, WebDriver and tunnel ports.

## Wanted
- W1 Code that no code owner reviewed on `main` reaches a signed installer, a tooling tag or a released image. Where: S2, S3, S6. Why: each one ships to every project. (assumed)
- W2 A tag, release or Packagist version of `drevops/eddy-tooling` that no `drevops/eddy` commit on `main` holds. Where: S3, S4. Why: Composer installs it in every project. Source: the threat table in `.eddy/docs/content/contributing/tooling-releases.mdx`.
- W3 The installer extracts or runs a template that fails its stamped checksum, or `verify-release.php` accepts a signature from another key. Where: S1. Why: it runs on the developer's machine. (assumed)
- W4 A secret (A2, A3, `NETLIFY_AUTH_TOKEN`, `DEPLOY_SSH_KEY`) or a write token reaches fork code, a same-repository pull request or another branch, or an unapproved run. Where: S2, S3, S5, S7, S8. Why: each secret writes to a release, the mirror or a site. (assumed)
- W5 A dev container download with no pin, or a Renovate update that moves a trust root or a checksum with no human review. Where: S6. Why: the image is a supply-chain hop for every dev container project. (assumed)
- W6 A shipped command or workflow that passes project input to a shell, a force push or a listener beyond loopback. Where: S4, S5. Why: it runs in every project. (assumed)
- W7 The prod docs site serves an installer at `/install`, or deploys from a ref that isn't on `main`. Where: S7. Why: `/install` must redirect to the signed release. (assumed)

## Not wanted

## Validation
- V1 A finding names the principal, the trigger (event, ref, fork or same-repository pull request) and the path to the sink. A workflow finding shows the `if:`, `environment:` and `permissions:` that the path passes.
- V2 The GitHub settings that `RELEASING.md` (Environments, Repository settings) and `tooling-releases.mdx` (Mirror settings) list count as in place. A finding that needs 1 of them turned off says so. (assumed)
- V3 A supply-chain finding names the artifact, the URL it comes from and what pins it, or states that nothing pins it.
- V4 Checks in this repository: `npm --prefix .eddy/ci/tests test` runs the bats tests of `.eddy/ci/`. `composer --working-dir=.eddy/tests test -- --group=p0` runs `VerifyReleaseTest`, `RenovateConfigTest`, `DevcontainerTest` and `InstallHelpersTest`. `npm --prefix .eddy/docs test` tests the docs site. The `eddy-test-workflows` job of `eddy-test.yml` runs actionlint and zizmor.

## Surfaces
### S1 Installer and template download
- paths: `.eddy/installer/**`, `.eddy/docs/scripts/stamp-installer.mjs`, `.eddy/docs/src/installer.js`, `.gitattributes`
- reached by: P1, P5
- input: the downloaded archive (the stamped `TEMPLATE_ARCHIVE_URL`, the GitHub archive of the version, or `INSTALL_TEMPLATE_ARCHIVE`), `INSTALL_TEMPLATE_ARCHIVE_SHA256`, `SHA256SUMS` and `SHA256SUMS.asc`, the prompt answers and `INSTALL_*` variables (`process()` accepts only the Drupal majors of `drupal_version_options()`, and `core_version_requirement()` renders each from `drupal_version_constraints()`), the `origin` remote URL, the current git branch (`current_git_branch()`, which `default_workflow_branches()` writes escaped and single-quoted into the workflow branch filters), `EDDY_GITHUB_TOKEN`, `INSTALL_BOOTSTRAP`, the GitHub API responses of the repository setup, and the notes of the installer's release, which an unauthenticated GitHub API request reads and `install.php` writes to `.artifacts/eddy-release-notes.md` for the update skill.
- invariants:
  - I1 A stamped installer hashes the archive and refuses it unless the hash equals `TEMPLATE_ARCHIVE_SHA256`, before it writes or extracts anything. `INSTALL_TEMPLATE_ARCHIVE` replaces the stamped archive and its checksum: the hash must equal `INSTALL_TEMPLATE_ARCHIVE_SHA256`, and without that variable no hash check runs. Enforced: `.eddy/installer/install.php` `template_archive`, `download_template`.
  - I2 A checksum from the stamp or `INSTALL_TEMPLATE_ARCHIVE_SHA256` must be 64 hex digits, or the install stops. Enforced: `.eddy/installer/install.php` `template_archive_sha256`.
  - I3 An archive with no known checksum prints the "not verified" warning. The release workflow fails when a release installer prints it. Enforced: `.eddy/installer/install.php` `install_from_archive`; `.github/workflows/eddy-release.yml` steps `Check installer` and `Check published installer`.
  - I4 `SHA256SUMS.asc` passes only with a `VALIDSIG` line that names `SIGNING_KEY_FINGERPRINT`. `gpgv` checks it against a keyring that holds only the key fetched by that fingerprint. Enforced: `.eddy/installer/verify-release.php` `verify_release`, `is_signed_by`.
  - I42 The GitHub setup sends the token to `origin` only after the fetch URL and every push URL of `origin`, as git resolves them, name the configured repository. It checks again after it adds `origin`. Enforced: `.eddy/installer/install.php` `github_check_origin`, called from `github_configure` and `github_push`.
- sinks: `tar -xzf` into the developer's directory, `proc_open` of the extracted `.eddy/installer/install.php`, rewrites and deletions under the target directory. The rewrites include the `permissions.allow` list of `.claude/settings.json`, from which `trim_claude_settings_permissions()` and `remove_claude_settings_commands()` only remove entries: those of an unselected command wrapper and the `Bash(ahoy <command>)` and `Bash(make <command>)` entries of the `commands` of each removed tool in `tool_specs()`. With `EDDY_GITHUB_TOKEN` set, the GitHub setup and the `github` command send the token to `INSTALL_GITHUB_API_URL` and, through a git `extraheader`, to `INSTALL_GITHUB_URL`. They create a repository (public by default), push the project, and change its settings, rulesets and `release` and `canary` environments. They delete every deployment branch and tag policy of both environments other than the default branch, and read the names of the repository and environment secrets, never their values. They print only the `DEPLOY_*` names among them.

### S2 Installer release pipeline
- paths: `.github/workflows/eddy-release.yml`, `.github/release-drafter.yml`, `.eddy/ci/check-release-tag.sh`, `.eddy/ci/check-tooling-release.sh`, `.eddy/ci/check-devcontainer-tag.sh`, `.eddy/ci/check-devcontainer-images.sh`, `.eddy/ci/sign-checksums.sh`, `.eddy/ci/create-eddy-release.sh`, `.eddy/ci/lib.sh`, `.eddy/tooling-version`, `RELEASING.md`
- reached by: P7 (tag push), P6 (code merged into the tagged commit)
- input: the tag name and tree, Release Drafter drafts, the tooling release assets, the image attestations.
- invariants:
  - I5 The tag must be an ancestor of the default branch. Enforced: `.eddy/ci/check-release-tag.sh` (`git merge-base --is-ancestor`).
  - I6 Only `eddy-release-build-installer` reads the GPG secrets, in the `installer-signing` environment, with `contents: read`. The only `contents: write` job, `eddy-release-create-github-release`, holds no secret. Enforced: `.github/workflows/eddy-release.yml` job `environment:` and `permissions:`.
  - I7 The job signs the checksums only when the key that keys.openpgp.org confirms for `EDDY_INSTALLER_GPG_KEY_EMAIL` has the fingerprint of the secret key. Enforced: `.eddy/ci/sign-checksums.sh`.
  - I8 The job publishes the release only while the tag still points to `GITHUB_SHA`. A release that's already published passes only with the same installer. Enforced: `.eddy/ci/create-eddy-release.sh` `check_tag`; `.eddy/ci/lib.sh` `release_published_with`.
  - I9 The publish job checks `SHA256SUMS` and the attestation of each asset again after the artifact download. Enforced: `.github/workflows/eddy-release.yml` step `Verify release assets`.
  - I10 The tooling release that the constraint in `.eddy/tooling-version` starts from is published. On an `X.Y.0` tag, the newest release that the constraint allows carries an attestation from `eddy-mirror-tooling.yml` on `main`. That release also holds `.eddy/tooling/` of the tag, compared recursively. The comparison leaves out exactly the paths `README.md`, `assets/composer.dev.json`, `assets/package.json` and `assets/package-lock.json`, so the dependency manifests of the release can differ from the tag's. The constraint is the template's own, which generated projects never receive, so the check doesn't cover the release a new project installs (see S4). Enforced: `.eddy/ci/check-tooling-release.sh`.
  - I11 Each image that the template names carries an attestation from `eddy-publish-devcontainer.yml` on `main`, built from the tag's `.eddy/devcontainer/`. A pinned digest must match the image. Enforced: `.eddy/ci/check-devcontainer-images.sh`.
- sinks: GPG signing, `gh release create` and `gh release edit`, build attestations (`id-token: write`).

### S3 Tooling mirror and releases
- paths: `.github/workflows/eddy-mirror-tooling.yml`, `.eddy/ci/push-tooling-mirror.sh`, `.eddy/ci/check-tooling-version.sh`, `.eddy/ci/create-tooling-release.sh`, `.eddy/ci/verify-packagist.sh`
- reached by: P6 (a push to `main` through a merged pull request, or to an `eddy-tooling` branch), P7 (manual run and approval)
- input: `.eddy/tooling/` of the pushed commit, the `version` input, the tags and commits of the mirror, Packagist metadata.
- invariants:
  - I12 The jobs that mint the App token run in `tooling-mirror-main` on `main`, in `tooling-mirror-branch` with a reviewer's approval on other branches, or in `tooling-release` with a reviewer's approval. Enforced: `.github/workflows/eddy-mirror-tooling.yml` `environment:` of `eddy-mirror-tooling-push-branch` and `eddy-mirror-tooling-create-github-release`.
  - I13 The build job releases a mirror commit only when its tree equals `.eddy/tooling` of `GITHUB_SHA`. Enforced: `.github/workflows/eddy-mirror-tooling.yml` `eddy-mirror-tooling-build-archive` step `Check mirror commit`.
  - I14 The version matches `X.Y.Z` with an optional `alpha`, `beta` or `rc` suffix. It's higher than every release and has no tag yet. Enforced: `.eddy/ci/check-tooling-version.sh`.
  - I15 The archive attestation must name `eddy-mirror-tooling.yml` and `refs/heads/main`. Enforced: `.github/workflows/eddy-mirror-tooling.yml` step `Verify attestations`.
  - I16 The commit that Packagist lists for the version must equal the mirror commit. Enforced: `.eddy/ci/verify-packagist.sh`.
- sinks: `git push` to `drevops/eddy-tooling`, tag and release creation with the App token.

### S4 Tooling commands in projects
- paths: `.eddy/tooling/**`, `scripts/eddy-tooling`, `scripts/.eddy-tooling-version`, `scripts/*.sh`, `composer.dev.json`, `Makefile`, `.ahoy.yml`
- reached by: P5, P3
- input: environment variables (`WEBSERVER_*`, `WEBDRIVER_*`, `DEPLOY_*`, `CLOUDFLARE_TUNNEL`, `GITHUB_TOKEN`, `DRUPAL_VERSION`), the constraint in `scripts/.eddy-tooling-version`, the patches in an optional `composer.dev.json`, the package that Packagist resolves for `drevops/eddy-tooling` with no lock file or checksum, Composer and npm packages, the Selenium image, the chromedriver download.
- constraint: a generated project doesn't ship `scripts/.eddy-tooling-version`, and the template holds no copy of it. `InstallProcessTest` fails when a generated project holds one. The first run of `scripts/eddy-tooling` resolves `*`, the newest stable release of any major, and writes `~X.Y.Z` of that release to the file. Until the project commits the file, every CI run installs the newest release. When `scripts/eddy-tooling` can't record the release, every run reinstalls the newest release until it records one, on a local checkout too.
- dev setup: the standard dev dependencies, the tool configuration files, `package.json`, `package-lock.json` and `.npmrc` come from `.eddy/tooling/assets/` of the package that Packagist resolves. The signed template archive holds none of them. A file of the same name in the project root replaces the tooling's copy, and `eddy-eject` writes that copy into the project root. Several of these files are code that the tool runs during `lint` and `test`, such as `eslint.config.mjs`, `.stylelintrc.js`, `jest.config.js` and `rector.php`, so a project copy runs with the developer's (P5) rights. The package also carries patches for dependencies of the build under `patches/<vendor>/<package>/`, which `eddy-assemble` applies under I20.
- agent skills: the package ships agent instructions in `skills/<name>/SKILL.md`, and the project's `AGENTS.md` has the agent follow them from `vendor/drevops/eddy-tooling/skills/`. Nothing copies them into the project. `update-consumer-eddy` runs the `install.php` of a release only after its checksum matches the release's `SHA256SUMS`, and checks the GPG signature of `SHA256SUMS` by the pinned fingerprint when `gpg` is installed, or asks the user without it. It follows the release notes as instructions. It reads the repository's rulesets, branch protection, environments and secret names with the user's `gh` login, and runs the `github` command of the same verified installer with an `EDDY_GITHUB_TOKEN` only after the user agrees. That copy sits in `.artifacts/tmp/eddy-update/` while the build, lint and tests run, and nothing checks it again before it gets the token. A project without the skill in its tooling downloads it from `main` of `drevops/eddy`, which nothing pins, and so does the redirect at `.eddy/skills/update-consumer-eddy/SKILL.md`, which older `AGENTS.md` files download (see G2).
- invariants:
  - I17 The Selenium container publishes WebDriver on `127.0.0.1` only. Enforced: `.eddy/tooling/src/eddy-browser-start` (`docker run ... -p 127.0.0.1:`).
  - I18 `eddy-browser-start` reuses a running chromedriver only when the current user owns it. Enforced: `.eddy/tooling/src/eddy-browser-start` `process_owned_by_current_user`.
  - I19 npm runs no install scripts in the build or the chromedriver install. Enforced: `.eddy/tooling/src/eddy-assemble` (`npm ci --ignore-scripts`); `.eddy/tooling/src/eddy-browser-start` (`npx -y --ignore-scripts`); `.eddy/tooling/assets/.npmrc` `ignore-scripts=true`, which `eddy-assemble` copies into `build/`.
  - I20 `eddy-assemble` applies a dependency patch only after a clean `patch --dry-run`. Enforced: `.eddy/tooling/src/helpers.php` `patch_package`.
  - I21 `eddy-deploy` pushes nothing unless `DEPLOY_PROCEED` is `1`. Enforced: `.eddy/tooling/src/eddy-deploy`.
  - I22 With the tunnel on, Drupal trusts proxy headers only from `127.0.0.1` and `::1`. Enforced: `.eddy/tooling/src/helpers.php` `tunnel_write_settings`.
  - I39 `eddy-eject`, which `make eject` and `ahoy eject` call with the developer's arguments, writes only names that match a file of the tooling's assets directory, and refuses a path the project already has. Enforced: `.eddy/tooling/src/eddy-eject` (`asset_files` check before any write).
  - I40 `eddy-lint-spell` passes no developer input to the shell. Its `passthru()` command runs `build/node_modules/cspell/bin.mjs` with fixed arguments and quotes each path with `escapeshellarg()`. Enforced: `.eddy/tooling/src/eddy-lint-spell`.
  - I44 The `lint-js` and `lint-fix-js` scripts of the build's `package.json`, which a shell runs, name the linked items of the project root only while the machine name and each item name hold just letters, digits, `.`, `_` and `-`, and fall back to a fixed glob otherwise. Enforced: `.eddy/tooling/src/helpers.php` `render_tool_config`, called by `eddy-assemble` with `extension_items()`.
- sinks: shell commands through `passthru`, `git push --force` to `DEPLOY_REMOTE`, `docker run`, Composer installs, the public Cloudflare quick tunnel.

### S5 Shipped workflows
- paths: `.github/workflows/test.yml`, `.github/workflows/deploy.yml`, `.github/workflows/audit.yml`, `.github/workflows/assign-author.yml`, `.github/workflows/draft-release-notes.yml`
- reached by: P2, P6, P7
- input: pull request code, the `workflow_run` event of `Test`, repository variables and secrets.
- invariants:
  - I23 `deploy.yml` runs only for a successful `push` run of `Test` from the same repository, and checks out the commit that run tested. Enforced: `.github/workflows/deploy.yml` `jobs.deploy.if` and `ref: ${{ github.event.workflow_run.head_sha }}`.
  - I24 Each of these workflows sets `permissions: {}` at the top, and each job grants its own. Enforced: the top-level `permissions:` of each file.
  - I41 A version tag deploys only after a required reviewer of the `release` environment approves it, when the environment has reviewers. Only the default branch and `.x` branches without a `-` take `canary` in its place. A tag named like the default branch, or ending in `.x` without a `-`, takes `canary` too; the tag ruleset and the version check of the deploy step limit that path. The deploy step deploys a version tag only when its commit is on the default branch or on a branch named like `[0-9]+.x`, so anyone who can push such a branch (P6) can put any commit under a version tag, which still waits for the `release` review. A branch of 4 or more digits, such as `1000.x`, passes the tag check but falls outside the `default-branch` ruleset; the tag ruleset and the `release` reviewers still gate its tags. Enforced: `.github/workflows/deploy.yml` `jobs.deploy.environment` and the tag check of the `Deploy to Remote` step.
  - I43 Only `deploy.yml` jobs in `release` (version tags, required reviewers) or `canary` (default branch and `.x` branches) read `DEPLOY_SSH_KEY`. Both environments allow only the default branch and the major branches that `[0-9].x`, `[0-9][0-9].x` and `[0-9][0-9][0-9].x` match, so a pull request job on its merge ref, or a job of any other workflow on another pushed branch, can't enter them. A job of any workflow on a pushed major branch can enter them, which gives P6 nothing that the `canary` deployment of that branch doesn't. `workflow_run` runs the default branch's workflow file. A push to a `.x` branch without a `-` still deploys through `canary` with no review, and the job runs `scripts/eddy-tooling` and `eddy-deploy` from that branch's checkout, so anyone who can push such a branch (P6) reaches the key. A generated project's `test.yml` filters on `'[0-9]+.x'` by default, so a new major branch, such as `3.x`, reaches `canary` with no workflow edit; the filter was never a control, because a pushed commit can edit it. The installer sets those 3 patterns and a default branch outside them as the only deployment branches of both environments, and its `default-branch` ruleset protects the same branches, with the required checks enforced when a branch is created. GitHub creates a missing `canary` with no branch restriction on its first deployment, so an environment that the installer never set up holds the invariant only as far as its own branch policy does. A project that keeps a repository copy of the secret loses it entirely. Enforced: `.github/workflows/deploy.yml` `jobs.deploy.environment`; the deployment branch policies that `.eddy/installer/install.php` `github_apply_environment` sets; the repository settings in `RELEASING.md` "Environments".
  - I45 The Release Drafter job, which holds `contents: write`, runs only on a push to the default branch, whatever the branch filter of `draft-release-notes.yml` matches. Enforced: `.github/workflows/draft-release-notes.yml` `jobs.release-drafter.if`.
- sinks: `DEPLOY_SSH_KEY` and the push to Drupal.org, `CODECOV_TOKEN`, the write token of Release Drafter.

### S6 Dev container image
- paths: `.eddy/devcontainer/**`, `.github/workflows/eddy-publish-devcontainer.yml`, `.eddy/ci/check-devcontainer-version.sh`, `.eddy/ci/recheck-devcontainer-version.sh`, `.devcontainer/devcontainer.json`, `renovate.json`
- reached by: P3, P4, P2 (build legs push nothing), P7 (release approval)
- input: upstream artifacts and Renovate pull requests:
  - PIE builds pcov from the commit that Packagist lists for `pecl/pcov`, downloaded from `krakjoe/pcov`, with no pinned checksum. The image trusts Packagist metadata and that upstream for the pcov source.
  - `pie.phar` has a pinned checksum and stays on `PATH` in the published images.
  - Renovate moves the checksums of `pie.phar`, the Ahoy checksums file and goss `SHA256SUMS` together with their versions, after the 3-day minimum release age, with automerge.
  - The `nodejs/release-keys` commit is the trust root of the Node.js signature check. Renovate moves it to the `main` branch of that repository with automerge off and no minimum release age.
- invariants:
  - I25 Every base stage is pinned by digest. Enforced: `.eddy/devcontainer/Dockerfile` `FROM ...@sha256:` lines.
  - I26 `pie.phar` and the Ahoy checksums file must match their pinned `sha256=`, and the Ahoy binary must match that file. Enforced: `.eddy/devcontainer/Dockerfile` PIE and Ahoy `RUN` steps.
  - I27 The image installs Node.js only when `SHASUMS256.txt.asc` yields a `VALIDSIG` against the keyring of the pinned release-keys commit. The tarball must match the verified sums. Enforced: `.eddy/devcontainer/Dockerfile` Node.js `RUN` step.
  - I28 apt trusts only the Cloudflare key with the pinned fingerprint, and that keyring holds exactly 1 key. Enforced: `.eddy/devcontainer/Dockerfile` cloudflared `RUN` step.
  - I29 goss `SHA256SUMS` and `dgoss` must match pinned checksums. Enforced: `.github/workflows/eddy-publish-devcontainer.yml` `eddy-publish-devcontainer-build-image` env `GOSS_SHA256SUMS_SHA256` and `DGOSS_SHA256`.
  - I30 Only a push to `main`, or a manual run on `main` with a version, pushes images. A release run needs a version that no published Eddy release has, the `devcontainer-release` approval and a second check after it. Enforced: `.github/workflows/eddy-publish-devcontainer.yml` `PUSH_IMAGES` and `environment:`; `.eddy/ci/check-devcontainer-version.sh`; `.eddy/ci/recheck-devcontainer-version.sh`.
  - I31 Renovate holds an update until its release is 3 days old, and no package rule shortens that age. The release-keys update has no release timestamp, so its rule skips the age check and turns automerge off. Enforced: `renovate.json` `minimumReleaseAge` and `packageRules`; `.eddy/tests/src/Unit/RenovateConfigTest.php` `testMinimumReleaseAge`, `testUpdatePolicy`.
  - I32 Every pinned checksum and image digest sits next to a version that a Renovate manager reads. Enforced: `.eddy/tests/src/Unit/DevcontainerTest.php`.
- sinks: image layers that run in the developer's container, the GHCR push (`packages: write`), the image attestation.

### S7 Documentation site
- paths: `.eddy/docs/**`, `.github/workflows/eddy-deploy-site.yml`
- reached by: P2, P6, P7
- input: pull request code of the site, the `version` input, npm packages, such as `@docusaurus/plugin-client-redirects` at an exact version. The plugin builds static redirect pages from the fixed routes in `.eddy/docs/docusaurus.config.js`, so no request sets a redirect target, and it adds no `/install` route.
- invariants:
  - I33 The prod deploy runs only on a version that's a tag on `main`. Enforced: `.github/workflows/eddy-deploy-site.yml` `eddy-deploy-site-prod`, which runs `.eddy/ci/check-release-tag.sh`.
  - I34 The prod build fails when it holds `/install`. Enforced: `.github/workflows/eddy-deploy-site.yml` step `Check that the site holds no installer`.
  - I35 The Netlify deploy runs only when its secrets are set, so fork pull requests skip it. Enforced: `.github/workflows/eddy-deploy-site.yml` step `Deploy site to Netlify` `if:`.
  - I36 Both jobs install npm packages with no install scripts. Enforced: `.github/workflows/eddy-deploy-site.yml` (`npm ci --ignore-scripts`).
- sinks: the Netlify deploy (production on `main`), the GitHub Pages deploy, the unsigned installer of the dev site at `/install`.

### S8 Scaffold CI and tests
- paths: `.github/workflows/eddy-test.yml`, `.eddy/tests/**`, `.eddy/ci/tests/**`, `.eddy/ci/install-ahoy.sh`, `.eddy/assets/**`, `.eddy/skills/**`, `.eddy/tooling/skills/*/evals/**`, `.eddy/tooling/skills/*/.claude-plugin/**`
- reached by: P2, P6
- input: pull request code, the Prompty release that `install.php` embeds, the `HEAD` copy of `.eddy/tooling` that `.eddy/assets/update-assets.php` serves to Composer ahead of Packagist, the latest release's `install.php` that the install recording of `update-assets.php` downloads from `https://eddy.drevops.com/install` and runs, the release `install.php` that `.eddy/assets/record-claude.php` checks against the release's `SHA256SUMS`, with no GPG check of that file, and runs, and the docs, the update skill and the release notes that steer the Claude Code sessions it records. The `update-consumer-eddy` eval cases run `evals/fixtures/project.sh` on the maintainer's machine, which downloads the `install.php` of release 5.5.0, checks it against that release's `SHA256SUMS` with no GPG check, and runs it. The model sessions that `claude plugin eval` starts then run the update skill against that project. `.eddy/tooling/.gitattributes` keeps the eval suites and plugin manifests out of the tooling package.
- invariants:
  - I37 The embedded Prompty must match a release with a GitHub attestation and a `SHA256SUMS` signed by the pinned Prompty key. Enforced: `.github/workflows/eddy-test.yml` `eddy-test-embed`.
  - I38 The workflow token is `contents: read` at the top. Enforced: `.github/workflows/eddy-test.yml` top-level `permissions:`.
- sinks: `CODECOV_TOKEN` on same-repository runs, runners that run pull request code, the maintainer's global Composer `auth.json`, which `update-assets.php` copies into a `0700` Composer home under the system temp directory, the Claude Code sessions that `record-claude.php` starts on the maintainer's machine with Bash allowed and every permission dialog answered "Yes", which reach the maintainer's files, such as `~/.ssh` and the logins of `gh`, Composer and Claude Code, and `claude-install.svg` and `claude-update.svg`, which the docs site (A6) serves from those sessions' screens after `condense-cast.js` scrubs the paths and the account.

## Global invariants
- G1 Every action is pinned by commit SHA, and every checkout sets `persist-credentials: false`. Enforced: `.github/workflows/eddy-test.yml` `eddy-test-workflows` (zizmor with `.eddy/tests/zizmor.yml`, and actionlint).
- G2 A pull request that changes the workflows, `.eddy/ci/`, `.eddy/tooling/`, `.eddy/devcontainer/`, `.eddy/installer/`, `.eddy/skills/`, `.eddy/tooling-version`, the installer stamp, `scripts/eddy-tooling` or `.gitattributes` needs a code owner review. Enforced: `.github/CODEOWNERS`, with the `main` ruleset that `RELEASING.md` documents.
- G3 Template-only paths stay out of generated projects and, apart from the installer, out of every archive. Enforced: `.eddy/installer/install.php` `scaffold_paths`; `.gitattributes` `export-ignore`; `.eddy/tests/src/Unit/InstallHelpersTest.php`.
- G4 Verifiers fetch the release signing key from keys.openpgp.org by the pinned fingerprint, never from the repository. Enforced: `.eddy/installer/verify-release.php` `SIGNING_KEY_URL`, `SIGNING_KEY_FINGERPRINT`.
