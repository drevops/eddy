<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer;

use AlexSkrypnyk\Prompty\Prompty;
use AlexSkrypnyk\Prompty\PromptyFlow;
use DrevOps\Eddy\Installer\Github\BranchRename;
use DrevOps\Eddy\Installer\Github\Client;
use DrevOps\Eddy\Installer\Github\DefaultBranchPrompt;
use DrevOps\Eddy\Installer\Github\GithubCommand;
use DrevOps\Eddy\Installer\Github\GithubPrompts;
use DrevOps\Eddy\Installer\Github\GithubSetup;
use DrevOps\Eddy\Installer\Github\RepositoryName;
use DrevOps\Eddy\Installer\Options\CommandWrappers;
use DrevOps\Eddy\Installer\Options\DrupalVersions;
use DrevOps\Eddy\Installer\Options\ExtensionTypes;
use DrevOps\Eddy\Installer\Options\MachineName;
use DrevOps\Eddy\Installer\Options\ReleaseAge;
use DrevOps\Eddy\Installer\Options\SecurityEmail;
use DrevOps\Eddy\Installer\Options\Tools;
use DrevOps\Eddy\Installer\Template\Downloader;
use DrevOps\Eddy\Installer\Template\Release;
use DrevOps\Eddy\Installer\Update\Discovery;
use DrevOps\Eddy\Installer\Update\InstalledAnswers;
use DrevOps\Eddy\Installer\Update\Updater;
use DrevOps\Eddy\Installer\Utils\Strings;
use DrevOps\Eddy\Installer\Workflow\BranchFilter;
use DrevOps\Eddy\Installer\Workflow\WorkflowBranches;

/**
 * The installer application.
 */
class Installer {

  /**
   * Run the installer, or the command that its arguments name.
   *
   * @param array<string> $argv
   *   Array of arguments.
   *
   * @return int
   *   The exit code.
   */
  public function run(array $argv): int {
    if (array_intersect(['help', '--help', '-h', '-?'], $argv)) {
      self::printHelp($argv[0] ?? 'install.php');

      return 0;
    }

    if (in_array('--version', $argv, TRUE)) {
      self::printVersion();

      return 0;
    }

    if (($argv[1] ?? '') === 'github') {
      return (new GithubCommand())->run(array_slice($argv, 2));
    }

    $downloader = new Downloader((string) getcwd(), self::file());
    $entries = $downloader->entries();

    if ($entries === []) {
      return $downloader->install(fn(): int => $this->install(TRUE));
    }

    if (Discovery::isProject()) {
      $updater = new Updater((string) getcwd(), self::file());

      return $updater->run(fn(): int => $this->install(updater: $updater));
    }

    // The prompts rewrite the template in place, so a directory without it gets
    // nothing but the placeholder logo.
    if (!is_file('your_extension.info.yml')) {
      // A large directory, such as a home directory, would flood the message.
      $listed = array_slice($entries, 0, 5);

      if (count($entries) > 5) {
        $listed[] = sprintf('%d more', count($entries) - 5);
      }

      throw new \Exception(sprintf('The current directory holds no copy of the template and is not empty: %s. Run the installer from the root of a copy of the template, from the root of an Eddy project to update it, or in an empty directory to download the template there.', Strings::joinList($listed)));
    }

    return $this->install();
  }

