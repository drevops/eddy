<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Github;

use DrevOps\Eddy\Installer\Installer;
use DrevOps\Eddy\Installer\Template\Release;
use DrevOps\Eddy\Installer\Utils\Git;
use DrevOps\Eddy\Installer\Workflow\BranchFilter;
use DrevOps\Eddy\Installer\Workflow\WorkflowReader;

/**
 * Reads, creates and pushes to a GitHub repository.
 */
class Repository {

  /**
   * Whether 'push()' committed the project.
   */
  protected bool $isCommitted = FALSE;

  /**
   * Constructs the object.
   *
   * @param \DrevOps\Eddy\Installer\Github\Client $client
   *   Sends the requests.
   * @param string $name
   *   The repository, as 'owner/name'.
   */
  public function __construct(
    protected Client $client,
    protected string $name,
  ) {}

  /**
   * Check that the 'origin' remote names the repository to configure.
   *
   * A created repository is pushed to 'origin', so a remote that names another
   * repository stops the setup before anything changes. Both the fetch URL and
   * every push URL are checked, because git pushes to the push URLs.
   *
   * @throws \Exception
   *   When 'origin' names another repository.
   */
  public function checkOrigin(): void {
    // A linked worktree has a '.git' file rather than a directory.
    if (!file_exists('.git')) {
      return;
    }

    $urls = [];

    foreach ([['remote', 'get-url', 'origin'], ['remote', 'get-url', '--push', '--all', 'origin']] as $arguments) {
      [$exit_code, $output] = Git::run($arguments, FALSE);

      if ($exit_code === 0) {
        $urls = [...$urls, ...array_filter(array_map(trim(...), explode("\n", $output)))];
      }
    }

    foreach (array_unique($urls) as $url) {
      if (!RepositoryName::isNamedBy($url, $this->name)) {
        throw new \Exception(sprintf("GitHub repository %s does not match the 'origin' remote %s. Change the answer or the remote.", $this->name, $url));
      }
    }
  }

  /**
   * Check whether a GitHub repository holds no commits.
   *
   * @return bool
   *   Whether the repository has no branch.
   *
   * @throws \RuntimeException
   *   When the branches can't be read, so nothing is pushed on a guess.
   */
  public function isEmpty(): bool {
    return Client::expect($this->client->request('GET', 'repos/' . $this->name . '/branches?per_page=1'), 'Metadata: read') === [];
  }

  /**
   * Read a GitHub repository.
   *
   * @return array|null
   *   The repository, as GitHub returns it, or NULL when it does not exist or
   *   the token can't access it.
   *
   * @throws \RuntimeException
   *   When the request fails for another reason.
   */
  public function state(): ?array {
    $response = $this->client->request('GET', 'repos/' . $this->name);

    if ($response['status'] === 404) {
      return NULL;
    }

    return (array) Client::expect($response, 'Metadata: read');
  }

  /**
   * Create a GitHub repository.
   *
   * @param bool $private
   *   Whether the repository is private.
   *
   * @return string
   *   What was created.
   */
  public function create(bool $private): string {
    [$owner, $name] = explode('/', $this->name, 2);
    $user = (array) Client::expect($this->client->request('GET', 'user'), 'Metadata: read');
    $path = strcasecmp($owner, Client::field($user, 'login')) === 0 ? 'user/repos' : 'orgs/' . $owner . '/repos';

    try {
      Client::expect($this->client->request('POST', $path, ['name' => $name, 'private' => $private]), 'Administration: write', [201]);
    }
    catch (\RuntimeException $exception) {
      throw new \Exception(sprintf('Could not create GitHub repository %s: %s.', $this->name, $exception->getMessage()), 0, $exception);
    }

    return sprintf('created %s (%s)', $this->name, $private ? 'private' : 'public');
  }

