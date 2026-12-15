# Contributing

Thank you for your interest in improving Eddy. To report a bug or suggest a change, open an issue in the [issue queue](https://github.com/drevops/eddy/issues). Send changes as pull requests against `main`.

➡️ [Contributing](https://eddy.drevops.com/contributing) in the Eddy documentation covers how the repository is laid out and how to build and test the demo extension, with these pages:

- [Scaffold tests](https://eddy.drevops.com/contributing/scaffold-tests) - the self-tests, their groups and the snapshot fixtures.
- [Tooling releases](https://eddy.drevops.com/contributing/tooling-releases) - publishing and releasing the `drevops/eddy-tooling` package.
- [Documentation](https://eddy.drevops.com/contributing/documentation) - working on the docs and publishing them.

The [development site](https://main--drevops-eddy-docs.netlify.app) serves the docs from `main`, so it shows changes ahead of the next release. [The development site and previews](https://eddy.drevops.com/contributing/documentation#the-development-site-and-previews) covers how the site and the pull request previews get deployed.

Their source lives in [`.eddy/docs/content/contributing/`](.eddy/docs/content/contributing), and [`.eddy/CLAUDE.md`](.eddy/CLAUDE.md) is the full maintenance reference. To cut a release, follow [`RELEASING.md`](RELEASING.md).

`php .eddy/installer/install.php` replaces this file with the generated project's own `CONTRIBUTING.md`, which it renders from `CONTRIBUTING.dist.md`. Keep notes about the scaffold in the docs, and notes for generated projects in `CONTRIBUTING.dist.md`.