  /**
   * Ask the questions and install the template in the current directory.
   *
   * With an updater, the prompts default to the answers that the project
   * holds, and the template is installed in the updater's scratch directory
   * before it's written over the project.
   *
   * @param bool $downloaded
   *   Whether the installer downloaded the template, and so has drawn the
   *   intro.
   * @param \DrevOps\Eddy\Installer\Update\Updater|null $updater
   *   The update of an existing project, or NULL for a new project.
   *
   * @return int
   *   The exit code.
   */
  public function install(bool $downloaded = FALSE, ?Updater $updater = NULL): int {
    self::loadClasses();

    $branches = BranchFilter::parseList((string) getenv('INSTALL_BRANCHES'));
    $repository = RepositoryName::parse((string) getenv('INSTALL_GITHUB_REPOSITORY'));
    $is_update = $updater instanceof Updater;
    $installed = $updater?->installed();

    if ($is_update) {
      // The scratch directory is not the root of the repository, so git can't
      // name the branches and the repository there.
      $branches = WorkflowBranches::resolve($branches);
      $repository ??= RepositoryName::fromOrigin();
    }

    $github = new GithubSetup(new Client());
    $default_branch = new DefaultBranchPrompt($github, $branches);

    $flow = Prompty::flow();

    if ($installed instanceof InstalledAnswers) {
      $unsupported = self::unsupportedVersions($installed->drupalVersions);

      if ($unsupported !== []) {
        $flow->note(sprintf('This release does not support %s, which the project targets. The update removes its CI jobs, badges and files.', Strings::joinList($unsupported)), 'warning');
      }
    }

    $flow
      ->text('name', 'Extension name', default: $installed->name ?? 'My Extension', description: 'The human-readable name that Drupal shows in its admin pages and the README uses as its title.')
      ->text(
        'machine_name',
        'Machine name',
        default: $installed->machineName ?? static fn(array $answers): string => Strings::convert((string) $answers['name'], 'file_name'),
        description: 'Files, classes and services are renamed after it. It starts with a lowercase letter and holds only lowercase letters, digits and underscores.',
        validate: MachineName::error(...),
      )
      ->select('type', 'Extension type', options: ExtensionTypes::options(), default: $installed->type ?? 'module', description: 'The installer keeps only the files that this type uses.', hints: ExtensionTypes::hints())
      ->multiselect(
        'drupal_version',
        'Target Drupal versions',
        options: DrupalVersions::options(),
        default: self::supportedVersions($installed->drupalVersions ?? []) ?: DrupalVersions::defaults(),
        description: 'CI runs against every selected major. Check any other major you also support.',
        required: 'Select at least 1 Drupal version.',
      )
      ->multiselect(
        'command_wrapper',
        'Command wrapper',
        options: CommandWrappers::options(),
        default: $installed->commandWrapper ?? [],
        description: "Short commands that your project's contributors run to build, lint and test it. Select 1, both to let each contributor use the one they have, or neither to run the tooling commands directly.",
        hints: CommandWrappers::hints(),
      )
      ->multiselect(
        'tools',
        'Tools',
        options: Tools::options(),
        default: $installed->tools ?? static fn(array $answers): array => Tools::defaults((string) $answers['type']),
        description: static fn(array $answers): string => $is_update ? 'The tools that your project has are selected. Check or uncheck any to change your project.' : ($answers['type'] === 'theme' ? 'All tools are included by default. Uncheck any to remove from your project.' : 'All tools but SDC Devel are included by default. Check or uncheck any to change your project.'),
        hints: Tools::hints(),
      )
      ->confirm(
        'renovate_automerge',
        'Automerge Renovate updates',
        default: $installed->renovateAutomerge ?? TRUE,
        description: 'GitHub merges each Renovate pull request after it meets the branch protection rules, such as required checks. On a branch with no required checks, it can merge as soon as the pull request opens.',
      )
      ->when(static fn(array $answers): bool => in_array('renovate', (array) $answers['tools'], TRUE))
      ->text(
        'renovate_minimum_release_age',
        'Minimum release age',
        default: $installed->renovateMinimumReleaseAge ?? ReleaseAge::DEFAULT,
        description: 'Renovate offers a new version only after it has been public for this long, such as 12 hours or 3 days, so a compromised release has time to be found and pulled first.',
        validate: ReleaseAge::error(...),
      )
      ->when(static fn(array $answers): bool => in_array('renovate', (array) $answers['tools'], TRUE))
      ->confirm(
        'examples',
        'Keep example lifecycle scripts',
        default: $installed->examples ?? FALSE,
        description: 'Sample hooks that only print a marker line when each build phase runs. Keep them as a starting point for your own scripts.',
      )
      ->confirm(
        'devcontainer',
        'Add a dev container',
        default: $installed->devcontainer ?? FALSE,
        description: 'A .devcontainer/devcontainer.json for Codespaces, DevPod and VS Code. It starts an image with PHP, Composer, Node.js and Chromium, so the build needs nothing installed on your machine.',
      )
      ->confirm(
        'agents',
        'Keep AI agent files',
        default: $installed->agents ?? TRUE,
        description: 'AGENTS.md, CLAUDE.md and .claude/settings.json tell AI coding agents, such as Claude Code, how to build, check and update the project.',
      )
      ->text(
        'security_email',
        'Security contact email',
        default: $installed->securityEmail ?? '',
        description: 'SECURITY.md names it as another private way to report a vulnerability. Leave it empty to name none.',
        validate: SecurityEmail::error(...),
      )
      ->confirm(
        'github',
        'Configure the GitHub repository',
        default: FALSE,
        description: sprintf('Apply the repository settings, labels, security settings, release environment and rulesets on GitHub with the token in %s. It can create the repository and push the project.', Client::TOKEN_VARIABLE),
      )
      // The setup can commit and push, and an update commits nothing.
      ->when(static fn(): bool => !$is_update && Client::token() !== '')
      ->children();

    (new GithubPrompts($github))->addTo($flow, static fn(array $answers): string => $repository ?? RepositoryName::fromOrigin() ?? $github->defaultRepository((string) $answers['machine_name']), TRUE, static fn(array $answers): bool => $answers['github'] === TRUE)
      ->end();

    // An update never renames a branch.
    if (!$is_update) {
      $default_branch->addTo($flow);
    }

    $flow
      ->confirm('remove_self', 'Remove this script', description: 'Deletes install.php when the installation finishes. Your project has no use for it afterwards.')
      ->confirm('proceed', $is_update ? 'Proceed with the update' : 'Proceed with installation', cancel_on_no: TRUE);

    if ($is_update) {
      $this->addUpdateDownload($flow, $updater);
    }

    // The installer stays until an update has written over the project.
    $settings = static fn(array $answers): InstallSettings => InstallSettings::fromAnswers($is_update ? ['remove_self' => FALSE] + $answers : $answers, $branches, $repository);

    foreach (Installation::steps() as $key => $step) {
      $flow->task($key, $step->label(), static fn(array $answers): string => $updater?->render($step, $settings($answers)) ?? $step->run($settings($answers)), success: static fn(string $message): string => $message)->unnumbered();
    }

    if ($is_update) {
      $flow->task('update_apply', 'Updating the project', static fn(array $answers): string => $updater->apply($settings($answers)), success: static fn(string $message): string => $message)->unnumbered();
      $flow->task('update_finish', 'Finishing the update', static fn(array $answers): string => $updater->finish((bool) $answers['remove_self']), success: static fn(string $message): string => $message)->unnumbered();
    }

    // The GitHub step renames the branch itself. A branch that 'origin' holds
    // needs a rename there first, so the note lists the steps.
    $flow->task('install_default_branch', 'Renaming the default branch', static fn(array $answers): string => self::renameBranch($default_branch->rename($answers)), success: static fn(string $message): string => $message)
      ->when(static fn(array $answers): bool => ($answers['github'] ?? NULL) !== TRUE && $default_branch->rename($answers)?->mayBeOnOrigin() === FALSE)
      ->unnumbered();

    // The GitHub step changes only the repository on GitHub, so it runs once
    // the project files are final, and the initial commit holds them. A failure
    // leaves the project in place: an installer in an empty directory removes
    // the project of a failed install.
    $flow->task('install_github', 'Configuring the GitHub repository', static fn(array $answers): array => $github->installStep(GithubPrompts::settings($answers, $default_branch->rename($answers))), success: static fn(array $lines): string => GithubSetup::isFailed($lines) ? 'GitHub repository setup finished with errors' : 'Configured the GitHub repository')
      ->when(static fn(array $answers): bool => ($answers['github'] ?? NULL) === TRUE)
      ->unnumbered();

    try {
      $results = $flow
        ->note($default_branch->manualSteps(...), 'warning')
        ->when(static fn(array $answers): bool => !$is_update && $default_branch->isPending($answers))
        ->note(static fn(): string => self::replacedChanges($updater?->replaced() ?? []), 'warning')
        ->when(static fn(): bool => ($updater?->replaced() ?? []) !== [])
        ->note(static fn(array $answers): string => self::nextSteps((array) $answers['command_wrapper'], $github->isCommitted(), self::firstBranch($branches), $is_update))
        ->run(
          intro: $downloaded ? NULL : ($is_update ? 'Eddy - Drupal extension scaffold update' : 'Eddy - Drupal extension scaffold'),
          outro: static fn(array $answers): string => sprintf($is_update ? '%s (%s) is updated.' : '%s (%s) is ready.', $answers['name'], $answers['machine_name']),
          cancelled: 'Cancelled.',
          failed: 'Failed.',
          numbering: TRUE,
          env_prefix: 'INSTALL_',
          // Without a terminal, a prompt that no variable answers takes its
          // default.
          interactive: 'auto',
        );
    }
    catch (\Exception $exception) {
      if (!Prompty::isDrawn($exception)) {
        throw $exception;
      }

      return 1;
    }

    return $results === NULL ? 1 : 0;
  }