  /**
   * Commit the project when it has no commit, and push it.
   *
   * The repository on GitHub holds no commits yet.
   *
   * @param string $branch
   *   The branch to push, as 'initialBranch()' picks it.
   *
   * @return string
   *   What was pushed.
   */
  public function push(string $branch): string {
    if (!file_exists('.git')) {
      Git::run(['init', '--initial-branch=' . $branch]);
    }

    $notes = [];

    if (Git::run(['rev-parse', '--verify', '--quiet', 'HEAD'], FALSE)[0] !== 0) {
      if (trim(Git::run(['config', 'user.email'], FALSE)[1]) === '') {
        throw new \Exception('Set your git email with \'git config --global user.email "you@example.com"\' to commit the project before it is pushed.');
      }

      // The checksum files verified the download, and the installer that runs
      // the setup can sit in the project as a download of its own.
      $excluded = [...Release::CHECKSUM_FILES, ...self::installerPath()];
      $excludes = array_map(static fn(string $file): string => ':(exclude)' . $file, $excluded);
      Git::run(['add', '--all', '--', '.', ...$excludes]);
      // A file staged before the setup stays in the index through 'add'.
      Git::run(['rm', '-r', '--cached', '--quiet', '--ignore-unmatch', '--', ...$excluded]);

      // The update skill reads the release of the project from this message.
      $version = Release::version(Release::TEMPLATE_VERSION);
      $message = $version === NULL ? 'Initial commit.' : sprintf('Updated scaffold to %s.', $version);
      Git::run(['commit', '--quiet', '--message', $message]);
      $this->isCommitted = TRUE;
      $notes[] = 'committed the project';
    }
    elseif (trim(Git::run(['status', '--porcelain'])[1]) !== '') {
      $notes[] = 'uncommitted changes stay local';
    }

    if (Git::run(['remote', 'get-url', 'origin'], FALSE)[0] !== 0) {
      Git::run(['remote', 'add', 'origin', Client::gitUrl() . '/' . $this->name . '.git']);
    }

    // A 'url.<base>.insteadOf' rule can send the push of a new remote
    // elsewhere.
    $this->checkOrigin();

    // The token goes through the environment, so it appears in no command line
    // and no git config file.
    // Only the branch goes out: a tag pushed before the tag ruleset and the
    // release environment exist would deploy without an approval.
    $refspec = 'refs/heads/' . $branch . ':refs/heads/' . $branch;
    Git::run(['push', '--quiet', '--no-follow-tags', '--set-upstream', 'origin', $refspec], TRUE, [
      'GIT_CONFIG_COUNT' => '1',
      'GIT_CONFIG_KEY_0' => 'http.' . Client::gitUrl() . '/.extraheader',
      'GIT_CONFIG_VALUE_0' => 'AUTHORIZATION: basic ' . base64_encode('x-access-token:' . Client::token()),
      'GIT_TERMINAL_PROMPT' => '0',
    ]);

    return implode(', ', ['pushed ' . $branch, ...$notes]);
  }

  /**
   * Check whether 'push()' committed the project.
   *
   * @return bool
   *   Whether the project was committed, also when the push then failed.
   */
  public function isCommitted(): bool {
    return $this->isCommitted;
  }

  /**
   * Pick the branch that the first push of a project goes to.
   *
   * In a git repository, it is the current branch. Otherwise it is the first
   * 'push' branch of the test workflow that is a branch name rather than a
   * pattern, because the workflows run on those branches only. A filter of
   * patterns that match '1.x', such as '[0-9]+.x', names the first release
   * branch of a Drupal.org project.
   *
   * @return string
   *   The branch.
   *
   * @throws \Exception
   *   When the current branch can't be read.
   */
  public static function initialBranch(): string {
    if (file_exists('.git')) {
      return trim(Git::run(['symbolic-ref', '--short', 'HEAD'])[1]);
    }

    $file = '.github/workflows/test.yml';
    $branches = is_file($file) ? array_map(WorkflowReader::scalar(...), WorkflowReader::pushBranches((string) file_get_contents($file))) : [];

    foreach ($branches as $branch) {
      if (strpbrk($branch, '*?+[!\\') === FALSE && Git::run(['check-ref-format', '--branch', $branch], FALSE)[0] === 0) {
        return $branch;
      }
    }

    return $branches !== [] && BranchFilter::matches($branches, '1.x') ? '1.x' : 'main';
  }

  /**
   * Read the path of the running installer within the current directory.
   *
   * @return list<string>
   *   The path of the running installer relative to the current directory, when
   *   it runs from there, or no path.
   */
  public static function installerPath(): array {
    $file = realpath(Installer::file());
    $cwd = realpath((string) getcwd());

    if ($file === FALSE || $cwd === FALSE || !str_starts_with($file, $cwd . DIRECTORY_SEPARATOR)) {
      return [];
    }

    return [str_replace(DIRECTORY_SEPARATOR, '/', substr($file, strlen($cwd) + 1))];
  }

}
