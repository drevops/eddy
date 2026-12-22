<?php

/**
 * @file
 * The GitHub repository of the project and the git refs of the clone.
 */

declare(strict_types=1);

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
function parse_github_repository(string $value): ?string {
  $value = trim($value);

  if ($value === '') {
    return NULL;
  }

  if (preg_match('#^[A-Za-z0-9][A-Za-z0-9-]*/[A-Za-z0-9._-]+$#', $value) !== 1 || in_array(basename($value), ['.', '..'], TRUE)) {
    throw new \Exception(sprintf('Invalid GitHub repository: "%s". Use the owner/name form, such as drevops/eddy.', $value));
  }

  return $value;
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
function github_repository_from_url(string $url): ?string {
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
function origin_github_repository(): ?string {
  if (!git_root_is_cwd()) {
    return NULL;
  }

  $output = [];
  $exit_code = 0;
  exec('git remote get-url origin 2>' . null_device(), $output, $exit_code);

  return $exit_code === 0 ? github_repository_from_url($output[0] ?? '') : NULL;
}

/**
 * Read the current branch of the git repository.
 *
 * Only a repository whose root is the current directory counts, as in
 * 'origin_github_repository()'.
 *
 * @return string|null
 *   The branch, or NULL when the current directory is not the root of a git
 *   repository or its 'HEAD' is detached.
 */
function current_git_branch(): ?string {
  return git_root_is_cwd() ? git_symbolic_ref('HEAD', 'refs/heads/') : NULL;
}

/**
 * Read the default branch of the 'origin' remote.
 *
 * A clone records it as 'refs/remotes/origin/HEAD'. Only a repository whose
 * root is the current directory counts, as in 'origin_github_repository()'.
 *
 * @return string|null
 *   The branch, or NULL when the current directory is not the root of a git
 *   repository or the repository records no default branch of 'origin'.
 */
function origin_default_branch(): ?string {
  return git_root_is_cwd() ? git_symbolic_ref('refs/remotes/origin/HEAD', 'refs/remotes/origin/') : NULL;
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
function git_symbolic_ref(string $ref, string $prefix): ?string {
  $output = [];
  $exit_code = 0;
  exec('git symbolic-ref --quiet ' . escapeshellarg($ref) . ' 2>' . null_device(), $output, $exit_code);
  $target = trim($output[0] ?? '');

  if ($exit_code !== 0 || !str_starts_with($target, $prefix) || strlen($target) === strlen($prefix)) {
    return NULL;
  }

  return substr($target, strlen($prefix));
}

/**
 * Check whether the current directory is the root of a git repository.
 *
 * @return bool
 *   Whether it is.
 */
function git_root_is_cwd(): bool {
  $output = [];
  $exit_code = 0;
  exec('git rev-parse --show-toplevel 2>' . null_device(), $output, $exit_code);
  $root = $output[0] ?? '';

  return $exit_code === 0 && $root !== '' && realpath($root) === realpath((string) getcwd());
}
