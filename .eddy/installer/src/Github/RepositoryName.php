<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Github;

use DrevOps\Eddy\Installer\Utils\Filesystem;
use DrevOps\Eddy\Installer\Utils\Git;

/**
 * The 'owner/name' of a GitHub repository.
 */
class RepositoryName {

  /**
   * Parse the GitHub repository of the project.
   *
   * @param string $value
   *   The repository as 'owner/name', such as 'drevops/eddy', or an empty
   *   string.
   *
   * @return string|null
   *   The repository, or NULL when the value is empty.
   *
   * @throws \Exception
   *   When the value is not an 'owner/name' pair.
   */
  public static function parse(string $value): ?string {
    $value = trim($value);

    if ($value === '') {
      return NULL;
    }

    $is_relative = in_array(basename($value), ['.', '..'], TRUE);

    if ($is_relative || preg_match('#^[A-Za-z0-9][A-Za-z0-9-]*/[A-Za-z0-9._-]+$#', $value) !== 1) {
      throw new \Exception(sprintf('Invalid GitHub repository: "%s". Use the owner/name form, such as drevops/eddy.', $value));
    }

    return $value;
  }

  /**
   * Check a GitHub repository answer.
   *
   * @param string $value
   *   The repository, as 'owner/name'.
   *
   * @return string|null
   *   The reason the value is not valid, or NULL when it is.
   */
  public static function error(string $value): ?string {
    if (trim($value) === '') {
      return 'GitHub repository is required.';
    }

    try {
      self::parse($value);
    }
    catch (\Exception $exception) {
      return $exception->getMessage();
    }

    return NULL;
  }

  /**
   * Read the GitHub repository from a git remote URL.
   *
   * @param string $url
   *   The URL, such as 'git@github.com:drevops/eddy.git' or
   *   'https://github.com/drevops/eddy'.
   *
   * @return string|null
   *   The repository as 'owner/name', or NULL when the URL does not point to a
   *   repository on GitHub.
   */
  public static function fromUrl(string $url): ?string {
    if (preg_match('#^(?:[a-z][a-z0-9+.-]*://)?(?:[^@/]+@)?github\.com[:/]([A-Za-z0-9][A-Za-z0-9-]*)/([A-Za-z0-9._-]+?)(?:\.git)?/?$#', trim($url), $matches) !== 1) {
      return NULL;
    }

    return $matches[1] . '/' . $matches[2];
  }

  /**
   * Read the GitHub repository from the 'origin' remote.
   *
   * Only a repository whose root is the current directory counts: a copy of
   * the template inside another repository is not that repository's project.
   *
   * @return string|null
   *   The repository as 'owner/name', or NULL when the current directory is not
   *   the root of a git repository with an 'origin' remote on GitHub.
   */
  public static function fromOrigin(): ?string {
    if (!Git::rootIsCwd()) {
      return NULL;
    }

    $output = [];
    $exit_code = 0;
    exec('git remote get-url origin 2>' . Filesystem::nullDevice(), $output, $exit_code);

    return $exit_code === 0 ? self::fromUrl($output[0] ?? '') : NULL;
  }

  /**
   * Check whether a git remote URL names a GitHub repository.
   *
   * @param string $url
   *   The remote URL.
   * @param string $repository
   *   The repository, as 'owner/name'.
   *
   * @return bool
   *   Whether the URL points to the repository on GitHub or on the server in
   *   'INSTALL_GITHUB_URL'.
   */
  public static function isNamedBy(string $url, string $repository): bool {
    $named = self::fromUrl($url) ?? (string) preg_replace('/\.git$/', '', rtrim($url, '/'));

    return strcasecmp($named, $repository) === 0 || strcasecmp($named, Client::gitUrl() . '/' . $repository) === 0;
  }

}