  /**
   * Add the download of the template for an update to a flow.
   *
   * @param \AlexSkrypnyk\Prompty\PromptyFlow $flow
   *   The flow.
   * @param \DrevOps\Eddy\Installer\Update\Updater $updater
   *   The update.
   */
  protected function addUpdateDownload(PromptyFlow $flow, Updater $updater): void {
    $version = Release::version(Release::TEMPLATE_VERSION);
    [$archive, $sha256] = Release::archive($version, Release::TEMPLATE_ARCHIVE_URL, Release::TEMPLATE_ARCHIVE_SHA256);

    if ($sha256 === NULL) {
      $flow->note(Downloader::unverifiedMessage($archive), 'warning');
    }

    $download = static function () use ($updater, $archive, $sha256): bool {
      $updater->download($archive, $sha256);

      return TRUE;
    };

    $flow->task('update_download', sprintf('Downloading Eddy %s', $version ?? 'development'), $download, success: 'Downloaded from ' . $archive)->unnumbered();
  }

  /**
   * List the majors of a project that the installer supports.
   *
   * @param list<string> $versions
   *   The Drupal majors of the project.
   *
   * @return list<string>
   *   The majors.
   */
  protected static function supportedVersions(array $versions): array {
    return array_values(array_intersect($versions, array_map(strval(...), array_keys(DrupalVersions::options()))));
  }

