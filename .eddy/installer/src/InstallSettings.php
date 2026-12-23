<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer;

use DrevOps\Eddy\Installer\Github\RepositoryName;
use DrevOps\Eddy\Installer\Options\ReleaseAge;
use DrevOps\Eddy\Installer\Options\Tools;

/**
 * The settings that the steps of an installation take.
 */
final readonly class InstallSettings {

  /**
   * Constructs the settings.
   *
   * @param string $name
   *   The human-readable extension name.
   * @param string $machineName
   *   The machine name of the extension.
   * @param string $type
   *   The extension type (module or theme).
   * @param array<int|string> $drupalVersions
   *   The selected Drupal major versions to target (e.g. '11', '12').
   * @param array<string> $commandWrapper
   *   The selected command wrappers ('ahoy', 'makefile', or both).
   * @param array<string> $toolsRemove
   *   The machine names of the development tools to remove.
   * @param bool $removeExamples
   *   Whether to remove the example lifecycle scripts.
   * @param bool $removeSelf
   *   Whether to remove the installer.
   * @param array<int, string> $branches
   *   The branches the shipped workflows run on, or an empty array to read them
   *   from the committed workflow.
   * @param string|null $repository
   *   The GitHub repository the README badges name, as 'owner/name', or NULL to
   *   read it from the 'origin' remote.
   * @param bool $removeDevcontainer
   *   Whether to remove the dev container.
   * @param bool $renovateAutomerge
   *   Whether Renovate merges its updates automatically.
   * @param bool $removeAgents
   *   Whether to remove the agent files.
   * @param string|null $defaultBranch
   *   The versioned branch that the default branch is renamed to, or NULL when
   *   it keeps its name.
   * @param string $renovateMinimumReleaseAge
   *   How old a release is before Renovate offers it, such as '12 hours'.
   * @param string|null $securityEmail
   *   The email address that the security policy names, or NULL for none.
   */
  public function __construct(
    public string $name,
    public string $machineName,
    public string $type,
    public array $drupalVersions,
    public array $commandWrapper,
    public array $toolsRemove,
    public bool $removeExamples,
    public bool $removeSelf,
    public array $branches = [],
    public ?string $repository = NULL,
    public bool $removeDevcontainer = TRUE,
    public bool $renovateAutomerge = TRUE,
    public bool $removeAgents = FALSE,
    public ?string $defaultBranch = NULL,
    public string $renovateMinimumReleaseAge = ReleaseAge::DEFAULT,
    public ?string $securityEmail = NULL,
  ) {}

  /**
   * Build the settings from the answers to the prompts.
   *
   * @param array $answers
   *   The answers, keyed by prompt.
   * @param array<int, string> $branches
   *   The branches the shipped workflows run on, or an empty array to read them
   *   from the committed workflow.
   * @param string|null $repository
   *   The GitHub repository the README badges name, as 'owner/name', or NULL to
   *   read it from the 'origin' remote.
   *
   * @return self
   *   The settings.
   */
  public static function fromAnswers(array $answers, array $branches, ?string $repository): self {
    return new self(
      name: (string) $answers['name'],
      machineName: (string) $answers['machine_name'],
      type: (string) $answers['type'],
      drupalVersions: array_map(strval(...), (array) $answers['drupal_version']),
      commandWrapper: array_map(strval(...), (array) $answers['command_wrapper']),
      toolsRemove: array_values(array_diff(array_keys(Tools::options()), (array) $answers['tools'])),
      // The prompt asks whether to keep the example scripts.
      removeExamples: !$answers['examples'],
      removeSelf: (bool) $answers['remove_self'],
      branches: $branches,
      // A configured GitHub repository is the one the badges name.
      repository: RepositoryName::parse((string) ($answers['github_repository'] ?? '')) ?? $repository,
      // The prompt asks whether to add the dev container.
      removeDevcontainer: !$answers['devcontainer'],
      // A project without Renovate skips the prompt, which answers NULL.
      renovateAutomerge: ($answers['renovate_automerge'] ?? TRUE) !== FALSE,
      // The prompt asks whether to keep the agent files.
      removeAgents: !$answers['agents'],
      // A versioned default branch skips the prompt, which answers NULL.
      defaultBranch: isset($answers['default_branch']) ? (string) $answers['default_branch'] : NULL,
      // A project without Renovate skips the prompt, which answers NULL.
      renovateMinimumReleaseAge: (string) ($answers['renovate_minimum_release_age'] ?? ReleaseAge::DEFAULT),
      securityEmail: (string) ($answers['security_email'] ?? '') ?: NULL,
    );
  }

}
