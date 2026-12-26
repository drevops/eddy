# Eddy tooling

The commands that build, run, test and deploy a Drupal module or theme created from [Eddy](https://github.com/drevops/eddy), the Drupal extension scaffold. Eddy's command wrappers (`ahoy` and `make`) and its CI workflows call them, and you can run them directly as `vendor/bin/eddy-<command>` from the extension's root directory.

> [!IMPORTANT]
> This repository is a **read-only mirror** of the [`.eddy/tooling/`](https://github.com/drevops/eddy/tree/main/.eddy/tooling) directory of [`drevops/eddy`](https://github.com/drevops/eddy). Report bugs and propose changes [there](https://github.com/drevops/eddy/issues), not here. Each commit here corresponds to a commit in `drevops/eddy`, and its message body records the source commit.

## Installation

A project created from Eddy doesn't install this package with a plain `composer install`, because its `composer.json` belongs to the extension and the Drupal site is assembled into `build/` by the tooling itself. Instead, `scripts/eddy-tooling` installs the package into the project's `vendor/` directory. The command wrappers run it before the commands that need it, and CI runs it as a step of its own.

A project uses `scripts/eddy-tooling` as-is from Eddy: never modify it, by hand or with AI, since a scaffold update replaces it with the release's copy. To change what a command does, [patch the package](#patching-the-package) instead.

The installer installs the releases that the constraint in `scripts/.eddy-tooling-version` allows. The file holds 1 line, the Composer constraint:

```text
~1.6.2
```

A new project has no such file. Its first run of the installer installs the newest stable release and writes that release's `~X.Y.Z` constraint to the file. Commit the file: until you do, every fresh checkout and CI run installs the newest release on its own. Each scaffold update refreshes the constraint to the newest release. To hold a project on other releases, change the line and commit the file.

Keep the `~` constraint. It accepts patch releases but holds the minor version, so a new minor release reaches your project with the next scaffold update rather than in the middle of a CI run.

The package requires PHP 8.3 or newer, so every CI job and local build that installs it needs PHP 8.3 or newer too.

The installer runs Composer only when the constraint, the patches for the package or the contents of a local patch file change, or when a command is missing from `vendor/bin`. Otherwise it returns straight away, so running it before every command costs next to nothing. A local install keeps its patch release until `vendor/` is removed, which `ahoy reset` and `make reset` do.

## Commands

| Command              | Purpose                                                                                                                 |
|----------------------|-------------------------------------------------------------------------------------------------------------------------|
| `eddy-assemble`      | Assemble a Drupal codebase in `build/`, install dependencies, and symlink the extension.                                |
| `eddy-start`         | Launch the built-in PHP development server. Auto-discovers a free port in 8000-8099 and writes `.env`.                  |
| `eddy-stop`          | Stop the development server.                                                                                            |
| `eddy-provision`     | Install Drupal on the assembled site and enable the extension.                                                          |
| `eddy-login`         | Print a one-time login link without opening it in a browser, and draw it as a QR code when `LOGIN_QRCODE` is on.         |
| `eddy-lint-sdc`      | Validate the extension's Single Directory Components with `drupal/sdc_devel`, and fail on findings at or above `SDC_DEVEL_FAIL_LEVEL` (default `warning`). |
| `eddy-lint-spell`    | Check the project's spelling with the CSpell that `eddy-assemble` installs into `build/node_modules`. |
| `eddy-phpstan-baseline` | Write every error that PHPStan reports to `phpstan-baseline.neon` in the project root, in the format that Drupal.org GitLab CI reads. |
| `eddy-eject`         | Copy configuration files of this package into the project root, to change them there. See [Tool defaults](#tool-defaults). |
| `eddy-deploy`        | Mirror the extension to a remote git repository, such as Drupal.org, after checking that the branch or tag may deploy. Used in CI. |
| `eddy-browser-start` | Start the WebDriver backend used by FunctionalJavascript tests. Auto-discovers a free port from 4444 and writes `.env`. |
| `eddy-browser-stop`  | Stop the WebDriver backend.                                                                                             |
| `eddy-info`          | Print a summary of the environment, or a single field such as `site-url`, for the wrappers to consume.                  |
| `eddy-qrcode`        | Render a URL as a scannable QR code in the terminal.                                                                    |

`eddy-assemble` builds the Drupal version in `DRUPAL_VERSION`. When the variable isn't set, it builds the highest major in the `core_version_requirement` of the extension's `.info.yml` that has a stable release.

Before it touches `build/`, `eddy-assemble` reads the PHP requirement of the Drupal core release it resolved and stops when the PHP running it doesn't meet it, or when the `config.platform.php` that the extension's `composer.dev.json` or `composer.json` sets doesn't. It then sets `config.platform.php` in `build/composer.json` to that setting, or to the running PHP when the extension sets none, so a `platform` setting in the global Composer configuration doesn't change what gets installed. With `GITHUB_TOKEN` set, it passes the token to the Composer commands it runs through `COMPOSER_AUTH`, unless that variable is already set, and leaves the global Composer configuration alone.

Once those checks pass, and still before it touches `build/`, `eddy-assemble` stops the project's webserver when it's running, the way `eddy-stop` does: it runs the `stop-*.sh` [custom scripts](#custom-scripts), stops the tunnel, then stops the server. A failed check leaves the server running.

After it installs the dependencies, `eddy-assemble` fixes defects in some dependency releases with the patches in this package's `patches/` directory. It dry-runs each patch first and skips one that doesn't apply, such as a patch for a release that already has the fix.

`eddy-start`, `eddy-stop` and `eddy-assemble` only stop a webserver that serves the project's own `build/web`, so they leave another project's server running when 2 projects record the same port. `eddy-start` fails and names the process that holds the port instead of stopping it. Once it has launched the server, it waits up to `WEBSERVER_WAIT_TIMEOUT` seconds, a whole number of 1 or more that defaults to 5, for the server to accept connections.

`eddy-browser-stop` treats the WebDriver backend the same way. A chromedriver belongs to the project whose root it runs from, and a Selenium container to the project that its `eddy.project` label names, so `eddy-browser-stop` leaves the backend of another project running, along with any process on the port that isn't a chromedriver.

`eddy-browser-start` reuses a backend of the selected type that already accepts WebDriver sessions on the port, whichever project started it, since every session is independent. It reads the type from the `/status` response, whose `message` names ChromeDriver or Selenium Grid. It doesn't reuse a backend of the other type, because the browser reaches the webserver at a different address from each one.

When the port holds anything it doesn't reuse, `eddy-browser-start` replaces only the project's own backend, whichever type that is, so switching `WEBDRIVER_BACKEND` doesn't need an `eddy-browser-stop` first. It fails and names anything else that holds the port, such as another project's backend or another process. A stopped Selenium container holds no port, so it never blocks `eddy-browser-start`, and the `selenium` backend replaces it whichever project started it.

## Tool defaults

The package ships the configuration of every tool and the standard dev dependencies in `assets/`. A project keeps none of these files. `eddy-assemble` copies each one into `build/`, where the tools run:

| Tool                                     | Files in `assets/`                                                    |
|------------------------------------------|-----------------------------------------------------------------------|
| Every tool                               | `composer.dev.json`                                                   |
| PHPCS                                    | `phpcs.xml`                                                           |
| PHPStan                                  | `phpstan.neon`                                                        |
| Rector                                   | `rector.php`                                                          |
| Twig CS Fixer                            | `.twig-cs-fixer.php`                                                  |
| TwigStan                                 | `twigstan.php`, `twigstan-loader.php`                                 |
| PHPUnit                                  | `phpunit.xml`                                                         |
| ESLint                                   | `eslint.config.mjs`, `.prettierrc.json`, `.prettierignore`            |
| Stylelint                                | `.stylelintrc.js`                                                     |
| Jest                                     | `jest.config.js`                                                      |
| CSpell                                   | `.cspell.json`, `.cspell-project-words.txt`, read by `eddy-lint-spell` |
| ESLint, Stylelint, CSpell and Jest       | `package.json`, `package-lock.json`, `.npmrc`                         |

The build installs and configures every tool. The command wrappers and CI of a project run only the tools it selected when it was created.

Each configuration file comes from the first of these files that exists:

1. The project's `<name>.d<major>.<ext>`, such as `phpunit.d12.xml` in a Drupal 12 build
2. The project's `<name>.<ext>`
3. The package's `assets/<name>.d<major>.<ext>`
4. The package's `assets/<name>.<ext>`

A project file replaces the package's copy as a whole. `eddy-assemble` adapts the package's copy to the extension's type and machine name. It also sets the PHP version that PHPCS checks and Rector upgrades code to: the lowest version that `require.php` in the extension's `composer.json` allows, and PHP 8.3 at least. It names each project file it uses in its output. The npm files come as a pair: the project's `package.json` with its own `package-lock.json`, or the package's pair.

`eddy-assemble` copies each file rather than linking it, because PHPCS, PHPUnit, Rector and Twig CS Fixer resolve their paths from the real location of a linked configuration file. Run `assemble` again after you change a project file.

To change a file, copy the package's version into the project root with `eddy-eject`, then edit the copy:

```shell
vendor/bin/eddy-eject phpstan.neon
```

`eddy-eject` writes the file as `eddy-assemble` renders it for the extension. It accepts several files at once, and lists the files of the package when you name none. It won't overwrite a file the project already has. The `eject` command of `make` and Ahoy runs it.

`eddy-info` lists the files of the package that the project commits and the ones that `eddy-assemble` generates. Its `committed-files` and `generated-files` fields print each list on its own.

`eddy-assemble` merges the package's `assets/composer.dev.json` with the project's `composer.dev.json`, when the project has one. A constraint in the project's file replaces the package's constraint for that package. The project's own packages, patches and settings are added. To leave a package out, set its constraint to `false` in `require-dev`, such as `"drupal/coder": false`. With Composer 2.11 or later, the package's file holds new releases back for 3 days through `config.policy.cooldown`, apart from `drupal/*`, `symfony/*` and `twig/*`.

`eddy-lint-spell` runs the CSpell of `build/node_modules` against the project root. It uses the project's `.cspell.json` and `.cspell-project-words.txt` as they are when the project has both. Otherwise it writes `build/.cspell.json` on every run, from the project's or the package's `.cspell.json`, with the words of the project's or the package's `.cspell-project-words.txt`. Drupal.org GitLab CI reads that words file from the project root, so a project that adds words ejects it.

## Agent skills

The package ships skills for AI coding agents in `skills/`. `update-readme` fills in the extension's `README.md` from its code. `create-drupalorg-project-page` copies the README into the body of the extension's Drupal.org project page. `update-consumer-eddy` merges a new Eddy release into the project. Each skill's `evals/` and `.claude-plugin/` stay out of the package. The project's `AGENTS.md` points agents at each `vendor/drevops/eddy-tooling/skills/<name>/SKILL.md`, so a skill matches the installed release.

## Verbose output

By default the commands print only their own `[TASK]`/`[ OK ]` progress and suppress the output of the tools they run (Composer, npm, Drush). When a tool fails, its captured output is shown so the failure is diagnosable. The output of the project's own commands - `npm run build` and the custom scripts below - is always shown. Set `DEBUG=1` to stream the full output of every tool live, for example `DEBUG=1 make build` or `DEBUG=1 ahoy build`.

The processes that keep running after a command returns - the PHP webserver, chromedriver and the Cloudflare tunnel - write their output to `php.log`, `chromedriver.log` and `cloudflared.log` in the project's `.logs/` directory.

## Public tunnel

`eddy-start`, `eddy-provision` and `eddy-stop` can expose the development server through a [Cloudflare quick tunnel](https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/do-more-with-tunnels/trycloudflare/), a public `*.trycloudflare.com` HTTPS URL that needs no Cloudflare account, DNS or configuration. Set `CLOUDFLARE_TUNNEL=1` in the environment or in `.env`, and put the [`cloudflared`](https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/downloads/) binary on `PATH`:

- `eddy-start` starts a tunnel when a site is installed, or reuses one whose URL still answers. Without an installed site, Drupal serves its web installer to anyone, so `eddy-start` leaves the tunnel to `eddy-provision`.
- `eddy-provision` closes a running tunnel before it installs the site. Then it adds the reverse-proxy and trusted-host settings Drupal needs behind the tunnel to `settings.php`, and starts a tunnel while the project's webserver runs.
- Both write the URL to `.env` as `TUNNEL_URL`, and skip the tunnel with a note without `cloudflared`.
- `eddy-stop` stops the tunnel and removes its URL from `.env`, even once `CLOUDFLARE_TUNNEL` is unset.

`eddy-start`, `eddy-provision` and `eddy-info` report `TUNNEL_URL` as the site URL whichever tool wrote it, so a [custom script](#custom-scripts) can wire in another tunnel the same way.

> [!WARNING]
> Anyone with the URL can reach the site while the tunnel is up. Use disposable test data only, and stop the tunnel when you're done.

## Custom scripts

`eddy-assemble`, `eddy-provision`, `eddy-start` and `eddy-stop` each look for `scripts/<prefix>-*.sh` in the project root and run any matches: `assemble-*.sh` and `provision-*.sh` at the end of their phase, `start-*.sh` once the webserver is serving, and `stop-*.sh` before the webserver stops, both in `eddy-stop` and when `eddy-assemble` stops a running webserver. Scripts run in lexicographic order from the project root, inherit the parent environment, and a non-zero exit aborts the parent.

Custom scripts are the way to add project-specific steps. Reach for the next section only when you need to change what a command itself does.

## Patching the package

The package is installed into `vendor/`, so an edit made there is lost on the next install. To change a command, declare a patch for the package in a `composer.dev.json` in the project root:

```json
"extra": {
    "patches": {
        "drevops/eddy-tooling": {
            "Describe the change": "patches/eddy-tooling-change.patch"
        }
    }
}
```

The installer applies the patches with [`cweagans/composer-patches`](https://github.com/cweagans/composer-patches) and installs the package again whenever the list changes or a local patch file is edited. Local patch paths are relative to the project root. The patches, like the package, stay out of the site build.

Give each remote patch, a URL of any scheme other than `file://`, a `sha256` key with the SHA-256 checksum of the patch file, in the expanded definition format of composer-patches. The installer stops when a remote patch has no `sha256` key, and Composer stops when the download doesn't match it. The key pins the patch to the content you reviewed, because the author of a pull request can change its `.diff` after you declare it.

## Testing

The commands are tested in [`drevops/eddy`](https://github.com/drevops/eddy): unit tests in [`.eddy/tooling/tests`](https://github.com/drevops/eddy/tree/main/.eddy/tooling/tests) cover every command with its external calls mocked, and functional tests in [`.eddy/tests`](https://github.com/drevops/eddy/tree/main/.eddy/tests) build, run and lint a real extension through the same commands. The package that Composer installs leaves the tests out.

## License

[GPL-2.0-or-later](LICENSE)