  /**
   * List the majors of a project that the installer doesn't support.
   *
   * @param list<string> $versions
   *   The Drupal majors of the project.
   *
   * @return list<string>
   *   The majors, such as 'Drupal 10'.
   *
   * @throws \Exception
   *   When the installer supports none of the majors, and
   *   'INSTALL_DRUPAL_VERSION' names no other.
   */
  protected static function unsupportedVersions(array $versions): array {
    $supported = self::supportedVersions($versions);
    $unsupported = array_map(static fn(string $major): string => 'Drupal ' . $major, array_values(array_diff($versions, $supported)));

    if ($unsupported !== [] && $supported === [] && (string) getenv('INSTALL_DRUPAL_VERSION') === '') {
      throw new \Exception(sprintf('This release does not support %s, the only version that the project targets. Set INSTALL_DRUPAL_VERSION to the majors to target instead.', Strings::joinList($unsupported)));
    }

    return $unsupported;
  }

  /**
   * Load every class of the installer.
   *
   * 'CleanupStep' deletes the running PHAR, and PHP can't read a class from a
   * deleted PHAR, so the classes of the later steps load before it runs.
   */
  protected static function loadClasses(): void {
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__, \FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
      if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
        $name = substr($file->getPathname(), strlen(__DIR__) + 1, -strlen('.php'));
        class_exists(__NAMESPACE__ . '\\' . str_replace('/', '\\', $name));
      }
    }
  }

  /**
   * Rename the default branch in the clone.
   *
   * An installer in an empty directory removes the project when the install
   * fails, so a failure here is a message.
   *
   * @param \DrevOps\Eddy\Installer\Github\BranchRename|null $rename
   *   The rename.
   *
   * @return string
   *   What changed.
   */
  protected static function renameBranch(?BranchRename $rename): string {
    try {
      return $rename?->local() === TRUE ? sprintf('Renamed %s to %s', $rename->from, $rename->to) : 'Renamed nothing';
    }
    catch (\Exception $exception) {
      return 'Renamed nothing. ' . $exception->getMessage();
    }
  }

  /**
   * Pick the branch that 'git init' creates for a new project.
   *
   * @param array<int, string> $branches
   *   The branches that the workflows are set to run on, or an empty array.
   *
   * @return string|null
   *   The branch, or NULL when the project has a git repository or its
   *   workflows don't run on the branch.
   */
  protected static function firstBranch(array $branches): ?string {
    return !file_exists('.git') && BranchFilter::matches($branches, BranchRename::FIRST_BRANCH) ? BranchRename::FIRST_BRANCH : NULL;
  }

  /**
   * Render the list of the files whose project changes an update replaced.
   *
   * @param list<string> $files
   *   The files.
   *
   * @return string
   *   The list, 1 file per line.
   */
  protected static function replacedChanges(array $files): string {
    return sprintf("Replaced your changes in:\n  - %s\nBring back the lines you still need from git diff.", implode("\n  - ", $files));
  }

  /**
   * Render the next steps for a new or an updated project.
   *
   * @param array<string> $command_wrapper
   *   The selected command wrappers.
   * @param bool $committed
   *   Whether the installer committed the project, as it does for a GitHub
   *   repository it creates.
   * @param string|null $branch
   *   The branch that 'git init' creates, or NULL to leave it to git.
   * @param bool $updated
   *   Whether the installer updated an existing project.
   *
   * @return string
   *   The next steps, 1 per line.
   */
  public static function nextSteps(array $command_wrapper, bool $committed = FALSE, ?string $branch = NULL, bool $updated = FALSE): string {
    $binaries = array_values(array_intersect_key(CommandWrappers::binaries(), array_flip($command_wrapper)));
    $binary = $binaries[0] ?? NULL;

    $lines = ['Next steps:'];

    if ($updated) {
      $lines[] = sprintf('  %d. Review: git status && git diff', count($lines));

      if (is_file('.artifacts/eddy-release-notes.md')) {
        $lines[] = sprintf('  %d. Do the tasks of the release: .artifacts/eddy-release-notes.md', count($lines));
      }
    }
    elseif (!$committed) {
      $lines[] = sprintf('  %d. Commit: git init%s && git add -A && git commit -m "Initial commit."', count($lines), $branch === NULL ? '' : ' --initial-branch=' . $branch);
    }

    if ($binary === NULL) {
      $lines[] = sprintf('  %d. Build and check: follow the commands in CONTRIBUTING.md', count($lines));
    }
    else {
      $lines[] = sprintf('  %d. Build: %s build', count($lines), $binary);
      $lines[] = sprintf('  %1$d. Check: %2$s lint && %2$s test', count($lines), $binary);
    }

    $lines[] = sprintf('  %d. Docs: https://eddy.drevops.com%s', count($lines), $updated ? '/updating' : '');

    return implode("\n", $lines);
  }

  /**
   * Print help.
   *
   * @param string $script
   *   The path of the installer, as it was run.
   */
  public static function printHelp(string $script = 'install.php'): void {
    $out = <<<EOF
Eddy - project installation.
----------------------------

Usage:
  php {$script}
  php {$script} github
  php {$script} github --dry-run

Run it from the root of a copy of the template. In an empty directory, it
downloads its own version of the template first.

In the root of an existing Eddy project, it updates the project to its own
version. It needs a git repository with no uncommitted changes, writes over
every template file, removes the ones that the version no longer ships and
leaves the result uncommitted, so review it with git diff. It lists the files
whose changes of yours it replaced, and keeps the sections of README.md that
hold no placeholder text. The extension's own code stays: src, tests, config,
css, js, composer.json, logo.png and the files named after the machine name. So
the machine name and the type can't change.

The github command configures the GitHub repository of an existing project
and leaves its files untouched. It needs EDDY_GITHUB_TOKEN.

Options:
  --help                This help.
  --version             The Eddy version that the installer installs.
  --dry-run             With the github command: read the selected settings,
                        change nothing and print 1 line per difference on
                        stdout. Exits with 0 when the repository matches and
                        with 2 when the plan holds a difference or a setting
                        the token can't read.

Environment variables (to pre-fill prompts):
  Without a terminal, such as in CI, each prompt without its variable takes
  its default.

  In an existing project, the defaults come from the project instead: the name
  and the type from its .info.yml, the machine name from the name of that file,
  the Drupal majors from the drupal-version values of
  .github/workflows/test.yml, the command wrappers from .ahoy.yml and Makefile,
  the tools from the steps of test.yml, the tool list of CONTRIBUTING.md and
  the files of each tool, the automerge and the minimum release age from
  renovate.json, the security contact email from SECURITY.md, and the example
  scripts, the dev container and the AI agent files from whether they exist. A
  tool that the project shows no sign of stays off.

  INSTALL_NAME            Extension name. Defaults to My Extension.
  INSTALL_MACHINE_NAME    Extension machine name. Defaults to the extension
                          name in lowercase, with underscores for spaces.
  INSTALL_TYPE            Extension type: module or theme. Defaults to module.
  INSTALL_DRUPAL_VERSION  Target Drupal majors: comma-separated (e.g. 12).
                          Drupal 12 is targeted by default; CI runs against
                          every selected major. One or more of: 11, 12.
  INSTALL_COMMAND_WRAPPER Command wrapper: ahoy, makefile, or both
                          (comma-separated). Defaults to neither.
  INSTALL_TOOLS           Tools to keep: comma-separated. All are kept by
                          default, apart from twigstan and sdc_devel for a
                          module; list only the ones to keep to drop the rest.
                          One or more of: phpcs, phpstan, rector, twigcs,
                          twigstan, sdc_devel, composer_normalize, eslint,
                          stylelint, cspell, jest, phpunit,
                          functional_javascript, renovate, audit,
                          release_drafter, assign_author, pr_template.
  INSTALL_RENOVATE_AUTOMERGE
                          Automerge Renovate updates: true or false. Defaults
                          to true. Read only when Renovate is kept.
  INSTALL_RENOVATE_MINIMUM_RELEASE_AGE
                          How long a release is public before Renovate offers
                          it: a number and a unit (e.g. 3 days). Defaults to
                          12 hours. Read only when Renovate is kept.
  INSTALL_EXAMPLES        Keep example lifecycle scripts: true or false. They
                          are removed by default.
  INSTALL_DEVCONTAINER    Add a dev container: true or false. It is left out
                          by default.
  INSTALL_AGENTS          Keep AI agent files (AGENTS.md, CLAUDE.md and
                          .claude/settings.json): true or false. They are kept
                          by default.
  INSTALL_SECURITY_EMAIL  Email address that SECURITY.md names for private
                          vulnerability reports. Defaults to none.
  INSTALL_GITHUB          Configure the GitHub repository: true or false.
                          Defaults to false. Read only when EDDY_GITHUB_TOKEN
                          is set.
  INSTALL_GITHUB_REPOSITORY
                          GitHub repository to configure, as owner/name
                          (e.g. drevops/eddy). The README badges name it too.
                          Defaults to the GitHub origin remote of the clone
                          this directory is the root of, or to the token's
                          login and the machine name. Without the GitHub
                          setup, the badges default to the machine name.
  INSTALL_GITHUB_CREATE   Create the repository when it does not exist or
                          holds no commits, then commit the project and push
                          it: true or false. Defaults to true in an
                          installation and to false in the github command.
  INSTALL_GITHUB_VISIBILITY
                          Visibility of a created repository: public or
                          private. Defaults to public.
  INSTALL_GITHUB_SETTINGS Repository settings to apply: comma-separated. All
                          are applied by default. One or more of: general,
                          labels, security, immutable_releases,
                          release_environment, tag_ruleset,
                          version_branch_ruleset, branch_ruleset.
  INSTALL_GITHUB_LABELS_PRUNE
                          Delete labels not in the list: true or false.
                          Defaults to false.
  INSTALL_DEFAULT_BRANCH  Versioned branch to rename the default branch to: a
                          number followed by .x (e.g. 1.x). Read only when the
                          default branch has another name, such as main, and
                          INSTALL_BRANCHES doesn't list it. Without a
                          terminal and without this variable, nothing is
                          renamed. An update of an existing project ignores
                          it. The github command reads it too.
  INSTALL_REMOVE_SELF     Remove this script: true or false. Defaults to true.
  INSTALL_PROCEED         Proceed with installation: true or false. Defaults
                          to true.

Other environment variables:
  EDDY_GITHUB_TOKEN       GitHub token of the repository setup. Only this
                          variable is read, never GITHUB_TOKEN.
  INSTALL_BRANCHES        Branches the workflows run on: comma-separated names
                          or patterns (e.g. 1.x,2.x or main,[0-9]+.x).
                          Defaults to the push branches of the committed
                          .github/workflows/test.yml, or to [0-9]+.x after
                          the default branch of origin and the current
                          branch that [0-9]+.x doesn't match, unless
                          INSTALL_DEFAULT_BRANCH renames the default branch.
  INSTALL_INSTALLED_VERSION
                          In an existing project, the Eddy release it was
                          installed from or updated to (e.g. 5.6.0), to remove
                          the files that later releases dropped and to list
                          the ones whose changes it replaced. Defaults to
                          the newest commit named "Updated scaffold to X.Y.Z."
                          or to extra.eddy.version in composer.dev.json.
  INSTALL_GITHUB_API_URL  GitHub REST API URL. Defaults to
                          https://api.github.com.
  INSTALL_GITHUB_URL      URL that git pushes a created repository to.
                          Defaults to https://github.com.
  INSTALL_TEMPLATE_ARCHIVE
                          The .tar.gz archive to download in an empty
                          directory or an existing project, as a URL or a
                          path, with the template in
                          1 top-level directory, as GitHub builds it. Defaults
                          to the release archive of the installer's version,
                          or to the GitHub archive of a version without one.
  INSTALL_TEMPLATE_ARCHIVE_SHA256
                          The SHA-256 checksum that the archive in
                          INSTALL_TEMPLATE_ARCHIVE must match. Without it, the
                          installer warns that the archive is not verified.

EOF;
    print $out;
  }

  /**
   * Print the version of the template that the installer installs.
   *
   * A build without a version, such as one from a clone, prints 'development'.
   */
  public static function printVersion(): void {
    print (Release::version(Release::TEMPLATE_VERSION) ?? 'development') . "\n";
  }

  /**
   * Get the path of the running installer.
   *
   * In the built installer, '__FILE__' is a 'phar://' path inside the PHAR, so
   * the PHAR names its own file. Code that runs from 'src/' names the entry
   * script.
   *
   * @return string
   *   The path of the installer.
   */
  public static function file(): string {
    $phar = \Phar::running(FALSE);

    return $phar !== '' ? $phar : implode(DIRECTORY_SEPARATOR, [dirname(__DIR__), 'bin', 'installer.php']);
  }

}
