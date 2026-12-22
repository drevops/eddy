<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Update;

/**
 * The answers to the installation prompts that an existing project holds.
 */
final readonly class InstalledAnswers {

  /**
   * Constructs the answers.
   *
   * @param string|null $name
   *   The human-readable extension name, or NULL when the project names none.
   * @param string $machineName
   *   The machine name of the extension.
   * @param string|null $type
   *   The extension type, or NULL when the installer doesn't support it.
   * @param list<string> $drupalVersions
   *   The Drupal majors that CI tests, supported by the installer or not.
   * @param list<string> $commandWrapper
   *   The command wrappers.
   * @param list<string> $tools
   *   The machine names of the development tools.
   * @param bool|null $renovateAutomerge
   *   Whether Renovate merges its updates automatically, or NULL when the
   *   project doesn't say.
   * @param bool $examples
   *   Whether the project has the example lifecycle scripts.
   * @param bool $devcontainer
   *   Whether the project has the dev container.
   * @param bool $agents
   *   Whether the project has the agent files.
   */
  public function __construct(
    public ?string $name,
    public string $machineName,
    public ?string $type,
    public array $drupalVersions,
    public array $commandWrapper,
    public array $tools,
    public ?bool $renovateAutomerge,
    public bool $examples,
    public bool $devcontainer,
    public bool $agents,
  ) {}

}
