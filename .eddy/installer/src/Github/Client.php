<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Github;

/**
 * Sends requests to the GitHub REST API.
 */
class Client {

  /**
   * The variable that holds the token of the GitHub repository setup.
   */
  public const TOKEN_VARIABLE = 'EDDY_GITHUB_TOKEN';

  /**
   * The exception code of a GitHub setting that is skipped rather than failed.
   */
  public const SKIPPED = 4030;

  /**
   * The exception code of a request that the token isn't allowed to send.
   *
   * The setup skips the setting, as for 'SKIPPED', and a dry run reports
   * it as unreadable.
   */
  public const FORBIDDEN = 4031;

  /**
   * The status that a dry run answers a write with, in place of sending it.
   */
  public const DRY_RUN = -1;

  /**
   * The maximum page sizes of the lists that 'listOrganization()' reads.
   */
  public const ORGANIZATION_PAGE_SIZES = ['secrets' => 100, 'variables' => 30];

  /**
   * Constructs the client.
   *
   * @param \Closure|null $transport
   *   Sends a request in place of the client. It takes the arguments of
   *   'request()' and returns the same response.
   */
  public function __construct(
    protected ?\Closure $transport = NULL,
  ) {}

  /**
   * Send a request to the GitHub REST API.
   *
   * The request carries the setup token when one is set.
   *
   * @param string $method
   *   The HTTP method.
   * @param string $path
   *   The path below the API URL, such as 'repos/owner/name'.
   * @param array|null $body
   *   The JSON body, or NULL for none.
   *
   * @return array{status: int, body: mixed, message: string}
   *   The HTTP status, or 0 when the request failed, the decoded body and the
   *   message GitHub returned with an error.
   */
  public function request(string $method, string $path, ?array $body = NULL): array {
    if ($this->transport instanceof \Closure) {
      return ($this->transport)($method, $path, $body);
    }

    $headers = [
      'Accept: application/vnd.github+json',
      'User-Agent: eddy-installer',
      'X-GitHub-Api-Version: 2022-11-28',
    ];

    // GitHub rejects an empty token, and answers public reads without one.
    if (self::token() !== '') {
      $headers[] = 'Authorization: Bearer ' . self::token();
    }

    $content = $body === NULL ? '' : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

    if ($body !== NULL) {
      $headers[] = 'Content-Type: application/json';
    }

    // GitHub rejects a PUT without a length, and the stream sends none for an
    // empty body.
    if ($method !== 'GET') {
      $headers[] = 'Content-Length: ' . strlen($content);
    }

    // The stream would send the token to any host a redirect names, so the
    // redirects are followed here, within the origin of the API URL only.
    $context = stream_context_create([
      'http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'content' => $content,
        'ignore_errors' => TRUE,
        'follow_location' => 0,
        'timeout' => 30,
      ],
    ]);
    $url = self::apiUrl() . '/' . ltrim($path, '/');

    for ($redirects = 0; $redirects <= 3; $redirects++) {
      $stream = @fopen($url, 'r', FALSE, $context);

      if ($stream === FALSE) {
        return ['status' => 0, 'body' => NULL, 'message' => error_get_last()['message'] ?? 'the request failed'];
      }

      $response = (string) stream_get_contents($stream);
      $meta = stream_get_meta_data($stream);
      fclose($stream);

      $received = array_values(array_filter((array) ($meta['wrapper_data'] ?? []), is_string(...)));
      $location = self::redirect($received, $url);

      if ($location === NULL) {
        return self::parseResponse($received, $response);
      }

      $url = $location;
    }

