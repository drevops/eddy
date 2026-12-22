<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Github;

/**
 * Reports whether CI uploads coverage to Codecov.
 */
class Codecov {

  /**
   * The repository variable that turns the upload on.
   */
  public const VARIABLE = 'CODECOV_ENABLED';

  /**
   * The secret that the upload sends.
   */
  public const TOKEN = 'CODECOV_TOKEN';

  /**
   * The workflow that uploads the coverage.
   */
  public const WORKFLOW = '.github/workflows/test.yml';

  /**
   * Constructs the object.
   *
   * @param \DrevOps\Eddy\Installer\Github\Client $client
   *   Sends the requests.
   * @param string $repository
   *   The repository, as 'owner/name'.
   * @param \DrevOps\Eddy\Installer\Github\Plan $plan
   *   Receives a line for the variable.
   */
  public function __construct(
    protected Client $client,
    protected string $repository,
    protected Plan $plan = new Plan(),
  ) {}

  /**
   * Check whether the project's workflow reads the variable.
   *
   * @return bool
   *   Whether 'WORKFLOW' gates the upload on 'VARIABLE'.
   */
  public static function isGated(): bool {
    return is_file(self::WORKFLOW) && str_contains((string) file_get_contents(self::WORKFLOW), 'vars.' . self::VARIABLE);
  }

  /**
   * Report what the upload needs.
   *
   * The installer never sets the variable: Codecov rejects the upload of a
   * repository it doesn't know, which only the user can add. A token without
   * the variable is reported as a difference, because CI skips its upload.
   *
   * @return string
   *   What to change, or 'unchanged'.
   */
  public function apply(): string {
    $path = 'repos/' . $this->repository;
    $response = $this->client->request('GET', $path . '/actions/variables/' . self::VARIABLE);
    $value = $response['status'] === 404 ? NULL : Client::field((array) Client::expect($response, 'Variables: read'), 'value');

    if ($value === '1') {
      return 'unchanged';
    }

    if ($value !== NULL) {
      $this->plan->add(Plan::line('VARIABLE', self::VARIABLE, 'KEEP', Plan::value($value)));

      return sprintf('off, since %s is %s; set it to 1 to upload coverage', self::VARIABLE, Plan::value($value));
    }

    if ($this->hasToken()) {
      $this->plan->add(Plan::line('VARIABLE', self::VARIABLE, 'ADD', 'repository'));

      return sprintf('set the %s repository variable to 1 after you add the repository on Codecov; CI skips the upload until then', self::VARIABLE);
    }

    return sprintf('off; to upload coverage, add the repository on Codecov, add the %s secret and set the %s repository variable to 1', self::TOKEN, self::VARIABLE);
  }

  /**
   * Check whether the repository holds the token.
   *
   * GitHub answers 404 to a token without administrator access that lists
   * secrets. Any other failure, such as a rate limit, reaches the setup.
   *
   * @return bool
   *   Whether the repository holds it, or FALSE when the token can't list the
   *   secrets.
   */
  public function hasToken(): bool {
    try {
      return in_array(self::TOKEN, (new Environments($this->client, $this->repository))->secretNames('repos/' . $this->repository . '/actions/secrets', 'Secrets: read'), TRUE);
    }
    catch (\RuntimeException $exception) {
      if (in_array($exception->getCode(), [Client::SKIPPED, Client::FORBIDDEN], TRUE) || str_starts_with($exception->getMessage(), 'HTTP 404')) {
        return FALSE;
      }

      throw $exception;
    }
  }

}
