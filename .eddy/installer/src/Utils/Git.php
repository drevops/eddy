<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Utils;

/**
 * Runs git in the current directory.
 */
class Git {

  /**
   * Run git in the current directory.
   *
   * @param array<int, string> $arguments
   *   The git arguments.
   * @param bool $required
   *   Whether a non-zero exit code throws.
   * @param array<string, string> $env
   *   Variables added to the environment.
   *
   * @return array{int, string}
   *   The exit code and the output.
   *
   * @throws \Exception
   *   When the command fails and is required.
   */
  public static function run(array $arguments, bool $required = TRUE, array $env = []): array {
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open(['git', ...$arguments], $descriptors, $pipes, NULL, $env === [] ? NULL : [...getenv(), ...$env]);

    if (!is_resource($process)) {
      // @codeCoverageIgnoreStart
      throw new \Exception('Could not run git.');
      // @codeCoverageIgnoreEnd
    }

    // Both pipes are drained together, so a hook that fills the error pipe
    // can't block git while the output is read.
    stream_set_blocking($pipes[1], FALSE);
    stream_set_blocking($pipes[2], FALSE);
    $output = '';
    $error = '';

    while (!feof($pipes[1]) || !feof($pipes[2])) {
      $output_chunk = (string) fread($pipes[1], 8192);
      $error_chunk = (string) fread($pipes[2], 8192);
      $output .= $output_chunk;
      $error .= $error_chunk;

      if ($output_chunk === '' && $error_chunk === '') {
        usleep(10000);
      }
    }

    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit_code = proc_close($process);

    if ($required && $exit_code !== 0) {
      throw new \Exception(sprintf("'git %s' failed: %s", $arguments[0], trim($error . $output)));
    }

    return [$exit_code, $output];
  }

  /**
   * Read the current branch of the git repository.
   *
   * Only a repository whose root is the current directory counts, as in
   * 'RepositoryName::fromOrigin()'.
   *
   * @return string|null
   *   The branch, or NULL when the current directory is not the root of a git
   *   repository or its 'HEAD' is detached.
   */
  public static function currentBranch(): ?string {
    return self::rootIsCwd() ? self::symbolicRef('HEAD', 'refs/heads/') : NULL;
  }

  /**
   * Read the default branch of the 'origin' remote.
   *
   * A clone records it as 'refs/remotes/origin/HEAD'. Only a repository whose
   * root is the current directory counts, as in 'RepositoryName::fromOrigin()'.
   *
   * @return string|null
   *   The branch, or NULL when the current directory is not the root of a git
   *   repository or the repository records no default branch of 'origin'.
   */
  public static function originDefaultBranch(): ?string {
    return self::rootIsCwd() ? self::symbolicRef('refs/remotes/origin/HEAD', 'refs/remotes/origin/') : NULL;
  }

  /**
   * Read the name of the ref that a symbolic ref points to, under a prefix.
   *
   * The full target is read, because '--short' keeps 'heads/' on a branch that
   * shares its name with a tag.
   *
   * @param string $ref
   *   The symbolic ref, such as 'HEAD'.
   * @param string $prefix
   *   The prefix that the target must start with, such as 'refs/heads/'.
   *
   * @return string|null
   *   The target without the prefix, or NULL when the ref is missing, not
   *   symbolic or points outside the prefix.
   */
  public static function symbolicRef(string $ref, string $prefix): ?string {
    $output = [];
    $exit_code = 0;
    exec('git symbolic-ref --quiet ' . escapeshellarg($ref) . ' 2>' . Filesystem::nullDevice(), $output, $exit_code);
    $target = trim($output[0] ?? '');

    if ($exit_code !== 0 || !str_starts_with($target, $prefix) || strlen($target) === strlen($prefix)) {
      return NULL;
    }

    return substr($target, strlen($prefix));
  }

  /**
   * Check whether the git repository holds a ref that names a commit.
   *
   * @param string $ref
   *   The full name of the ref, such as 'refs/heads/main', or 'HEAD'.
   *
   * @return bool
   *   Whether it does. The 'HEAD' of a repository with no commits doesn't.
   */
  public static function hasRef(string $ref): bool {
    return self::run(['rev-parse', '--verify', '--quiet', $ref], FALSE)[0] === 0;
  }

  /**
   * Check whether the current directory is the root of a git repository.
   *
   * @return bool
   *   Whether it is.
   */
  public static function rootIsCwd(): bool {
    $output = [];
    $exit_code = 0;
    exec('git rev-parse --show-toplevel 2>' . Filesystem::nullDevice(), $output, $exit_code);
    $root = $output[0] ?? '';

    return $exit_code === 0 && $root !== '' && realpath($root) === realpath((string) getcwd());
  }

}
