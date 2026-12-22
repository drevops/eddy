<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Tests\Traits;

use AlexSkrypnyk\File\File;
use Symfony\Component\Process\Process;

/**
 * Serves canned GitHub API responses from a PHP built-in server.
 *
 * The server answers each 'METHOD path' from a map and logs every request, so
 * a test can run the installer's real HTTP requests without reaching GitHub.
 */
trait GithubApiServerTrait {

  /**
   * The running server, or NULL before 'githubApiStart()'.
   */
  protected ?Process $githubApiServer = NULL;

  /**
   * The directory with the router, the responses and the request log.
   */
  protected string $githubApiDir = '';

  /**
   * Start the server.
   *
   * @param array<string, array{0: int, 1: mixed, 2?: list<string>}> $responses
   *   Map of 'METHOD path' to the status, the body and any headers to answer
   *   with. Any other request answers 404.
   *
   * @return string
   *   The base URL of the server.
   */
  protected function githubApiStart(array $responses): string {
    $this->githubApiDir = self::$sut . '/.github-api';
    File::dump($this->githubApiDir . '/responses.json', (string) json_encode($responses));
    File::dump($this->githubApiDir . '/router.php', <<<'PHP'
      <?php
      $key = $_SERVER['REQUEST_METHOD'] . ' ' . ltrim((string) $_SERVER['REQUEST_URI'], '/');
      $entry = ['key' => $key, 'body' => file_get_contents('php://input'), 'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? '', 'length' => $_SERVER['CONTENT_LENGTH'] ?? $_SERVER['HTTP_CONTENT_LENGTH'] ?? NULL];
      file_put_contents(__DIR__ . '/requests.log', json_encode($entry) . "\n", FILE_APPEND);
      $responses = json_decode((string) file_get_contents(__DIR__ . '/responses.json'), TRUE);
      [$status, $body, $headers] = ($responses[$key] ?? [404, ['message' => 'Not Found']]) + [2 => []];
      http_response_code($status);
      foreach ($headers as $header) {
        header($header);
      }
      header('Content-Type: application/json');
      if ($body !== NULL) {
        echo json_encode($body);
      }
      PHP);

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $this->assertIsResource($socket);
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, FALSE), ':'), 1);
    fclose($socket);

    $this->githubApiServer = new Process([PHP_BINARY, '-S', '127.0.0.1:' . $port, $this->githubApiDir . '/router.php']);
    $this->githubApiServer->start();

    for ($attempt = 0; $attempt < 100; $attempt++) {
      $connection = @fsockopen('127.0.0.1', $port, $error_code, $error_message, 0.1);

      if ($connection !== FALSE) {
        fclose($connection);

        return 'http://127.0.0.1:' . $port;
      }

      usleep(50000);
    }

    $this->fail('The GitHub API stub did not start: ' . $this->githubApiServer->getErrorOutput());
  }

  /**
   * Stop the server.
   */
  protected function githubApiStop(): void {
    $this->githubApiServer?->stop(0);
    $this->githubApiServer = NULL;
  }

  /**
   * Read the requests the server received.
   *
   * @return array<int, array<mixed>>
   *   The requests, in order, each with its 'key', 'body', 'authorization'
   *   and 'length'.
   */
  protected function githubApiRequests(): array {
    $log = $this->githubApiDir . '/requests.log';

    if (!File::exists($log)) {
      return [];
    }

    return array_map(static fn(string $line): array => (array) json_decode($line, TRUE), array_filter(explode("\n", File::read($log))));
  }

}
