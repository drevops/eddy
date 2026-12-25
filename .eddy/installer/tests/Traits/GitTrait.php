<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Tests\Traits;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\AfterClass;
use Symfony\Component\Process\Process;

/**
 * Runs git in purpose-built test repositories.
 */
trait GitTrait {

  /**
   * The directories that gitCopyFixture() built, keyed by fixture name.
   *
   * @var array<string, string>
   */
  protected static array $gitFixtures = [];

  /**
   * Copy a directory of repositories that is built once per test class.
   *
   * A repository takes many git processes to build, which are slow to start on
   * Windows. Each test gets a copy of its own, so it can change it. The copy
   * leaves out empty directories, so a repository without a commit is not a
   * valid fixture.
   *
   * @param string $name
   *   The name of the fixture, unique in the test class.
   * @param string $dir
   *   The directory to copy the fixture to.
   * @param callable(string): void $build
   *   Builds the fixture in the empty directory that it receives.
   */
  protected static function gitCopyFixture(string $name, string $dir, callable $build): void {
    if (!isset(self::$gitFixtures[$name])) {
      // The workspace of a test is removed with it, so the fixture is next to
      // it.
      $fixture = self::locationsMkdir(sprintf('%s/git-fixture-%d-%s', dirname(self::$workspace), getmypid(), md5($name)));
      $build($fixture);
      self::$gitFixtures[$name] = $fixture;
    }

    File::copy(self::$gitFixtures[$name], $dir);
  }

  /**
   * Remove the directories that gitCopyFixture() built.
   */
  #[AfterClass]
  public static function gitRemoveFixtures(): void {
    foreach (self::$gitFixtures as $fixture) {
      // Git writes its objects read-only, and Windows removes no such file.
      foreach (File::scandir($fixture) as $file) {
        chmod($file, 0777);
      }

      File::rmdir($fixture);
    }

    self::$gitFixtures = [];
  }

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