    return ['status' => 0, 'body' => NULL, 'message' => 'too many redirects'];
  }

  /**
   * Read every page of a list from the GitHub REST API.
   *
   * @param string $path
   *   The path of the list, with any query.
   * @param string $permission
   *   The token permission the request needs.
   * @param string $key
   *   The key that holds the list in the response, or an empty string for a
   *   response that is the list.
   * @param int<1, 100> $page_size
   *   The number of items to request per page. A page with fewer items ends the
   *   list, so this can't exceed the maximum of the endpoint.
   *
   * @return list<array<mixed>>
   *   The items of every page, up to the page that reaches 1000 items.
   */
  public function list(string $path, string $permission, string $key = '', int $page_size = 100): array {
    $items = [];
    $pages = (int) ceil(1000 / $page_size);

    for ($page = 1; $page <= $pages; $page++) {
      $body = self::expect($this->request('GET', $path . (str_contains($path, '?') ? '&' : '?') . 'per_page=' . $page_size . '&page=' . $page), $permission);
      $batch = self::items($key === '' ? $body : (is_array($body) ? ($body[$key] ?? []) : []));
      $items = [...$items, ...$batch];

      if (count($batch) < $page_size) {
        break;
      }
    }

    return $items;
  }

  /**
   * List the organization secrets or variables that a repository can read.
   *
   * @param string $repository
   *   The repository, as 'owner/name'.
   * @param key-of<self::ORGANIZATION_PAGE_SIZES> $kind
   *   The items to list, as a key of 'ORGANIZATION_PAGE_SIZES'.
   *
   * @return list<array<mixed>>
   *   The secrets, without their values, or the variables. Empty when a
   *   personal account owns the repository.
   */
  public function listOrganization(string $repository, string $kind): array {
    try {
      return $this->list('repos/' . $repository . '/actions/organization-' . $kind, ucfirst($kind) . ': read', $kind, self::ORGANIZATION_PAGE_SIZES[$kind]);
    }
    catch (\RuntimeException $exception) {
      // GitHub answers 422 for a repository that no organization owns.
      if (str_starts_with($exception->getMessage(), 'HTTP 422')) {
        return [];
      }

      throw $exception;
    }
  }

  /**
   * Get a client that sends only reads.
   *
   * @return self
   *   Sends a GET through this client, and answers any other request with
   *   'DRY_RUN' without sending it.
   */
  public function readOnly(): self {
    $unsent = ['status' => self::DRY_RUN, 'body' => NULL, 'message' => ''];

    return new self(fn(string $method, string $path, ?array $body = NULL): array => $method === 'GET' ? $this->request($method, $path, $body) : $unsent);
  }

  /**
   * Read the token of the GitHub repository setup.
   *
   * Only this variable counts, so a 'GITHUB_TOKEN' exported for another tool
   * never changes a repository.
   *
   * @return string
   *   The token, or an empty string when it is not set.
   */
  public static function token(): string {
    return trim((string) getenv(self::TOKEN_VARIABLE));
  }

  /**
   * Read the base URL of the GitHub REST API.
   *
   * @return string
   *   The URL without a trailing slash.
   */
  public static function apiUrl(): string {
    $url = trim((string) getenv('INSTALL_GITHUB_API_URL'));

    return rtrim($url === '' ? 'https://api.github.com' : $url, '/');
  }

  /**
   * Read the base URL that git pushes a created repository to.
   *
   * @return string
   *   The URL without a trailing slash.
   */
  public static function gitUrl(): string {
    $url = trim((string) getenv('INSTALL_GITHUB_URL'));

    return rtrim($url === '' ? 'https://github.com' : $url, '/');
  }

  /**
   * Read the redirect of a response that stays within the API origin.
   *
   * @param array<int, string> $headers
   *   The response headers.
   * @param string $url
   *   The URL that was requested.
   *
   * @return string|null
   *   The URL to request next, or NULL when the response is no redirect or
   *   points to another origin.
   */
  public static function redirect(array $headers, string $url): ?string {
    $response = self::parseResponse($headers, '');

    if (!in_array($response['status'], [301, 302, 307, 308], TRUE)) {
      return NULL;
    }

    $location = NULL;

    foreach ($headers as $header) {
      if (preg_match('/^Location:\s*(\S+)/i', $header, $matches) === 1) {
        $location = $matches[1];
      }
    }

    if ($location === NULL) {
      return NULL;
    }

    $origin = static fn(string $value): string => (string) preg_replace('#^([a-z][a-z0-9+.-]*://[^/]+).*$#i', '$1', $value);

    if (str_starts_with($location, '/')) {
      $location = $origin($url) . $location;
    }

    return strcasecmp($origin($location), $origin(self::apiUrl())) === 0 ? $location : NULL;
  }

  /**
   * Parse a response of the GitHub REST API.
   *
   * @param array<int, string> $headers
   *   The response headers. A redirect adds a status line per response.
   * @param string $content
   *   The response body.
   *
   * @return array{status: int, body: mixed, message: string}
   *   The status of the last response, the decoded body and the error message.
   */
  public static function parseResponse(array $headers, string $content): array {
    $status = 0;

    foreach ($headers as $header) {
      if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $header, $matches) === 1) {
        $status = (int) $matches[1];
      }
    }

    $body = $content === '' ? NULL : json_decode($content, TRUE);
    $message = is_array($body) && is_string($body['message'] ?? NULL) ? $body['message'] : '';

    foreach (is_array($body) && is_array($body['errors'] ?? NULL) ? $body['errors'] : [] as $error) {
      $detail = is_array($error) ? ($error['message'] ?? $error['code'] ?? '') : $error;

      if (is_string($detail) && $detail !== '') {
        $message .= ': ' . $detail;
      }
    }

    return ['status' => $status, 'body' => $body, 'message' => $message];
  }

  /**
   * Return the body of a response with an expected status.
   *
   * @param array{status: int, body: mixed, message: string} $response
   *   The response.
   * @param string $permission
   *   The token permission the request needs, such as 'Administration: write'.
   * @param array<int> $statuses
   *   The statuses that mean success.
   *
   * @return mixed
   *   The decoded body.
   *
   * @throws \RuntimeException
   *   When the status is another one. The code is 'FORBIDDEN' when the
   *   token doesn't allow the request, and 'SKIPPED' when the plan
   *   doesn't.
   */
  public static function expect(array $response, string $permission, array $statuses = [200]): mixed {
    // A dry run sends no write, so the write it answers succeeds.
    if ($response['status'] === self::DRY_RUN || in_array($response['status'], $statuses, TRUE)) {
      return $response['body'];
    }

    $message = $response['message'];

    // GitHub answers a rate limit with 403 or 429. The setting didn't run, so
    // it fails rather than counting as skipped.
    if ($response['status'] === 429 || preg_match('/rate limit/i', $message) === 1) {
      throw new \RuntimeException(trim(sprintf('rate limited (HTTP %d %s), so run the setup again later', $response['status'], $message)));
    }

    // GitHub answers a feature that the plan lacks with 403 or 422, and names
    // the plan in the message.
    if (preg_match('/upgrade to github|github pro|github team|advanced security/i', $message) === 1) {
      throw new \RuntimeException('needs a public repository or a paid plan', self::SKIPPED);
    }

    if ($response['status'] === 403) {
      throw new \RuntimeException(sprintf('token lacks %s', $permission), self::FORBIDDEN);
    }

    throw new \RuntimeException($response['status'] === 0 ? $message : trim(sprintf('HTTP %d %s', $response['status'], $message)));
  }

  /**
   * List the maps in a value of a decoded response.
   *
   * @param mixed $value
   *   The value, such as the list of labels.
   *
   * @return list<array<mixed>>
   *   The items that are arrays.
   */
  public static function items(mixed $value): array {
    return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
  }

  /**
   * Read a scalar field of a map in a decoded response.
   *
   * @param array<mixed> $item
   *   The map.
   * @param string $key
   *   The field.
   *
   * @return string
   *   The value, or an empty string when the field is missing or not scalar.
   */
  public static function field(array $item, string $key): string {
    $value = $item[$key] ?? NULL;

    return is_scalar($value) ? (string) $value : '';
  }

}
