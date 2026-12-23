<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Github;

use AlexSkrypnyk\Prompty\PromptyFlow;

/**
 * The questions of the GitHub repository setup.
 */
class GithubPrompts {

  /**
   * Constructs the questions.
   *
   * @param \DrevOps\Eddy\Installer\Github\GithubSetup $github
   *   Reads whether the repository of an answer exists.
   */
  public function __construct(
    protected GithubSetup $github,
  ) {}

  /**
   * Add the questions of the GitHub repository setup to a flow.
   *
   * A 'No' to a parent question doesn't skip its children, so each question
   * takes the condition that decides whether the setup runs.
   *
   * @param \AlexSkrypnyk\Prompty\PromptyFlow $flow
   *   The flow, with the scope the questions go into open.
   * @param \Closure $default_repository
   *   Takes the answers and returns the default repository, as 'owner/name'.
   * @param bool $create
   *   The default answer to creating a repository that doesn't exist.
   * @param \Closure|null $enabled
   *   Takes the answers and returns whether to ask the questions, or NULL to
   *   always ask them.
   * @param bool $dry_run
   *   Whether the setup is a dry run, which creates nothing and so asks
   *   nothing about creating the repository.
   *
   * @return \AlexSkrypnyk\Prompty\PromptyFlow
   *   The flow.
   */
  public function addTo(PromptyFlow $flow, \Closure $default_repository, bool $create, ?\Closure $enabled = NULL, bool $dry_run = FALSE): PromptyFlow {
    $enabled ??= static fn(): bool => TRUE;
    $status = fn(array $answers): string => $enabled($answers) ? $this->github->repositoryStatus((string) $answers['github_repository']) : 'ready';

    return $flow
      ->text('github_repository', 'GitHub repository', default: $default_repository, description: 'The repository to configure, as owner/name.', transform: trim(...), validate: RepositoryName::error(...))
      ->when($enabled)
      ->confirm(
        'github_create',
        'Create the repository',
        default: $create,
        description: static fn(array $answers): string => sprintf("%s does not exist on GitHub, holds no commits, or the token can't access it. Yes creates it when it's missing, commits the project and pushes it.", $answers['github_repository']),
      )
      ->when(static fn(array $answers): bool => !$dry_run && $status($answers) !== 'ready')
      ->children()
      ->select('github_visibility', 'Visibility', options: ['public' => 'Public', 'private' => 'Private'], default: 'public', description: 'A private repository skips secret scanning, private vulnerability reporting and the code scanning check, which need a paid plan there.')
      ->when(static fn(array $answers): bool => $status($answers) === 'missing' && $answers['github_create'] === TRUE)
      ->end()
      ->multiselect(
        'github_settings',
        'Repository settings',
        options: self::options(),
        default: array_keys(self::options()),
        description: 'Each setting reads the repository first and changes only what differs.',
        hints: self::hints(),
      )
      ->when($enabled)
      ->confirm(
        'github_labels_prune',
        'Delete labels not in the list',
        default: FALSE,
        description: 'Removes every other label, such as the ones GitHub adds to a new repository.',
      )
      ->when(static fn(array $answers): bool => $enabled($answers) && in_array('labels', (array) $answers['github_settings'], TRUE));
  }

  /**
   * Define the selectable settings of the GitHub repository setup.
   *
   * @return array<string, string>
   *   Map of setting to its label, in the order they are applied.
   */
  public static function options(): array {
    return [
      'general' => 'General settings',
      'labels' => 'Labels',
      'security' => 'Security settings',
      'immutable_releases' => 'Immutable releases',
      'release_environment' => 'Deployment environments',
      'tag_ruleset' => 'Tag ruleset',
      'version_branch_ruleset' => 'Version branch ruleset',
      'branch_ruleset' => 'Default branch ruleset with required checks',
    ];
  }

  /**
   * Describe what each setting of the GitHub repository setup applies.
   *
   * @return array<string, string>
   *   Map of setting to its hint.
   */
  public static function hints(): array {
    return [
      'general' => 'Squash and rebase merges, auto-merge, branch deletion after a merge, and no wiki, projects or discussions.',
      'labels' => '12 labels for pull request triage, such as AUTOMERGE and Needs review.',
      'security' => 'Secret scanning with push protection, Dependabot alerts, private vulnerability reporting and a read-only workflow token.',
      'immutable_releases' => 'Locks the tag and the assets of every published release.',
      'release_environment' => "Creates release, which makes each version tag wait for your approval before it deploys, and canary for branch deployments. Pull requests can't read the deploy secrets in them.",
      'tag_ruleset' => 'Lets only the maintain and admin roles create, move or delete a tag.',
      'version_branch_ruleset' => 'Lets only the maintain and admin roles create a branch whose name ends in .x, such as 2.x, because its pushes can deploy without a review.',
      'branch_ruleset' => 'Blocks deleting and force-pushing the default branch and the major branches, such as 2.x, and requires the CI checks of your workflows.',
    ];
  }

  /**
   * Build the settings of the GitHub repository setup from the answers.
   *
   * @param array $answers
   *   The answers, keyed by prompt.
   * @param \DrevOps\Eddy\Installer\Github\BranchRename|null $branch_rename
   *   The rename of the default branch, or NULL to keep its name.
   *
   * @return array{repository: string, create: bool, visibility: string|null, settings: list<string>, labels_prune: bool, branch_rename?: \DrevOps\Eddy\Installer\Github\BranchRename|null}
   *   The settings that 'GithubSetup::configure()' takes.
   */
  public static function settings(array $answers, ?BranchRename $branch_rename = NULL): array {
    return [
      'repository' => (string) $answers['github_repository'],
      // A repository that exists skips the prompt, which answers NULL.
      'create' => ($answers['github_create'] ?? NULL) === TRUE,
      // Only a repository that is missing asks for its visibility.
      'visibility' => isset($answers['github_visibility']) ? (string) $answers['github_visibility'] : NULL,
      'settings' => array_values(array_map(strval(...), (array) $answers['github_settings'])),
      'labels_prune' => ($answers['github_labels_prune'] ?? NULL) === TRUE,
      'branch_rename' => $branch_rename,
    ];
  }

}
