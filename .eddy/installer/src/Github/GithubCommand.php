<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Github;

use AlexSkrypnyk\Prompty\Prompty;
use DrevOps\Eddy\Installer\Utils\Strings;

/**
 * The 'github' command of the installer.
 */
class GithubCommand {

  /**
   * Configure the GitHub repository of an existing project.
   *
   * It runs the GitHub questions of the installer on their own and leaves the
   * project files untouched. With '--dry-run', it changes nothing on GitHub and
   * prints the plan lines of 'GithubSetup::plan()' on stdout, so the questions
   * and the progress go to the progress output.
   *
   * @param array<string> $arguments
   *   The arguments after 'github'.
   * @param resource|\Closure|null $progress
   *   Where a dry run draws the questions and the progress. Defaults to STDERR.
   *
   * @return int
   *   The exit code: 0, 1 on a failure, and 2 for a dry run whose plan holds a
   *   difference.
   */
  public function run(array $arguments = [], mixed $progress = NULL): int {
    // An installer without the option would apply what it was asked to preview,
    // so an unknown argument stops the command.
    $unknown = array_values(array_diff($arguments, ['--dry-run']));

    if ($unknown !== []) {
      throw new \Exception(sprintf('The github command takes only --dry-run, not %s.', Strings::joinList($unknown)));
    }

    $dry_run = in_array('--dry-run', $arguments, TRUE);

    if (Client::token() === '') {
      throw new \Exception(sprintf('Set %s to a GitHub token to configure the GitHub repository. See https://eddy.drevops.com/installation#configure-the-github-repository.', Client::TOKEN_VARIABLE));
    }

    $github = new GithubSetup(new Client());
    // An existing project publishes nothing unless creation is asked for.
    $flow = (new GithubPrompts($github))->addTo(Prompty::flow(), static fn(): string => RepositoryName::fromOrigin() ?? $github->defaultRepository(basename((string) getcwd())), FALSE, NULL, $dry_run);
    $default_branch = new DefaultBranchPrompt($github, isOptional: TRUE);
    $default_branch->addTo($flow);
    $lines = [];

    if ($dry_run) {
      $flow->task(
        'github_plan',
        'Reading the GitHub repository',
        static function (array $answers) use ($github, $default_branch, &$lines): bool {
          $lines = $github->plan(GithubPrompts::settings($answers, $default_branch->rename($answers)));

          return TRUE;
        },
        success: static function () use (&$lines): string {
          return Plan::holdsChanges($lines) ? 'The plan holds differences' : 'The repository matches the project';
        },
      )->unnumbered();
    }
    else {
      $flow->task('github_configure', 'Configuring the GitHub repository', static fn(array $answers): array => $github->configure(GithubPrompts::settings($answers, $default_branch->rename($answers))), success: 'Configured the GitHub repository')->unnumbered();
    }

    // A dry run renames nothing, and its plan names the rename.
    $flow->note($default_branch->manualSteps(...), 'warning')->when(static fn(array $answers): bool => $default_branch->isPending($answers) && (!$dry_run || !$default_branch->rename($answers) instanceof BranchRename));

    try {
      $results = $flow->run(
        intro: $dry_run ? 'Eddy - GitHub repository dry run' : 'Eddy - GitHub repository setup',
        outro: $dry_run ? 'Dry run complete. Nothing changed on GitHub.' : 'GitHub repository settings complete.',
        cancelled: 'Cancelled.',
        failed: 'Failed.',
        numbering: TRUE,
        env_prefix: 'INSTALL_',
        output: $dry_run ? ($progress ?? STDERR) : NULL,
        interactive: 'auto',
      );
    }
    catch (\Exception $exception) {
      if (!Prompty::isDrawn($exception)) {
        throw $exception;
      }

      return 1;
    }

    if ($results === NULL) {
      return 1;
    }

    if (!$dry_run) {
      return 0;
    }

    print implode('', array_map(static fn(string $line): string => $line . "\n", $lines));

    return Plan::holdsChanges($lines) ? 2 : 0;
  }

}
