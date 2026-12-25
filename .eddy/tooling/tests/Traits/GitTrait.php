<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tooling\Tests\Traits;

use AlexSkrypnyk\File\File;
use Symfony\Component\Process\Process;

/**
 * Runs git in purpose-built test repositories.
 */
trait GitTrait {

  /**
   * Run a git command in a repository.
   *
   * @param string $repository
   *   Directory of the repository to run in.
   * @param array<int, string> $arguments
   *   Arguments for the command.
   *
   * @return string
   *   The trimmed standard output.
   */
  protected static function gitRun(string $repository, array $arguments): string {
    $process = new Process(array_merge(['git'], $arguments), $repository, self::gitEnvironment());
    $process->run();

    if (!$process->isSuccessful()) {
      self::fail(sprintf("git %s failed:\n%s", implode(' ', $arguments), $process->getErrorOutput()));
    }

    return trim($process->getOutput());
  }

  /**
   * Initialise a repository with the identity the tests commit as.
   *
   * @param string $repository
   *   Directory of the repository.
   * @param array<int, string> $options
   *   Options for 'git init', such as '--initial-branch=main'.
   */
  protected static function gitInit(string $repository, array $options = []): void {
    self::gitRun($repository, ['init', ...$options]);
    // Starting a process is slow on Windows, so the identity is written
    // without 'git config'.
    File::append($repository . '/.git/config', "[user]\n\tname = Test User\n\temail = test@example.com\n");
  }

  /**
   * Push every branch of a repository to a new bare repository as 'origin'.
   *
   * The repository then holds the remote-tracking refs and the 'origin/HEAD'
   * that a clone of 'origin' holds.
   *
   * @param string $repository
   *   Directory of the repository.
   * @param string $origin
   *   Directory of the bare repository to create.
   * @param string $default_branch
   *   The branch that 'origin/HEAD' points at.
   */
  protected static function gitCreateOrigin(string $repository, string $origin, string $default_branch = 'main'): void {
    File::mkdir($origin, 0755);

    self::gitRun($origin, ['init', '--quiet', '--bare', '--initial-branch=' . $default_branch]);
    self::gitRun($repository, ['remote', 'add', 'origin', $origin]);
    self::gitRun($repository, ['push', '--quiet', 'origin', 'refs/heads/*:refs/heads/*']);
    self::gitRun($repository, ['fetch', '--quiet', 'origin']);
    self::gitRun($repository, ['remote', 'set-head', 'origin', '--auto']);
  }

  /**
   * Environment that detaches git from the configuration of the host.
   *
   * @return array<string, string>
   *   Environment variables.
   */
  protected static function gitEnvironment(): array {
    return [
      'GIT_CONFIG_GLOBAL' => '/dev/null',
      'GIT_CONFIG_SYSTEM' => '/dev/null',
    ];
  }

}
