<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Installer\Github\Client;
use DrevOps\Eddy\Installer\Github\Codecov;
use DrevOps\Eddy\Installer\Github\Environments;
use DrevOps\Eddy\Installer\Github\GithubPrompts;
use DrevOps\Eddy\Installer\Github\GithubSetup;
use DrevOps\Eddy\Installer\Github\Plan;
use DrevOps\Eddy\Installer\Github\Repository;
use DrevOps\Eddy\Installer\Github\RepositoryName;
use DrevOps\Eddy\Installer\Github\RepositorySettings;
use DrevOps\Eddy\Installer\Github\RequiredChecks;
use DrevOps\Eddy\Installer\Github\Rulesets;
use DrevOps\Eddy\Installer\Tests\Traits\GithubApiServerTrait;
use DrevOps\Eddy\Installer\Workflow\BranchFilter;
use DrevOps\Eddy\Installer\Workflow\WorkflowReader;
use DrevOps\Eddy\Installer\Tests\Traits\CiJobsTrait;
use DrevOps\Eddy\Installer\Tests\Traits\GitTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * Tests the GitHub repository setup of 'install.php'.
 *
 * Each setting takes the function that sends a request, so the tests pass a
 * fake that answers from a map of canned responses and records every request.
 */
final class InstallGithubTest extends UnitTestCase {

  use CiJobsTrait;
  use GitTrait;
  use GithubApiServerTrait;

  protected function tearDown(): void {
    $this->githubApiStop();
    parent::tearDown();
  }

  public function testRequest(): void {
    self::envSetMultiple([
      'INSTALL_GITHUB_API_URL' => $this->githubApiStart([
        'GET repos/acme/widgets' => [200, ['name' => 'widgets']],
        'PUT repos/acme/widgets/vulnerability-alerts' => [204, NULL],
        'POST repos/acme/widgets/labels' => [422, ['message' => 'Validation Failed', 'errors' => [['code' => 'already_exists']]]],
      ]) . '/',
      'EDDY_GITHUB_TOKEN' => ' secret ',
      'GITHUB_TOKEN' => 'other',
    ]);

    $this->assertSame(['status' => 200, 'body' => ['name' => 'widgets'], 'message' => ''], (new Client())->request('GET', 'repos/acme/widgets'));
    $this->assertSame(['status' => 204, 'body' => NULL, 'message' => ''], (new Client())->request('PUT', '/repos/acme/widgets/vulnerability-alerts'));
    $this->assertSame(422, (new Client())->request('POST', 'repos/acme/widgets/labels', ['name' => 'A/B'])['status']);
    $this->assertSame('Not Found', (new Client())->request('GET', 'repos/acme/other')['message']);

    $requests = $this->githubApiRequests();
    $this->assertSame(['GET repos/acme/widgets', 'PUT repos/acme/widgets/vulnerability-alerts', 'POST repos/acme/widgets/labels', 'GET repos/acme/other'], array_column($requests, 'key'));
    $this->assertSame(array_fill(0, 4, 'Bearer secret'), array_column($requests, 'authorization'));
    $this->assertSame('0', $requests[1]['length']);
    $this->assertSame('{"name":"A/B"}', $requests[2]['body']);
  }

  public function testRequestUnreachable(): void {
    self::envSet('INSTALL_GITHUB_API_URL', 'http://127.0.0.1:1');

    $response = (new Client())->request('GET', 'user');

    $this->assertSame(0, $response['status']);
    $this->assertNotSame('', $response['message']);
  }

  #[DataProvider('dataProviderUrls')]
  public function testUrls(?string $api, ?string $git, string $expected_api, string $expected_git): void {
    self::envSetMultiple(['INSTALL_GITHUB_API_URL' => (string) $api, 'INSTALL_GITHUB_URL' => (string) $git]);

    $this->assertSame($expected_api, Client::apiUrl());
    $this->assertSame($expected_git, Client::gitUrl());
  }

  public static function dataProviderUrls(): \Iterator {
    yield 'defaults' => [NULL, NULL, 'https://api.github.com', 'https://github.com'];
    yield 'enterprise' => ['https://ghe.example.com/api/v3/', ' https://ghe.example.com ', 'https://ghe.example.com/api/v3', 'https://ghe.example.com'];
  }

  public function testDefaultRepositoryAndStatus(): void {
    self::envSetMultiple([
      'INSTALL_GITHUB_API_URL' => $this->githubApiStart([
        'GET user' => [200, ['login' => 'jane']],
        'GET repos/jane/present' => [200, ['name' => 'present']],
        'GET repos/jane/present/branches?per_page=1' => [200, [['name' => 'main']]],
        'GET repos/jane/empty' => [200, ['name' => 'empty']],
        'GET repos/jane/empty/branches?per_page=1' => [200, []],
        'GET repos/jane/broken' => [500, ['message' => 'Server Error']],
      ]),
      'EDDY_GITHUB_TOKEN' => 'secret',
    ]);

    $github = new GithubSetup(new Client());

    $this->assertSame('jane/widgets', $github->defaultRepository('widgets'));
    $this->assertSame('ready', $github->repositoryStatus('jane/present'));
    $this->assertSame('empty', $github->repositoryStatus('jane/empty'));
    $this->assertSame('missing', $github->repositoryStatus('jane/absent'));
    $this->assertSame('ready', $github->repositoryStatus('jane/broken'), 'A failed request leaves the error to the setup step.');

    $count = count($this->githubApiRequests());
    // The answer is kept, so asking again sends no request.
    $this->assertSame('missing', $github->repositoryStatus('jane/absent'));
    $this->assertCount($count, $this->githubApiRequests());
  }

  public function testDefaultRepositoryWithoutLogin(): void {
    self::envSet('INSTALL_GITHUB_API_URL', $this->githubApiStart(['GET user' => [200, ['id' => 1]]]));

    $this->assertSame('', (new GithubSetup(new Client()))->defaultRepository('widgets'));

    self::envSet('INSTALL_GITHUB_API_URL', 'http://127.0.0.1:1');

    $this->assertSame('', (new GithubSetup(new Client()))->defaultRepository('widgets'));
  }

  /**
   * The requests the fake sent, as 'METHOD path' with the body when there is
   * one.
   *
   * @var array<int, array{string, array|null}>
   */
  protected array $requests = [];

  /**
   * Build a fake request function.
   *
   * @param array<string, array{int, mixed}|list<array{int, mixed}>> $responses
   *   Map of 'METHOD path' to the status and body to answer with, or to a list
   *   of them to answer with in turn. Any other request answers 404.
   *
   * @return \Closure
   *   The fake.
   */
  protected function fakeRequest(array $responses): \Closure {
    $this->requests = [];
    $calls = [];

    return function (string $method, string $path, ?array $body = NULL) use ($responses, &$calls): array {
      $key = $method . ' ' . $path;
      $this->requests[] = [$key, $body];
      $entry = $responses[$key] ?? [404, ['message' => 'Not Found']];

      // A list of responses answers each call with the next one.
      $sequence = is_array($entry[0] ?? NULL) ? $entry : [$entry];
      $index = $calls[$key] = ($calls[$key] ?? -1) + 1;
      $response = $sequence[min($index, count($sequence) - 1)];

      $status = is_array($response) && is_int($response[0] ?? NULL) ? $response[0] : 0;
      $payload = is_array($response) ? ($response[1] ?? NULL) : NULL;
      $message = is_array($payload) && is_string($payload['message'] ?? NULL) ? $payload['message'] : '';

      return ['status' => $status, 'body' => $payload, 'message' => $message];
    };
  }

  /**
   * List the requests the fake sent that change something.
   *
   * @return array<int, array{string, array|null}>
   *   The requests other than GET.
   */
  protected function writes(): array {
    return array_values(array_filter($this->requests, static fn(array $request): bool => !str_starts_with($request[0], 'GET ')));
  }

  #[DataProvider('dataProviderWorkflowHasPullRequestTrigger')]
  public function testWorkflowHasPullRequestTrigger(string $content, bool $expected): void {
    $this->assertSame($expected, WorkflowReader::hasPullRequestTrigger($content));
  }

  public static function dataProviderWorkflowHasPullRequestTrigger(): \Iterator {
    yield 'map key' => ["on:\n  push:\n  pull_request:\n    branches:\n      - main\n", TRUE];
    yield 'map key with a value' => ["on:\n  pull_request: {}\n", TRUE];
    yield 'list item' => ["on:\n  - push\n  - pull_request\n", TRUE];
    yield 'flow list' => ["on: [push, pull_request]\n", TRUE];
    yield 'only event' => ["on: pull_request\n", TRUE];
    yield 'quoted key' => ["'on':\n  pull_request:\n", TRUE];
    yield 'comment and blank line' => ["on:\n  # Pull requests.\n\n  pull_request:\n", TRUE];
    yield 'target event only' => ["on:\n  pull_request_target:\n", FALSE];
    yield 'push only' => ["on:\n  push:\n", FALSE];
    yield 'workflow run' => ["on:\n  workflow_run:\n    workflows:\n      - Test\n", FALSE];
    yield 'event under another key' => ["on:\n  push:\njobs:\n  pull_request:\n", FALSE];
    yield 'nested key' => ["on:\n  push:\n    pull_request:\n", FALSE];
  }

  /**
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderWorkflowCheckNames')]
  public function testWorkflowCheckNames(string $content, array $expected): void {
    $this->assertSame($expected, WorkflowReader::checkNames($content));
  }

  public static function dataProviderWorkflowCheckNames(): \Iterator {
    $on = "on:\n  pull_request:\n\njobs:\n";

    yield 'no pull request trigger' => ["on:\n  push:\njobs:\n  a:\n    name: A\n", []];
    yield 'named job' => [$on . "  build:\n    name: Build code\n    runs-on: x\n", ['Build code']];
    yield 'unnamed job' => [$on . "  build:\n    runs-on: x\n", ['build']];
    yield 'quoted names' => [$on . "  a:\n    name: 'It''s A' # Comment.\n  b:\n    name: \"B \\\"x\\\"\"\n", ["It's A", 'B "x"']];
    yield 'job excluded on pull requests' => [$on . "  a:\n    if: github.event_name != 'pull_request' && x\n    name: A\n  b:\n    if: github.event_name != 'schedule'\n    name: B\n", ['B']];
    yield 'matrix include' => [
      $on . "  t:\n    strategy:\n      matrix:\n        include:\n          # Comment.\n          - name: one\n            v: 1\n\n          - name: two\n            v: 2\n            s: canary\n    name: T \${{ matrix.v }} \${{ matrix.s || 'stable' }}\n    steps:\n      - name: Step\n",
      ['T 1 stable', 'T 2 canary'],
    ];
    yield 'matrix job without a name' => [$on . "  t:\n    strategy:\n      matrix:\n        include:\n          - v: 1\n", []];
    yield 'repeated name' => [$on . "  t:\n    strategy:\n      matrix:\n        include:\n          - v: 1\n          - v: 2\n    name: T\n", ['T']];
    yield 'unresolved value' => [$on . "  t:\n    strategy:\n      matrix:\n        include:\n          - v: 1\n    name: T \${{ matrix.w }}\n", []];
    yield 'other expression' => [$on . "  t:\n    name: T \${{ github.ref }}\n", []];
    yield 'reusable workflow caller' => [$on . "  a:\n    name: A\n    uses: ./.github/workflows/called.yml\n  b:\n    name: B\n    steps:\n      - uses: actions/checkout@v6\n", ['B']];
    yield 'steps at the indentation of the steps key' => [$on . "  a:\n    name: A\n    steps:\n    - uses: actions/checkout@v6\n", ['A']];
    yield 'keys after the jobs' => [$on . "  a:\n    name: A\nenv:\n  b:\n    name: B\n", ['A']];
    yield 'step before the first job' => [$on . "    name: Orphan\n  a:\n    name: A\n", ['A']];
  }

  public function testWorkflowCheckNamesMatchTestWorkflow(): void {
    $labels = array_values(array_unique(array_column(self::ciJobs(), 'label')));

    $this->assertSame($labels, WorkflowReader::checkNames(File::read(self::rootDir() . '/.github/workflows/test.yml')));
  }

  /**
   * @param array<string, string> $matrix
   */
  #[DataProvider('dataProviderWorkflowJobName')]
  public function testWorkflowJobName(string $template, array $matrix, ?string $expected): void {
    $this->assertSame($expected, WorkflowReader::jobName($template, $matrix));
  }

  public static function dataProviderWorkflowJobName(): \Iterator {
    yield 'plain' => ['Lint', [], 'Lint'];
    yield 'value' => ['PHP ${{ matrix.php }}', ['php' => '8.5'], 'PHP 8.5'];
    yield 'spaced expression' => ['PHP ${{matrix.php}}', ['php' => '8.5'], 'PHP 8.5'];
    yield 'default used' => ["T \${{ matrix.s || 'stable' }}", [], 'T stable'];
    yield 'default ignored' => ["T \${{ matrix.s || 'stable' }}", ['s' => 'canary'], 'T canary'];
    yield 'missing value' => ['PHP ${{ matrix.php }}', [], NULL];
    yield 'other context' => ['T ${{ github.ref }}', [], NULL];
  }

  public function testRequiredChecks(): void {
    chdir(self::rootDir());

    $public = RequiredChecks::names(FALSE, 'main');
    $private = RequiredChecks::names(TRUE, 'main');

    // The test workflow runs on pull requests to 'main' only.
    $this->assertNotContains('Lint Drupal 12, PHP 8.5', RequiredChecks::names(FALSE, '1.x'));

    $this->assertContains('Audit code with CodeQL and Semgrep', $public);
    $this->assertNotContains('Audit repository with OpenSSF Scorecard', $public);
    $this->assertNotContains('Assign author', $public);
    $this->assertSame(array_values(array_diff($public, ['Audit code with CodeQL and Semgrep'])), $private);
    $this->assertSame(array_values(array_unique(array_column(self::ciJobs(), 'label'))), $private);
  }

  public function testRequiredChecksWithoutWorkflows(): void {
    chdir(self::$sut);

    $this->assertSame([], RequiredChecks::names(FALSE, 'main'));
    $this->assertSame([], RequiredChecks::codeScanningTools(FALSE, 'main'));
  }

  public function testOtherNames(): void {
    chdir(self::rootDir());

    $this->assertContains('Assign author', RequiredChecks::otherNames(FALSE, 'main', TRUE));
    $this->assertSame([], array_values(array_intersect(RequiredChecks::otherNames(FALSE, 'main', FALSE), RequiredChecks::names(FALSE, 'main'))));
  }

  /**
   * @param array<string, string> $workflows
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderOtherNamesWorkflows')]
  public function testOtherNamesWorkflows(array $workflows, bool $private, bool $major_branches, array $expected): void {
    chdir(self::$sut);

    foreach ($workflows as $file => $content) {
      File::dump(self::$sut . '/.github/workflows/' . $file, $content);
    }

    $this->assertSame($expected, RequiredChecks::otherNames($private, 'main', $major_branches));
  }

  public static function dataProviderOtherNamesWorkflows(): \Iterator {
    $on = "on:\n  pull_request:\n";
    $job = "jobs:\n  assign:\n    name: Assign author\n";
    $main_only = $on . "    branches:\n      - main\n" . $job;

    yield 'no workflows' => [[], FALSE, TRUE, []];
    yield 'managed workflows' => [['test.yml' => $on . $job, 'audit.yml' => $on . $job], FALSE, TRUE, []];
    yield 'audit of a private repository' => [['audit.yml' => $on . $job], TRUE, TRUE, []];
    yield 'other workflow' => [['assign.yml' => $on . $job], FALSE, TRUE, ['Assign author']];
    yield 'other workflow of a private repository' => [['assign.yml' => $on . $job], TRUE, TRUE, ['Assign author']];
    yield 'yaml extension' => [['assign.yaml' => $on . $job], FALSE, TRUE, ['Assign author']];
    yield 'other file' => [['assign.txt' => $on . $job], FALSE, TRUE, []];
    yield 'same check in 2 workflows' => [['a.yml' => $on . $job, 'b.yml' => $on . $job], FALSE, TRUE, ['Assign author']];
    yield 'not on pull requests' => [['assign.yml' => "on:\n  push:\n" . $job], FALSE, TRUE, []];
    yield 'path filter' => [['assign.yml' => $on . "    paths:\n      - 'src/**'\n" . $job], FALSE, TRUE, []];
    yield 'default branch only' => [['assign.yml' => $main_only], FALSE, FALSE, ['Assign author']];
    yield 'major branch excluded' => [['assign.yml' => $on . "    branches:\n      - '**'\n      - '!2.x'\n" . $job], FALSE, TRUE, []];
    yield 'major branch of 2 digits excluded' => [['assign.yml' => $on . "    branches:\n      - '**'\n      - '!10.x'\n" . $job], FALSE, TRUE, []];
    yield 'major branch of 3 digits excluded' => [['assign.yml' => $on . "    branches:\n      - '**'\n      - '!120.x'\n" . $job], FALSE, TRUE, []];
    yield 'major branch ignored' => [['assign.yml' => $on . "    branches-ignore:\n      - 12.x\n" . $job], FALSE, TRUE, []];
    yield 'reusable workflow caller' => [['assign.yml' => $on . $job . "    uses: ./.github/workflows/called.yml\n"], FALSE, TRUE, []];
    yield 'major branch excluded with the default branch covered' => [['assign.yml' => $on . "    branches:\n      - '**'\n      - '!2.x'\n" . $job], FALSE, FALSE, ['Assign author']];
    yield 'default and major branches' => [['assign.yml' => $on . "    branches:\n      - main\n      - '[0-9]+.x'\n" . $job], FALSE, TRUE, ['Assign author']];
    yield 'default branch only with major branches covered' => [['assign.yml' => $main_only], FALSE, TRUE, []];
  }

  public function testCodeScanningTools(): void {
    chdir(self::rootDir());

    $this->assertSame(['CodeQL', 'Semgrep OSS'], RequiredChecks::codeScanningTools(FALSE, 'main'));
    $this->assertSame([], RequiredChecks::codeScanningTools(TRUE, 'main'));
    $this->assertSame([], RequiredChecks::workflowChecks('.github/workflows/audit.yml', TRUE, 'main'));
    // The audit workflow runs on pull requests to 'main' only.
    $this->assertSame([], RequiredChecks::codeScanningTools(FALSE, '1.x'));
  }

  /**
   * @param array<string, string> $workflows
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderCodeScanningToolsWorkflows')]
  public function testCodeScanningToolsWorkflows(array $workflows, array $expected): void {
    chdir(self::$sut);

    foreach ($workflows as $file => $content) {
      File::dump(self::$sut . '/.github/workflows/' . $file, $content);
    }

    $this->assertSame($expected, RequiredChecks::codeScanningTools(FALSE, 'main'));
  }

  public static function dataProviderCodeScanningToolsWorkflows(): \Iterator {
    $on = "on:\n  pull_request:\n";
    $job = "jobs:\n  audit:\n    name: Audit\n    steps:\n";
    $analyze = "      - name: Analyze\n        uses: github/codeql-action/analyze@0123456789abcdef # v4\n";
    $semgrep = "      - name: Upload\n        uses: github/codeql-action/upload-sarif@0123456789abcdef # v4\n        with:\n          sarif_file: semgrep.sarif\n          category: semgrep\n";

    yield 'audit with CodeQL' => [['audit.yml' => $on . $job . $analyze], ['CodeQL']];
    yield 'audit with CodeQL as a list item' => [['audit.yml' => $on . $job . "      - uses: 'github/codeql-action/analyze@v4'\n"], ['CodeQL']];
    yield 'audit without CodeQL' => [['audit.yml' => $on . $job . "      - uses: github/codeql-action/upload-sarif@v4\n"], []];
    yield 'audit with CodeQL commented out' => [['audit.yml' => $on . $job . "      # uses: github/codeql-action/analyze@v4\n"], []];
    yield 'audit not on pull requests' => [['audit.yml' => "on:\n  push:\n" . $job . $analyze], []];
    yield 'audit on pull requests to another branch' => [['audit.yml' => $on . "    branches:\n      - develop\n" . $job . $analyze], []];
    yield 'audit job skipped on pull requests' => [['audit.yml' => $on . "jobs:\n  audit:\n    name: Audit\n    if: github.event_name != 'pull_request'\n    steps:\n" . $analyze], []];
    yield 'test with CodeQL' => [['test.yml' => $on . $job . $analyze], ['CodeQL']];
    yield 'other workflow with CodeQL' => [['codeql.yml' => $on . $job . $analyze], []];
    yield 'CodeQL in a job skipped on pull requests next to a reported job' => [
      ['audit.yml' => $on . $job . "      - uses: semgrep/semgrep@v1\n  codeql:\n    name: CodeQL\n    if: github.event_name != 'pull_request'\n    steps:\n" . $analyze],
      [],
    ];
    yield 'CodeQL in the second reported job' => [['audit.yml' => $on . $job . "      - uses: semgrep/semgrep@v1\n  codeql:\n    name: CodeQL\n    steps:\n" . $analyze], ['CodeQL']];
    yield 'CodeQL step skipped on pull requests' => [['audit.yml' => $on . $job . "      - if: github.event_name != 'pull_request'\n        uses: github/codeql-action/analyze@v4\n"], []];
    yield 'CodeQL step skipped on pull requests after its action' => [['audit.yml' => $on . $job . $analyze . "        if: \"github.event_name != 'pull_request'\"\n"], []];
    yield 'CodeQL step after a step skipped on pull requests' => [['audit.yml' => $on . $job . "      - if: github.event_name != 'pull_request'\n        run: echo\n" . $analyze], ['CodeQL']];
    yield 'CodeQL step after a step with a nested list' => [['audit.yml' => $on . $job . "      - uses: github/codeql-action/init@v4\n        with:\n          config: |\n            paths:\n              - js\n" . $analyze], ['CodeQL']];
    yield 'CodeQL in steps at the indentation of the steps key' => [['audit.yml' => $on . "jobs:\n  audit:\n    name: Audit\n    steps:\n    - uses: github/codeql-action/analyze@v4\n"], ['CodeQL']];
    yield 'CodeQL outside the steps' => [['audit.yml' => $on . $job . "      - run: echo\n    env:\n      uses: github/codeql-action/analyze@v4\n"], []];
    yield 'audit with CodeQL and Semgrep' => [['audit.yml' => $on . $job . $analyze . $semgrep], ['CodeQL', 'Semgrep OSS']];
    yield 'audit with Semgrep before CodeQL' => [['audit.yml' => $on . $job . $semgrep . $analyze], ['CodeQL', 'Semgrep OSS']];
    yield 'audit with Semgrep alone' => [['audit.yml' => $on . $job . $semgrep], ['Semgrep OSS']];
    yield 'Semgrep with a quoted category and a comment' => [['audit.yml' => $on . $job . str_replace('category: semgrep', "category: 'semgrep' # Tool.", $semgrep)], ['Semgrep OSS']];
    yield 'upload of another category' => [['audit.yml' => $on . $job . $analyze . str_replace('category: semgrep', 'category: semgrep-custom', $semgrep)], ['CodeQL']];
    yield 'upload of another category before Semgrep' => [['audit.yml' => $on . $job . str_replace('category: semgrep', 'category: scorecard', $semgrep) . $semgrep], ['Semgrep OSS']];
    yield 'Semgrep category on another action' => [['audit.yml' => $on . $job . str_replace('github/codeql-action/upload-sarif', 'acme/upload', $semgrep)], []];
    yield 'Semgrep step skipped on pull requests' => [['audit.yml' => $on . $job . $analyze . $semgrep . "        if: github.event_name != 'pull_request'\n"], ['CodeQL']];
    yield 'Semgrep step turned off' => [['audit.yml' => $on . $job . $analyze . $semgrep . "        if: false\n"], ['CodeQL']];
    yield 'Semgrep step turned off with an expression' => [['audit.yml' => $on . $job . $analyze . $semgrep . "        if: \${{ false }} # Off.\n"], ['CodeQL']];
    yield 'Semgrep step with another condition' => [['audit.yml' => $on . $job . $analyze . $semgrep . "        if: always() && env.SKIP != 'false'\n"], ['CodeQL', 'Semgrep OSS']];
    yield 'audit job turned off' => [['audit.yml' => $on . "jobs:\n  audit:\n    name: Audit\n    if: false\n    steps:\n" . $analyze . $semgrep], []];
    yield 'tools in 2 workflows' => [['test.yml' => $on . $job . $semgrep, 'audit.yml' => $on . $job . $analyze], ['Semgrep OSS', 'CodeQL']];
    yield 'the same tool in 2 workflows' => [['test.yml' => $on . $job . $analyze, 'audit.yml' => $on . $job . $analyze], ['CodeQL']];
    yield 'CodeQL after the jobs' => [['audit.yml' => $on . $job . "      - run: echo\nenv:\n  uses: github/codeql-action/analyze@v4\n"], []];
  }

  public function testCodeScanningToolsPrivate(): void {
    chdir(self::$sut);
    File::dump(self::$sut . '/.github/workflows/test.yml', "on:\n  pull_request:\njobs:\n  test:\n    name: Test\n    steps:\n      - uses: github/codeql-action/analyze@v4\n");

    $this->assertSame(['CodeQL'], RequiredChecks::codeScanningTools(FALSE, 'main'));
    $this->assertSame([], RequiredChecks::codeScanningTools(TRUE, 'main'));
  }

  /**
   * @param array<int, string> $headers
   * @param array{status: int, body: mixed, message: string} $expected
   */
  #[DataProvider('dataProviderGithubResponse')]
  public function testGithubResponse(array $headers, string $content, array $expected): void {
    $this->assertSame($expected, Client::parseResponse($headers, $content));
  }

  public static function dataProviderGithubResponse(): \Iterator {
    yield 'success' => [['HTTP/1.1 200 OK', 'Content-Type: application/json'], '{"id":1}', ['status' => 200, 'body' => ['id' => 1], 'message' => '']];
    yield 'empty body' => [['HTTP/2 204'], '', ['status' => 204, 'body' => NULL, 'message' => '']];
    yield 'redirect' => [['HTTP/1.1 301 Moved', 'Location: x', 'HTTP/1.1 404 Not Found'], '{"message":"Not Found"}', ['status' => 404, 'body' => ['message' => 'Not Found'], 'message' => 'Not Found']];
    yield 'errors' => [
      ['HTTP/1.1 422 Unprocessable'],
      '{"message":"Validation Failed","errors":[{"message":"name already exists"},{"code":"invalid"},"plain",{"field":"x"}]}',
      ['status' => 422, 'body' => ['message' => 'Validation Failed', 'errors' => [['message' => 'name already exists'], ['code' => 'invalid'], 'plain', ['field' => 'x']]], 'message' => 'Validation Failed: name already exists: invalid: plain'],
    ];
    yield 'no status' => [[], 'not json', ['status' => 0, 'body' => NULL, 'message' => '']];
  }

  /**
   * @param array{status: int, body: mixed, message: string} $response
   * @param array<int> $statuses
   */
  #[DataProvider('dataProviderGithubExpect')]
  public function testGithubExpect(array $response, array $statuses, ?string $expected_message, ?int $expected_code): void {
    if ($expected_message !== NULL) {
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessage($expected_message);
      $this->expectExceptionCode((int) $expected_code);
    }

    $this->assertSame($response['body'], Client::expect($response, 'Administration: write', $statuses));
  }

  public static function dataProviderGithubExpect(): \Iterator {
    yield 'expected status' => [['status' => 200, 'body' => ['a' => 1], 'message' => ''], [200], NULL, NULL];
    yield 'other expected status' => [['status' => 204, 'body' => NULL, 'message' => ''], [200, 204], NULL, NULL];
    yield 'dry run' => [['status' => Client::DRY_RUN, 'body' => NULL, 'message' => ''], [201], NULL, NULL];
    yield 'forbidden' => [['status' => 403, 'body' => NULL, 'message' => 'Resource not accessible'], [200], 'token lacks Administration: write', 4031];
    yield 'plan' => [['status' => 403, 'body' => NULL, 'message' => 'Upgrade to GitHub Pro or make this repository public'], [200], 'needs a public repository or a paid plan', 4030];
    yield 'plan in a validation error' => [['status' => 422, 'body' => NULL, 'message' => 'Requires GitHub Team'], [200], 'needs a public repository or a paid plan', 4030];
    yield 'other error' => [['status' => 422, 'body' => NULL, 'message' => 'Validation Failed'], [200], 'HTTP 422 Validation Failed', 0];
    yield 'no response' => [['status' => 0, 'body' => NULL, 'message' => 'Connection refused'], [200], 'Connection refused', 0];
  }

  #[DataProvider('dataProviderRepositoryError')]
  public function testRepositoryError(string $value, ?string $expected): void {
    $this->assertSame($expected, RepositoryName::error($value));
  }

  public static function dataProviderRepositoryError(): \Iterator {
    yield 'valid' => ['acme/widgets', NULL];
    yield 'empty' => ['  ', 'GitHub repository is required.'];
    yield 'no owner' => ['widgets', 'Invalid GitHub repository: "widgets". Use the owner/name form, such as drevops/eddy.'];
  }

  /**
   * @param array<string, mixed> $answers
   * @param array<string, mixed> $expected
   */
  #[DataProvider('dataProviderSettings')]
  public function testSettings(array $answers, array $expected): void {
    $this->assertSame($expected, GithubPrompts::settings($answers));
  }

  public static function dataProviderSettings(): \Iterator {
    yield 'existing repository' => [
      ['github_repository' => 'acme/widgets', 'github_create' => NULL, 'github_visibility' => NULL, 'github_settings' => ['general', 'labels'], 'github_labels_prune' => FALSE],
      ['repository' => 'acme/widgets', 'create' => FALSE, 'visibility' => NULL, 'settings' => ['general', 'labels'], 'labels_prune' => FALSE, 'branch_rename' => NULL],
    ];
    yield 'created private repository' => [
      ['github_repository' => 'acme/widgets', 'github_create' => TRUE, 'github_visibility' => 'private', 'github_settings' => [], 'github_labels_prune' => TRUE],
      ['repository' => 'acme/widgets', 'create' => TRUE, 'visibility' => 'private', 'settings' => [], 'labels_prune' => TRUE, 'branch_rename' => NULL],
    ];
  }

  public function testSettingsOptions(): void {
    $this->assertSame(['general', 'labels', 'security', 'immutable_releases', 'release_environment', 'tag_ruleset', 'version_branch_ruleset', 'branch_ruleset'], array_keys(GithubPrompts::options()));
    $this->assertSame(array_keys(GithubPrompts::options()), array_keys(GithubPrompts::hints()), 'Every setting has 1 hint, in the order of the options.');
  }

  /**
   * @param array<string, mixed> $state
   * @param array<int, array{string, array|null}> $expected_writes
   */
  #[DataProvider('dataProviderApplyGeneral')]
  public function testApplyGeneral(array $state, string $expected, array $expected_writes): void {
    $request = $this->fakeRequest(['PATCH repos/acme/widgets' => [200, []]]);

    $this->assertSame($expected, (new RepositorySettings(new Client($request), 'acme/widgets'))->applyGeneral($state));
    $this->assertSame($expected_writes, $this->writes());
  }

  public static function dataProviderApplyGeneral(): \Iterator {
    $applied = [
      'allow_merge_commit' => FALSE,
      'allow_squash_merge' => TRUE,
      'allow_rebase_merge' => TRUE,
      'squash_merge_commit_title' => 'PR_TITLE',
      'squash_merge_commit_message' => 'BLANK',
      'allow_auto_merge' => TRUE,
      'allow_update_branch' => TRUE,
      'delete_branch_on_merge' => TRUE,
      'has_issues' => TRUE,
      'has_wiki' => FALSE,
      'has_projects' => FALSE,
      'has_discussions' => FALSE,
    ];

    yield 'unchanged' => [$applied + ['description' => 'x'], 'unchanged', []];
    yield 'merge commits on' => [['allow_merge_commit' => TRUE] + $applied, 'updated allow_merge_commit', [['PATCH repos/acme/widgets', ['allow_merge_commit' => FALSE]]]];
    yield 'squash message only' => [
      ['squash_merge_commit_message' => 'PR_BODY'] + $applied,
      'updated squash_merge_commit_message, squash_merge_commit_title',
      [['PATCH repos/acme/widgets', ['squash_merge_commit_message' => 'BLANK', 'squash_merge_commit_title' => 'PR_TITLE']]],
    ];
    yield 'new repository' => [[], 'updated ' . implode(', ', array_keys($applied)), [['PATCH repos/acme/widgets', $applied]]];
  }

  /**
   * @param array<int, array<string, string>> $existing
   * @param array<int, array{string, array|null}> $expected_writes
   */
  #[DataProvider('dataProviderApplyLabels')]
  public function testApplyLabels(array $existing, bool $prune, string $expected, array $expected_writes): void {
    $responses = ['GET repos/acme/widgets/labels?per_page=100&page=1' => [200, $existing], 'POST repos/acme/widgets/labels' => [201, []]];

    foreach ($existing as $label) {
      $responses['PATCH repos/acme/widgets/labels/' . rawurlencode($label['name'])] = [200, []];
      $responses['DELETE repos/acme/widgets/labels/' . rawurlencode($label['name'])] = [204, NULL];
    }

    $request = $this->fakeRequest($responses);

    $this->assertSame($expected, (new RepositorySettings(new Client($request), 'acme/widgets'))->applyLabels($prune));
    $this->assertSame($expected_writes, $this->writes());
  }

  public static function dataProviderApplyLabels(): \Iterator {
    $all = [];

    foreach (RepositorySettings::labels() as $name => [$color, $description]) {
      $all[] = ['name' => $name, 'color' => strtolower($color), 'description' => $description];
    }

    $others = [['name' => 'bug', 'color' => 'd73a4a', 'description' => "Something isn't working"]];

    yield 'unchanged' => [$all, FALSE, '0 created, 0 updated, 12 unchanged', []];
    yield 'other labels kept' => [[...$all, ...$others], FALSE, '0 created, 0 updated, 12 unchanged', []];
    yield 'other labels pruned' => [[...$all, ...$others], TRUE, '0 created, 0 updated, 12 unchanged, 1 deleted', [['DELETE repos/acme/widgets/labels/bug', NULL]]];
    $dots = [['name' => '.', 'color' => 'd73a4a', 'description' => ''], ['name' => '..', 'color' => 'd73a4a', 'description' => '']];
    yield 'labels that a path cannot name kept' => [[...$all, ...$dots, ...$others], TRUE, '0 created, 0 updated, 12 unchanged, 1 deleted', [['DELETE repos/acme/widgets/labels/bug', NULL]]];
    yield 'nothing to prune' => [$all, TRUE, '0 created, 0 updated, 12 unchanged, 0 deleted', []];
    $created = array_map(static fn(string $name, array $label): array => ['POST repos/acme/widgets/labels', ['name' => $name, 'color' => $label[0], 'description' => $label[1]]], array_keys(RepositorySettings::labels()), RepositorySettings::labels());
    yield 'new repository' => [[], FALSE, '12 created, 0 updated, 0 unchanged', $created];
    yield 'different case and color' => [
      [['name' => 'automerge', 'color' => '000000', 'description' => 'Old'], ...array_slice($all, 1)],
      FALSE,
      '0 created, 1 updated, 11 unchanged',
      [['PATCH repos/acme/widgets/labels/automerge', ['new_name' => 'AUTOMERGE', 'color' => '934BF4', 'description' => 'Pull request has been approved and set to automerge']]],
    ];
    yield 'label with spaces' => [
      [...array_slice($all, 0, 4), ['name' => 'DO NOT MERGE', 'color' => 'd93f0b', 'description' => NULL], ...array_slice($all, 5)],
      FALSE,
      '0 created, 1 updated, 11 unchanged',
      [['PATCH repos/acme/widgets/labels/DO%20NOT%20MERGE', ['new_name' => 'DO NOT MERGE', 'color' => 'D93F0B', 'description' => 'Do not merge this pull request']]],
    ];
  }

  /**
   * @param array<string, mixed> $state
   * @param array<int, array{string, array|null}> $expected_writes
   */
  #[DataProvider('dataProviderApplySecretScanning')]
  public function testApplySecretScanning(array $state, ?string $expected, array $expected_writes): void {
    $request = $this->fakeRequest(['PATCH repos/acme/widgets' => [200, []]]);

    if ($expected === NULL) {
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessage('needs a public repository');
      $this->expectExceptionCode(4030);
    }

    try {
      $this->assertSame($expected, (new RepositorySettings(new Client($request), 'acme/widgets'))->applySecretScanning($state));
    }
    finally {
      $this->assertSame($expected_writes, $this->writes());
    }
  }

  public static function dataProviderApplySecretScanning(): \Iterator {
    $on = ['status' => 'enabled'];
    $off = ['status' => 'disabled'];

    yield 'unchanged' => [['security_and_analysis' => ['secret_scanning' => $on, 'secret_scanning_push_protection' => $on]], 'unchanged', []];
    yield 'push protection off' => [
      ['security_and_analysis' => ['secret_scanning' => $on, 'secret_scanning_push_protection' => $off]],
      'enabled secret_scanning_push_protection',
      [['PATCH repos/acme/widgets', ['security_and_analysis' => ['secret_scanning_push_protection' => $on]]]],
    ];
    yield 'no state' => [[], 'enabled secret_scanning, secret_scanning_push_protection', [['PATCH repos/acme/widgets', ['security_and_analysis' => ['secret_scanning' => $on, 'secret_scanning_push_protection' => $on]]]]];
    yield 'private' => [['private' => TRUE], NULL, []];
  }

  /**
   * @param array<string, array{int, mixed}> $responses
   * @param array<int, array{string, array|null}> $expected_writes
   */
  #[DataProvider('dataProviderApplyDependabotAlerts')]
  public function testApplyDependabotAlerts(array $responses, ?string $expected, array $expected_writes): void {
    $request = $this->fakeRequest($responses + ['PUT repos/acme/widgets/vulnerability-alerts' => [204, NULL]]);

    if ($expected === NULL) {
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessage('token lacks Administration: read');
    }

    try {
      $this->assertSame($expected, (new RepositorySettings(new Client($request), 'acme/widgets'))->applyDependabotAlerts());
    }
    finally {
      $this->assertSame($expected_writes, $this->writes());
    }
  }

  public static function dataProviderApplyDependabotAlerts(): \Iterator {
    yield 'on' => [['GET repos/acme/widgets/vulnerability-alerts' => [204, NULL]], 'unchanged', []];
    yield 'off' => [[], 'enabled', [['PUT repos/acme/widgets/vulnerability-alerts', NULL]]];
    yield 'forbidden' => [['GET repos/acme/widgets/vulnerability-alerts' => [403, ['message' => 'Forbidden']]], NULL, []];
  }

  /**
   * @param array<string, array{int, mixed}> $responses
   * @param array<int, array{string, array|null}> $expected_writes
   */
  #[DataProvider('dataProviderApplyVulnerabilityReporting')]
  public function testApplyVulnerabilityReporting(array $responses, bool $private, ?string $expected, array $expected_writes): void {
    $request = $this->fakeRequest($responses + ['PUT repos/acme/widgets/private-vulnerability-reporting' => [204, NULL]]);

    if ($expected === NULL) {
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessage('needs a public repository');
    }

    try {
      $this->assertSame($expected, (new RepositorySettings(new Client($request), 'acme/widgets'))->applyVulnerabilityReporting($private));
    }
    finally {
      $this->assertSame($expected_writes, $this->writes());
    }
  }

  public static function dataProviderApplyVulnerabilityReporting(): \Iterator {
    yield 'on' => [['GET repos/acme/widgets/private-vulnerability-reporting' => [200, ['enabled' => TRUE]]], FALSE, 'unchanged', []];
    yield 'off' => [['GET repos/acme/widgets/private-vulnerability-reporting' => [200, ['enabled' => FALSE]]], FALSE, 'enabled', [['PUT repos/acme/widgets/private-vulnerability-reporting', NULL]]];
    yield 'private' => [[], TRUE, NULL, []];
  }

  /**
   * @param array<int, array{string, array|null}> $expected_writes
   */
  #[DataProvider('dataProviderApplyWorkflowToken')]
  public function testApplyWorkflowToken(string $current, string $expected, array $expected_writes): void {
    $request = $this->fakeRequest([
      'GET repos/acme/widgets/actions/permissions/workflow' => [200, ['default_workflow_permissions' => $current, 'can_approve_pull_request_reviews' => FALSE]],
      'PUT repos/acme/widgets/actions/permissions/workflow' => [204, NULL],
    ]);

    $this->assertSame($expected, (new RepositorySettings(new Client($request), 'acme/widgets'))->applyWorkflowToken());
    $this->assertSame($expected_writes, $this->writes());
  }

  public static function dataProviderApplyWorkflowToken(): \Iterator {
    yield 'read-only' => ['read', 'unchanged', []];
    yield 'write' => ['write', 'set to read-only', [['PUT repos/acme/widgets/actions/permissions/workflow', ['default_workflow_permissions' => 'read']]]];
  }

  /**
   * @param array{int, mixed}|list<array{int, mixed}> $reads
   */
  #[DataProvider('dataProviderApplyImmutableReleases')]
  public function testApplyImmutableReleases(array $reads, ?string $expected, int $expected_puts): void {
    $request = $this->fakeRequest(['GET repos/acme/widgets/immutable-releases' => $reads, 'PUT repos/acme/widgets/immutable-releases' => [204, NULL]]);

    if ($expected === NULL) {
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessage('still disabled after 2 attempts');
    }

    try {
      $this->assertSame($expected, (new RepositorySettings(new Client($request), 'acme/widgets'))->applyImmutableReleases());
    }
    finally {
      $this->assertCount($expected_puts, $this->writes());
    }
  }

  public static function dataProviderApplyImmutableReleases(): \Iterator {
    $on = [200, ['enabled' => TRUE, 'enforced_by_owner' => FALSE]];
    $off = [200, ['enabled' => FALSE, 'enforced_by_owner' => FALSE]];

    yield 'on' => [$on, 'unchanged', 0];
    yield 'enforced by the owner' => [[200, ['enabled' => TRUE, 'enforced_by_owner' => TRUE]], 'unchanged (enforced by the owner)', 0];
    yield 'off' => [[$off, $on], 'enabled', 1];
    yield 'not found' => [[[404, ['message' => 'Not Found']], $on], 'enabled', 1];
    yield 'on after a retry' => [[$off, $off, $on], 'enabled', 2];
    yield 'still off' => [[$off, $off, $off], NULL, 2];
  }

  /**
   * @param array<string, mixed>|null $environment
   * @param array<string, mixed>|null $expected
   */
  #[DataProvider('dataProviderReleaseEnvironmentBody')]
  public function testReleaseEnvironmentBody(?array $environment, ?array $expected): void {
    $this->assertSame($expected, Environments::releaseBody($environment, 42));
  }

  public static function dataProviderReleaseEnvironmentBody(): \Iterator {
    $custom = ['protected_branches' => FALSE, 'custom_branch_policies' => TRUE];
    $reviewers = ['type' => 'required_reviewers', 'prevent_self_review' => TRUE, 'reviewers' => [['type' => 'Team', 'reviewer' => ['id' => 7, 'name' => 'core']]]];

    $user = ['deployment_branch_policy' => $custom, 'prevent_self_review' => FALSE, 'reviewers' => [['type' => 'User', 'id' => 42]], 'can_admins_bypass' => FALSE];
    $team = ['deployment_branch_policy' => $custom, 'prevent_self_review' => TRUE, 'reviewers' => [['type' => 'Team', 'id' => 7]], 'can_admins_bypass' => FALSE];

    yield 'missing' => [NULL, $user];
    yield 'no restriction' => [
      ['deployment_branch_policy' => NULL, 'protection_rules' => [['type' => 'wait_timer', 'wait_timer' => 5]]],
      ['deployment_branch_policy' => $custom, 'wait_timer' => 5, 'prevent_self_review' => FALSE, 'reviewers' => [['type' => 'User', 'id' => 42]], 'can_admins_bypass' => FALSE],
    ];
    yield 'protected branches with reviewers' => [['deployment_branch_policy' => ['protected_branches' => TRUE, 'custom_branch_policies' => FALSE], 'protection_rules' => [$reviewers], 'can_admins_bypass' => FALSE], $team];
    yield 'custom without reviewers' => [['deployment_branch_policy' => $custom, 'protection_rules' => [], 'can_admins_bypass' => FALSE], $user];
    yield 'custom with reviewers' => [['deployment_branch_policy' => $custom, 'protection_rules' => [$reviewers], 'can_admins_bypass' => FALSE], NULL];
    yield 'administrators bypass' => [['deployment_branch_policy' => $custom, 'protection_rules' => [$reviewers], 'can_admins_bypass' => TRUE], $team];
    yield 'bypass not reported' => [['deployment_branch_policy' => $custom, 'protection_rules' => [$reviewers]], $team];
  }

  /**
   * @param array<string, array{int, mixed}> $responses
   * @param array<int, array{string, array|null}> $expected_writes
   */
  #[DataProvider('dataProviderApplyReleaseEnvironment')]
  public function testApplyReleaseEnvironment(array $responses, string $expected, array $expected_writes): void {
    $path = 'repos/acme/widgets/environments/release';
    $request = $this->fakeRequest($responses + [
      'GET user' => [200, ['login' => 'jane', 'id' => 42]],
      'PUT ' . $path => [200, []],
      'GET ' . $path . '/deployment-branch-policies?per_page=100&page=1' => [200, ['branch_policies' => []]],
      'POST ' . $path . '/deployment-branch-policies' => [200, []],
      'DELETE ' . $path . '/deployment-branch-policies/4' => [204, NULL],
    ]);

    $this->assertSame($expected, (new Environments(new Client($request), 'acme/widgets'))->applyRelease('1.x'));
    $this->assertSame($expected_writes, $this->writes());
  }

  public static function dataProviderApplyReleaseEnvironment(): \Iterator {
    $path = 'repos/acme/widgets/environments/release';
    $custom = ['protected_branches' => FALSE, 'custom_branch_policies' => TRUE];
    $configured = [200, ['deployment_branch_policy' => $custom, 'protection_rules' => [['type' => 'required_reviewers', 'prevent_self_review' => FALSE, 'reviewers' => [['type' => 'User', 'reviewer' => ['id' => 42]]]]], 'can_admins_bypass' => FALSE]];
    $put = ['PUT ' . $path, ['deployment_branch_policy' => $custom, 'prevent_self_review' => FALSE, 'reviewers' => [['type' => 'User', 'id' => 42]], 'can_admins_bypass' => FALSE]];
    $posts = array_map(static fn(string $name): array => ['POST ' . $path . '/deployment-branch-policies', ['name' => $name, 'type' => 'branch']], ['[0-9].x', '[0-9][0-9].x', '[0-9][0-9][0-9].x']);
    $policies = 'GET ' . $path . '/deployment-branch-policies?per_page=100&page=1';

    yield 'missing' => [[], 'created release for [0-9].x, [0-9][0-9].x and [0-9][0-9][0-9].x with a required review', [$put, ...$posts]];
    yield 'configured' => [['GET ' . $path => $configured, $policies => [200, ['branch_policies' => [['name' => '[0-9].x', 'type' => 'branch'], ['name' => '[0-9][0-9].x', 'type' => 'branch'], ['name' => '[0-9][0-9][0-9].x', 'type' => 'branch']]]]], 'unchanged', []];
    yield 'default branch policy replaced' => [
      ['GET ' . $path => $configured, $policies => [200, ['branch_policies' => [['id' => 4, 'name' => '1.x', 'type' => 'branch']]]]],
      'updated release for [0-9].x, [0-9][0-9].x and [0-9][0-9][0-9].x with a required review, removing 1.x',
      [...$posts, ['DELETE ' . $path . '/deployment-branch-policies/4', NULL]],
    ];
    yield 'tag policy only' => [
      ['GET ' . $path => $configured, $policies => [200, ['branch_policies' => [['id' => 4, 'name' => '1.x', 'type' => 'tag']]]]],
      'updated release for [0-9].x, [0-9][0-9].x and [0-9][0-9][0-9].x with a required review, removing 1.x',
      [...$posts, ['DELETE ' . $path . '/deployment-branch-policies/4', NULL]],
    ];
    yield 'no restriction' => [['GET ' . $path => [200, ['deployment_branch_policy' => NULL, 'protection_rules' => []]]], 'updated release for [0-9].x, [0-9][0-9].x and [0-9][0-9][0-9].x with a required review', [$put, ...$posts]];
  }

  public function testApplyReleaseEnvironmentForbidden(): void {
    $request = $this->fakeRequest(['GET repos/acme/widgets/environments/release' => [403, ['message' => 'Forbidden']]]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('token lacks Actions: read');

    (new Environments(new Client($request), 'acme/widgets'))->applyRelease('1.x');
  }

  public function testApplyReleaseEnvironmentWithoutPlan(): void {
    $path = 'repos/acme/widgets/environments/release';
    $request = $this->fakeRequest([
      'GET user' => [200, ['login' => 'jane', 'id' => 42]],
      'PUT ' . $path => [422, ['message' => 'Failed to create the environment protection rule. Please upgrade to GitHub Pro or make this repository public.']],
    ]);

    try {
      (new Environments(new Client($request), 'acme/widgets'))->applyRelease('1.x');
      $this->fail('A plan without environments must skip the setting.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('needs a public repository or a paid plan', $exception->getMessage());
      $this->assertSame(Client::SKIPPED, $exception->getCode());
    }
  }

  /**
   * @param array<string, mixed>|null $environment
   * @param array<string, mixed> $expected
   */
  #[DataProvider('dataProviderEnvironmentRules')]
  public function testEnvironmentRules(?array $environment, array $expected): void {
    $this->assertSame($expected, Environments::rules($environment));
  }

  public static function dataProviderEnvironmentRules(): \Iterator {
    yield 'missing' => [NULL, []];
    yield 'no rules' => [['protection_rules' => []], []];
    yield 'wait timer' => [['protection_rules' => [['type' => 'wait_timer', 'wait_timer' => 5]]], ['wait_timer' => 5]];
    yield 'reviewers' => [
      ['protection_rules' => [['type' => 'required_reviewers', 'prevent_self_review' => TRUE, 'reviewers' => [['type' => 'Team', 'reviewer' => ['id' => 7]], ['type' => 'User', 'reviewer' => ['id' => 42]]]]]],
      ['prevent_self_review' => TRUE, 'reviewers' => [['type' => 'Team', 'id' => 7], ['type' => 'User', 'id' => 42]]],
    ];
    yield 'reviewers without self review flag' => [['protection_rules' => [['type' => 'required_reviewers', 'reviewers' => []]]], ['prevent_self_review' => FALSE, 'reviewers' => []]];
    yield 'branch policy rule ignored' => [['protection_rules' => [['type' => 'branch_policy']]], []];
  }

  /**
   * @param array<string, mixed>|null $environment
   * @param array<string, mixed>|null $expected
   */
  #[DataProvider('dataProviderCanaryEnvironmentBody')]
  public function testCanaryEnvironmentBody(?array $environment, ?array $expected): void {
    $this->assertSame($expected, Environments::canaryBody($environment));
  }

  public static function dataProviderCanaryEnvironmentBody(): \Iterator {
    $custom = ['protected_branches' => FALSE, 'custom_branch_policies' => TRUE];
    $reviewers = ['type' => 'required_reviewers', 'prevent_self_review' => FALSE, 'reviewers' => [['type' => 'User', 'reviewer' => ['id' => 42]]]];

    yield 'missing' => [NULL, ['deployment_branch_policy' => $custom]];
    yield 'custom branches' => [['deployment_branch_policy' => $custom, 'protection_rules' => []], NULL];
    yield 'protected branches' => [['deployment_branch_policy' => ['protected_branches' => TRUE, 'custom_branch_policies' => FALSE], 'protection_rules' => []], ['deployment_branch_policy' => $custom]];
    yield 'no restriction' => [['deployment_branch_policy' => NULL, 'protection_rules' => []], ['deployment_branch_policy' => $custom]];
    yield 'no restriction with rules' => [
      ['deployment_branch_policy' => NULL, 'protection_rules' => [['type' => 'wait_timer', 'wait_timer' => 5], $reviewers], 'can_admins_bypass' => FALSE],
      ['deployment_branch_policy' => $custom, 'wait_timer' => 5, 'prevent_self_review' => FALSE, 'reviewers' => [['type' => 'User', 'id' => 42]], 'can_admins_bypass' => FALSE],
    ];
    yield 'no restriction with administrator bypass' => [['deployment_branch_policy' => NULL, 'protection_rules' => [], 'can_admins_bypass' => TRUE], ['deployment_branch_policy' => $custom, 'can_admins_bypass' => TRUE]];
  }

  /**
   * @param array<string, array{int, mixed}> $responses
   * @param array<int, array{string, array|null}> $expected_writes
   */
  #[DataProvider('dataProviderApplyCanaryEnvironment')]
  public function testApplyCanaryEnvironment(array $responses, string $expected, array $expected_writes, string $default_branch = '1.x'): void {
    $path = 'repos/acme/widgets/environments/canary';
    $request = $this->fakeRequest($responses + [
      'PUT ' . $path => [200, []],
      'GET ' . $path . '/deployment-branch-policies?per_page=100&page=1' => [200, ['branch_policies' => []]],
      'POST ' . $path . '/deployment-branch-policies' => [200, []],
      'DELETE ' . $path . '/deployment-branch-policies/3' => [204, NULL],
      'DELETE ' . $path . '/deployment-branch-policies/4' => [204, NULL],
    ]);

    $this->assertSame($expected, (new Environments(new Client($request), 'acme/widgets'))->applyCanary($default_branch));
    $this->assertSame($expected_writes, $this->writes());
  }

  public static function dataProviderApplyCanaryEnvironment(): \Iterator {
    $path = 'repos/acme/widgets/environments/canary';
    $custom = ['protected_branches' => FALSE, 'custom_branch_policies' => TRUE];
    $put = ['PUT ' . $path, ['deployment_branch_policy' => $custom]];
    $posts = array_map(static fn(string $name): array => ['POST ' . $path . '/deployment-branch-policies', ['name' => $name, 'type' => 'branch']], ['[0-9].x', '[0-9][0-9].x', '[0-9][0-9][0-9].x']);
    $post_main = ['POST ' . $path . '/deployment-branch-policies', ['name' => 'main', 'type' => 'branch']];
    $policies = 'GET ' . $path . '/deployment-branch-policies?per_page=100&page=1';
    $configured = ['GET ' . $path => [200, ['deployment_branch_policy' => $custom, 'protection_rules' => []]]];
    $reviewers = ['type' => 'required_reviewers', 'prevent_self_review' => TRUE, 'reviewers' => [['type' => 'User', 'reviewer' => ['id' => 42]]]];

    yield 'missing' => [[], 'created canary for [0-9].x, [0-9][0-9].x and [0-9][0-9][0-9].x', [$put, ...$posts]];
    yield 'configured' => [$configured + [$policies => [200, ['branch_policies' => [['name' => '[0-9].x', 'type' => 'branch'], ['name' => '[0-9][0-9].x', 'type' => 'branch'], ['name' => '[0-9][0-9][0-9].x', 'type' => 'branch']]]]], 'unchanged', []];
    yield 'default branch policy replaced' => [
      $configured + [$policies => [200, ['branch_policies' => [['id' => 4, 'name' => '1.x', 'type' => 'branch']]]]],
      'updated canary for [0-9].x, [0-9][0-9].x and [0-9][0-9][0-9].x, removing 1.x',
      [...$posts, ['DELETE ' . $path . '/deployment-branch-policies/4', NULL]],
    ];
    yield 'other branch only' => [
      $configured + [$policies => [200, ['branch_policies' => [['id' => 3, 'name' => 'develop', 'type' => 'branch']]]]],
      'updated canary for [0-9].x, [0-9][0-9].x and [0-9][0-9][0-9].x, removing develop',
      [...$posts, ['DELETE ' . $path . '/deployment-branch-policies/3', NULL]],
    ];
    yield 'other policies beside the major branches' => [
      $configured + [$policies => [200, ['branch_policies' => [['id' => 1, 'name' => '[0-9].x', 'type' => 'branch'], ['id' => 2, 'name' => '[0-9][0-9].x', 'type' => 'branch'], ['id' => 5, 'name' => '[0-9][0-9][0-9].x', 'type' => 'branch'], ['id' => 3, 'name' => 'refs/pull/*/merge', 'type' => 'branch'], ['id' => 4, 'name' => '1.x', 'type' => 'tag']]]]],
      'updated canary for [0-9].x, [0-9][0-9].x and [0-9][0-9][0-9].x, removing refs/pull/*/merge and 1.x',
      [['DELETE ' . $path . '/deployment-branch-policies/3', NULL], ['DELETE ' . $path . '/deployment-branch-policies/4', NULL]],
    ];
    yield 'protected branches replaced' => [['GET ' . $path => [200, ['deployment_branch_policy' => ['protected_branches' => TRUE, 'custom_branch_policies' => FALSE], 'protection_rules' => []]]], 'updated canary for [0-9].x, [0-9][0-9].x and [0-9][0-9][0-9].x', [$put, ...$posts]];
    yield 'created on first deployment' => [['GET ' . $path => [200, ['deployment_branch_policy' => NULL, 'protection_rules' => []]]], 'updated canary for [0-9].x, [0-9][0-9].x and [0-9][0-9][0-9].x', [$put, ...$posts]];
    yield 'reviewers kept' => [
      ['GET ' . $path => [200, ['deployment_branch_policy' => NULL, 'protection_rules' => [$reviewers], 'can_admins_bypass' => FALSE]]],
      'updated canary for [0-9].x, [0-9][0-9].x and [0-9][0-9][0-9].x',
      [['PUT ' . $path, ['deployment_branch_policy' => $custom, 'prevent_self_review' => TRUE, 'reviewers' => [['type' => 'User', 'id' => 42]], 'can_admins_bypass' => FALSE]], ...$posts],
    ];
    yield 'default branch outside the pattern' => [[], 'created canary for main, [0-9].x, [0-9][0-9].x and [0-9][0-9][0-9].x', [$put, $post_main, ...$posts], 'main'];
    yield 'default branch outside the pattern kept' => [
      $configured + [$policies => [200, ['branch_policies' => [['id' => 1, 'name' => 'main', 'type' => 'branch']]]]],
      'updated canary for main, [0-9].x, [0-9][0-9].x and [0-9][0-9][0-9].x',
      $posts,
      'main',
    ];
  }

  public function testApplyCanaryEnvironmentKeepsOldPolicyOnFailedCreate(): void {
    $path = 'repos/acme/widgets/environments/canary';
    $request = $this->fakeRequest([
      'GET ' . $path => [200, ['deployment_branch_policy' => ['protected_branches' => FALSE, 'custom_branch_policies' => TRUE], 'protection_rules' => []]],
      'GET ' . $path . '/deployment-branch-policies?per_page=100&page=1' => [200, ['branch_policies' => [['id' => 4, 'name' => '1.x', 'type' => 'branch']]]],
      'POST ' . $path . '/deployment-branch-policies' => [500, ['message' => 'Server error']],
    ]);

    try {
      (new Environments(new Client($request), 'acme/widgets'))->applyCanary('1.x');
      $this->fail('A failed create must stop the setting.');
    }
    catch (\RuntimeException) {
      $this->assertSame([['POST ' . $path . '/deployment-branch-policies', ['name' => '[0-9].x', 'type' => 'branch']]], $this->writes(), 'The 1.x policy stays until its replacements exist.');
    }
  }

  /**
   * @param list<string> $expected
   */
  #[DataProvider('dataProviderEnvironmentBranches')]
  public function testEnvironmentBranches(string $default_branch, array $expected, bool $major_branches = TRUE): void {
    $this->assertSame($expected, Environments::branches($default_branch, $major_branches));
  }

  public static function dataProviderEnvironmentBranches(): \Iterator {
    yield 'major branch' => ['1.x', ['[0-9].x', '[0-9][0-9].x', '[0-9][0-9][0-9].x']];
    yield 'major branch with 2 digits' => ['10.x', ['[0-9].x', '[0-9][0-9].x', '[0-9][0-9][0-9].x']];
    yield 'main' => ['main', ['main', '[0-9].x', '[0-9][0-9].x', '[0-9][0-9][0-9].x']];
    yield 'major branch below a directory' => ['release/2.x', ['release/2.x', '[0-9].x', '[0-9][0-9].x', '[0-9][0-9][0-9].x']];
    yield 'legacy Drupal branch' => ['7.x-1.x', ['7.x-1.x', '[0-9].x', '[0-9][0-9].x', '[0-9][0-9][0-9].x']];
    yield 'letters before .x' => ['1feature.x', ['1feature.x', '[0-9].x', '[0-9][0-9].x', '[0-9][0-9][0-9].x']];
    yield 'major branch with 3 digits' => ['100.x', ['[0-9].x', '[0-9][0-9].x', '[0-9][0-9][0-9].x']];
    yield 'main without the major branches' => ['main', ['main'], FALSE];
    yield 'major branch without the others' => ['2.x', ['2.x'], FALSE];
  }

  public function testApplyCanaryEnvironmentForbidden(): void {
    $request = $this->fakeRequest(['GET repos/acme/widgets/environments/canary' => [403, ['message' => 'Forbidden']]]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('token lacks Actions: read');

    (new Environments(new Client($request), 'acme/widgets'))->applyCanary('1.x');
  }

  /**
   * @param list<string> $environments
   * @param list<string> $repository
   * @param list<string> $release
   * @param list<string> $canary
   */
  #[DataProvider('dataProviderApplyDeploySecrets')]
  public function testApplyDeploySecrets(array $environments, array $repository, array $release, array $canary, string $expected): void {
    $path = 'repos/acme/widgets';
    $secrets = static fn(array $names): array => [200, ['total_count' => count($names), 'secrets' => array_map(static fn(string $name): array => ['name' => $name], $names)]];
    $request = $this->fakeRequest([
      'GET ' . $path . '/environments?per_page=100&page=1' => [200, ['total_count' => count($environments), 'environments' => array_map(static fn(string $name): array => ['name' => $name], $environments)]],
      'GET ' . $path . '/actions/secrets?per_page=100&page=1' => $secrets($repository),
      'GET ' . $path . '/environments/release/secrets?per_page=100&page=1' => $secrets($release),
      'GET ' . $path . '/environments/canary/secrets?per_page=100&page=1' => $secrets($canary),
    ]);

    $this->assertSame($expected, (new Environments(new Client($request), 'acme/widgets'))->applyDeploySecrets());
    $this->assertSame([], $this->writes());
  }

  public static function dataProviderApplyDeploySecrets(): \Iterator {
    $both = ['release', 'canary'];
    $all = ['DEPLOY_SSH_KEY', 'DEPLOY_REMOTE', 'DEPLOY_USER_NAME', 'DEPLOY_USER_EMAIL'];

    yield 'no environments' => [[], $all, [], [], 'stay in the repository, which has no release and canary environments'];
    yield 'release only' => [['release', 'github-pages'], [], [], [], 'stay in the repository, which has no release and canary environments'];
    yield 'moved' => [$both, ['CODECOV_TOKEN'], $all, $all, 'unchanged'];
    yield 'in the repository' => [$both, ['CODECOV_TOKEN', ...$all], [], [], 'move DEPLOY_SSH_KEY, DEPLOY_REMOTE, DEPLOY_USER_NAME and DEPLOY_USER_EMAIL into release and canary, then delete them from the repository'];
    yield 'some in the repository' => [$both, ['DEPLOY_REMOTE', 'DEPLOY_SSH_KEY'], $all, $all, 'move DEPLOY_SSH_KEY and DEPLOY_REMOTE into release and canary, then delete them from the repository'];
    yield 'in the repository and missing from an environment' => [
      $both,
      ['DEPLOY_SSH_KEY'],
      ['DEPLOY_REMOTE', 'DEPLOY_USER_NAME', 'DEPLOY_USER_EMAIL'],
      [],
      'move DEPLOY_SSH_KEY into release and canary, then delete them from the repository; add DEPLOY_REMOTE, DEPLOY_USER_NAME and DEPLOY_USER_EMAIL to canary',
    ];
    yield 'in the repository and missing from both' => [$both, ['DEPLOY_SSH_KEY'], [], [], 'move DEPLOY_SSH_KEY into release and canary, then delete them from the repository; add DEPLOY_REMOTE, DEPLOY_USER_NAME and DEPLOY_USER_EMAIL to release and canary'];
    yield 'names in another case' => [['Release', 'CANARY'], [], $all, $all, 'unchanged'];
    yield 'none set' => [$both, [], [], [], 'add DEPLOY_SSH_KEY, DEPLOY_REMOTE, DEPLOY_USER_NAME and DEPLOY_USER_EMAIL to release and canary'];
    yield 'canary missing some' => [$both, [], $all, ['DEPLOY_SSH_KEY', 'DEPLOY_USER_NAME'], 'add DEPLOY_REMOTE and DEPLOY_USER_EMAIL to canary'];
    yield 'each missing others' => [$both, [], ['DEPLOY_REMOTE', 'DEPLOY_USER_NAME', 'DEPLOY_USER_EMAIL'], ['DEPLOY_SSH_KEY', 'DEPLOY_USER_NAME', 'DEPLOY_USER_EMAIL'], 'add DEPLOY_SSH_KEY to release; add DEPLOY_REMOTE to canary'];
    yield 'proceed secret' => [$both, ['DEPLOY_PROCEED'], $all, $all, 'move DEPLOY_PROCEED into a repository variable, then delete the secret'];
    yield 'proceed secret and deploy secrets in the repository' => [$both, ['DEPLOY_PROCEED', ...$all], $all, $all, 'move DEPLOY_SSH_KEY, DEPLOY_REMOTE, DEPLOY_USER_NAME and DEPLOY_USER_EMAIL into release and canary, then delete them from the repository; move DEPLOY_PROCEED into a repository variable, then delete the secret'];
    yield 'proceed secret and missing secrets' => [$both, ['DEPLOY_PROCEED'], [], [], 'add DEPLOY_SSH_KEY, DEPLOY_REMOTE, DEPLOY_USER_NAME and DEPLOY_USER_EMAIL to release and canary; move DEPLOY_PROCEED into a repository variable, then delete the secret'];
    yield 'proceed secret without environments' => [[], ['DEPLOY_PROCEED', ...$all], [], [], 'stay in the repository, which has no release and canary environments; move DEPLOY_PROCEED into a repository variable, then delete the secret'];
    yield 'proceed secret in an environment' => [$both, [], [...$all, 'DEPLOY_PROCEED'], $all, 'unchanged'];
  }

  /**
   * @param array<string, array{int, mixed}> $responses
   */
  #[DataProvider('dataProviderApplyDeploySecretsForbidden')]
  public function testApplyDeploySecretsForbidden(array $responses, string $expected): void {
    $path = 'repos/acme/widgets';
    $request = $this->fakeRequest($responses + [
      'GET ' . $path . '/environments?per_page=100&page=1' => [200, ['total_count' => 2, 'environments' => [['name' => 'release'], ['name' => 'canary']]]],
      'GET ' . $path . '/actions/secrets?per_page=100&page=1' => [200, ['total_count' => 0, 'secrets' => []]],
    ]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage($expected);

    (new Environments(new Client($request), 'acme/widgets'))->applyDeploySecrets();
  }

  public static function dataProviderApplyDeploySecretsForbidden(): \Iterator {
    $forbidden = [403, ['message' => 'Resource not accessible by personal access token']];

    yield 'environments' => [['GET repos/acme/widgets/environments?per_page=100&page=1' => $forbidden], 'token lacks Actions: read'];
    yield 'repository secrets' => [['GET repos/acme/widgets/actions/secrets?per_page=100&page=1' => $forbidden], 'token lacks Secrets: read'];
    yield 'repository secrets without environments' => [
      [
        'GET repos/acme/widgets/environments?per_page=100&page=1' => [200, ['total_count' => 0, 'environments' => []]],
        'GET repos/acme/widgets/actions/secrets?per_page=100&page=1' => $forbidden,
      ],
      'token lacks Secrets: read',
    ];
    yield 'environment secrets' => [['GET repos/acme/widgets/environments/release/secrets?per_page=100&page=1' => $forbidden], 'token lacks Environments: read'];
  }

  /**
   * @param array<string, array{int, mixed}> $responses
   * @param list<string> $expected_plan
   */
  #[DataProvider('dataProviderCodecovApply')]
  public function testCodecovApply(array $responses, string $expected, array $expected_plan): void {
    $plan = new Plan();

    $this->assertSame($expected, (new Codecov(new Client($this->fakeRequest($responses)), 'acme/widgets', $plan))->apply());
    $this->assertSame($expected_plan, $plan->lines());
    $this->assertSame([], $this->writes());
  }

  public static function dataProviderCodecovApply(): \Iterator {
    $path = 'repos/acme/widgets';
    $variable = 'GET ' . $path . '/actions/variables/CODECOV_ENABLED';
    $repository = 'GET ' . $path . '/actions/secrets?per_page=100&page=1';
    $secrets = static fn(array $names): array => [200, ['total_count' => count($names), 'secrets' => array_map(static fn(string $name): array => ['name' => $name], $names)]];
    $add = 'set the CODECOV_ENABLED repository variable to 1 after you add the repository on Codecov; CI skips the upload until then';
    $off = 'off; to upload coverage, add the repository on Codecov, add the CODECOV_TOKEN secret and set the CODECOV_ENABLED repository variable to 1';

    yield 'enabled' => [[$variable => [200, ['name' => 'CODECOV_ENABLED', 'value' => '1']]], 'unchanged', []];
    yield 'set to another value' => [[$variable => [200, ['name' => 'CODECOV_ENABLED', 'value' => '0']]], 'off, since CODECOV_ENABLED is 0; set it to 1 to upload coverage', ['VARIABLE CODECOV_ENABLED KEEP 0']];
    yield 'token' => [[$repository => $secrets(['DEPLOY_REMOTE', 'CODECOV_TOKEN'])], $add, ['VARIABLE CODECOV_ENABLED ADD repository']];
    yield 'no token' => [[$repository => $secrets(['DEPLOY_REMOTE'])], $off, []];
    yield 'unreadable secrets' => [[$repository => [403, ['message' => 'Resource not accessible by personal access token']]], $off, []];
    yield 'secrets hidden from a token without administrator access' => [[$repository => [404, ['message' => 'Not Found']]], $off, []];

    $organization = 'GET ' . $path . '/actions/organization-secrets?per_page=100&page=1';
    $organization_variables = 'GET ' . $path . '/actions/organization-variables?per_page=30&page=';
    $variables = static fn(array $values): array => [200, ['total_count' => count($values), 'variables' => array_map(static fn(string $name, string $value): array => ['name' => $name, 'value' => $value], array_keys($values), $values)]];
    $others = [];

    foreach (range(1, 30) as $index) {
      $others['OTHER_' . $index] = '1';
    }

    $personal = [422, ['message' => 'Validation Failed']];
    $organization_token = [$repository => $secrets([]), $organization => $secrets(['NPM_TOKEN', 'CODECOV_TOKEN'])];
    $organization_off = 'off, since the CODECOV_ENABLED organization variable is 0; to upload coverage, set the CODECOV_ENABLED repository variable to 1, which overrides it';

    yield 'organization token' => [$organization_token, $add, ['VARIABLE CODECOV_ENABLED ADD repository']];
    yield 'organization token and no organization variable' => [$organization_token + [$organization_variables . '1' => $variables(['OTHER' => '1'])], $add, ['VARIABLE CODECOV_ENABLED ADD repository']];
    yield 'no token in the repository or the organization' => [[$repository => $secrets([]), $organization => $secrets(['NPM_TOKEN'])], $off, []];
    yield 'unreadable organization secrets' => [[$repository => $secrets([]), $organization => [403, ['message' => 'Resource not accessible by personal access token']]], $off, []];
    yield 'enabled in the organization' => [$organization_token + [$organization_variables . '1' => $variables(['CODECOV_ENABLED' => '1'])], 'unchanged', []];
    yield 'enabled on the second page of the organization' => [$organization_token + [$organization_variables . '1' => $variables($others), $organization_variables . '2' => $variables(['CODECOV_ENABLED' => '1'])], 'unchanged', []];
    yield 'set to another value in the organization' => [$organization_token + [$organization_variables . '1' => $variables(['CODECOV_ENABLED' => '0'])], $organization_off, ['VARIABLE CODECOV_ENABLED KEEP 0']];
    yield 'repository variable overrides the organization' => [[$variable => [200, ['name' => 'CODECOV_ENABLED', 'value' => '0']], $organization_variables . '1' => $variables(['CODECOV_ENABLED' => '1'])], 'off, since CODECOV_ENABLED is 0; set it to 1 to upload coverage', ['VARIABLE CODECOV_ENABLED KEEP 0']];
    yield 'token of a personal account' => [[$repository => $secrets(['CODECOV_TOKEN']), $organization => $personal, $organization_variables . '1' => $personal], $add, ['VARIABLE CODECOV_ENABLED ADD repository']];
    yield 'no token of a personal account' => [[$repository => $secrets([]), $organization => $personal, $organization_variables . '1' => $personal], $off, []];
  }

  /**
   * @param array<string, array{int, mixed}> $responses
   */
  #[DataProvider('dataProviderCodecovApplyRateLimited')]
  public function testCodecovApplyRateLimited(array $responses): void {
    $request = $this->fakeRequest($responses);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('rate limited (HTTP 403 API rate limit exceeded), so run the setup again later');

    (new Codecov(new Client($request), 'acme/widgets'))->apply();
  }

  public static function dataProviderCodecovApplyRateLimited(): \Iterator {
    $path = 'GET repos/acme/widgets/actions';
    $limited = [403, ['message' => 'API rate limit exceeded']];

    yield 'repository secrets' => [[$path . '/secrets?per_page=100&page=1' => $limited]];
    yield 'organization secrets' => [[$path . '/secrets?per_page=100&page=1' => [200, ['secrets' => []]], $path . '/organization-secrets?per_page=100&page=1' => $limited]];
    yield 'organization variables' => [[$path . '/organization-variables?per_page=30&page=1' => $limited]];
  }

  #[DataProvider('dataProviderCodecovApplyForbidden')]
  public function testCodecovApplyForbidden(string $path): void {
    $request = $this->fakeRequest(['GET repos/acme/widgets/actions/' . $path => [403, ['message' => 'Resource not accessible by personal access token']]]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionCode(Client::FORBIDDEN);
    $this->expectExceptionMessage('token lacks Variables: read');

    (new Codecov(new Client($request), 'acme/widgets'))->apply();
  }

  public static function dataProviderCodecovApplyForbidden(): \Iterator {
    yield 'repository variable' => ['variables/CODECOV_ENABLED'];
    yield 'organization variables' => ['organization-variables?per_page=30&page=1'];
  }

  #[DataProvider('dataProviderCodecovIsGated')]
  public function testCodecovIsGated(?string $workflow, bool $expected): void {
    chdir(self::$sut);

    if ($workflow !== NULL) {
      File::dump(self::$sut . '/' . Codecov::WORKFLOW, $workflow);
    }

    $this->assertSame($expected, Codecov::isGated());
  }

  public static function dataProviderCodecovIsGated(): \Iterator {
    yield 'no workflow' => [NULL, FALSE];
    yield 'upload without the variable' => ["      - name: Upload coverage report to Codecov\n        if: \${{ env.CODECOV_TOKEN != '' }}\n", FALSE];
    yield 'upload gated on the variable' => ["      - name: Upload coverage report to Codecov\n        if: \${{ env.CODECOV_TOKEN != '' && vars.CODECOV_ENABLED == '1' }}\n", TRUE];
  }

  public function testCodecovIsGatedInTestWorkflow(): void {
    chdir(self::rootDir());

    $this->assertTrue(Codecov::isGated(), sprintf('%s must gate the Codecov upload on the %s variable.', Codecov::WORKFLOW, Codecov::VARIABLE));
  }

  /**
   * @param array{body: array<string, mixed>, rule_types: list<string>, actor_ids: list<int>, managed_parameters: array<string, list<string>>, merged_lists: array<string, array{string, string}>} $ruleset
   * @param array<int, array<string, mixed>> $list
   * @param array<string, mixed>|null $existing
   * @param array<int, array{string, array|null}> $expected_writes
   */
  #[DataProvider('dataProviderApplyRuleset')]
  public function testApplyRuleset(array $ruleset, array $list, ?array $existing, string $expected, array $expected_writes): void {
    $request = $this->fakeRequest([
      'GET repos/acme/widgets/rulesets?includes_parents=false&per_page=100&page=1' => [200, $list],
      'GET repos/acme/widgets/rulesets/9' => [200, $existing],
      'POST repos/acme/widgets/rulesets' => [201, []],
      'PUT repos/acme/widgets/rulesets/9' => [200, []],
    ]);

    $this->assertSame($expected, (new Rulesets(new Client($request), 'acme/widgets'))->apply($ruleset));
    $this->assertSame($expected_writes, $this->writes());
  }

  public static function dataProviderApplyRuleset(): \Iterator {
    $branch = Rulesets::branch(['Lint', 'Test']);
    $tags = Rulesets::tag();
    $listed = [['id' => 3, 'name' => 'default-branch', 'target' => 'branch', 'source_type' => 'Organization'], ['id' => 4, 'name' => 'tags', 'target' => 'branch', 'source_type' => 'Repository'], ['id' => 9, 'name' => 'default-branch', 'target' => 'branch', 'source_type' => 'Repository']];
    $foreign_rule = ['type' => 'required_linear_history'];
    $foreign_actor = ['actor_id' => 11, 'actor_type' => 'Team', 'bypass_mode' => 'always'];
    $current = ['id' => 9, 'source' => 'acme/widgets', 'created_at' => 'x'] + $branch['body'];

    yield 'created' => [$branch, [], NULL, 'created default-branch with 2 required checks: Lint; Test', [['POST repos/acme/widgets/rulesets', $branch['body']]]];
    yield 'created tags' => [$tags, $listed, NULL, 'created tags', [['POST repos/acme/widgets/rulesets', $tags['body']]]];
    $version = Rulesets::versionBranch();
    yield 'created version branches' => [$version, $listed, NULL, 'created version-branches', [['POST repos/acme/widgets/rulesets', $version['body']]]];
    yield 'unchanged' => [$branch, $listed, $current, 'unchanged', []];
    yield 'unchanged in another key order' => [$branch, $listed, array_reverse($current, TRUE), 'unchanged', []];
    yield 'foreign rule and actor kept' => [
      $branch,
      $listed,
      ['rules' => [['type' => 'deletion'], $foreign_rule], 'bypass_actors' => [Rulesets::roleActor(5), $foreign_actor]] + $current,
      'updated default-branch with 2 required checks: Lint; Test',
      [['PUT repos/acme/widgets/rulesets/9', array_replace($branch['body'], ['rules' => [...$branch['body']['rules'], $foreign_rule], 'bypass_actors' => [...$branch['body']['bypass_actors'], $foreign_actor]])]],
    ];
    yield 'major branches added to a default branch only ruleset' => [
      $branch,
      $listed,
      ['conditions' => ['ref_name' => ['include' => ['~DEFAULT_BRANCH'], 'exclude' => []]]] + $current,
      'updated default-branch with 2 required checks: Lint; Test',
      [['PUT repos/acme/widgets/rulesets/9', $branch['body']]],
    ];
    yield 'checks replaced' => [
      $branch,
      $listed,
      ['rules' => [['type' => 'required_status_checks', 'parameters' => ['required_status_checks' => [['context' => 'Old', 'integration_id' => Rulesets::ACTIONS_APP_ID]]]]]] + $current,
      'updated default-branch with 2 required checks: Lint; Test',
      [['PUT repos/acme/widgets/rulesets/9', $branch['body']]],
    ];
    $lenient = $branch['body'];
    $lenient['rules'][3]['parameters']['strict_required_status_checks_policy'] = FALSE;
    yield 'up to date requirement turned on' => [$branch, $listed, ['rules' => $lenient['rules']] + $current, 'updated default-branch with 2 required checks: Lint; Test', [['PUT repos/acme/widgets/rulesets/9', $branch['body']]]];
    $reviewed = ['required_approving_review_count' => 1, 'dismiss_stale_reviews_on_push' => TRUE, 'require_code_owner_review' => TRUE, 'require_last_push_approval' => TRUE, 'required_review_thread_resolution' => TRUE, 'allowed_merge_methods' => ['squash']];
    $reviewed_rules = $branch['body']['rules'];
    $reviewed_rules[2]['parameters'] = $reviewed;
    $undismissed_rules = $branch['body']['rules'];
    $undismissed_rules[2]['parameters']['dismiss_stale_reviews_on_push'] = FALSE;
    yield 'stale review dismissal kept off' => [$branch, $listed, ['rules' => $undismissed_rules] + $current, 'unchanged', []];
    yield 'pull request parameters kept' => [$branch, $listed, ['rules' => $reviewed_rules] + $current, 'unchanged', []];
    $unowned_rules = $reviewed_rules;
    $unowned_rules[2]['parameters']['require_code_owner_review'] = FALSE;
    yield 'code owner review turned on with other pull request parameters kept' => [
      $branch,
      $listed,
      ['rules' => $unowned_rules] + $current,
      'updated default-branch with 2 required checks: Lint; Test',
      [['PUT repos/acme/widgets/rulesets/9', array_replace($branch['body'], ['rules' => $reviewed_rules])]],
    ];
    yield 'pull request rule added' => [
      $branch,
      $listed,
      ['rules' => [$branch['body']['rules'][0], $branch['body']['rules'][1], $branch['body']['rules'][3]]] + $current,
      'updated default-branch with 2 required checks: Lint; Test',
      [['PUT repos/acme/widgets/rulesets/9', $branch['body']]],
    ];
    $no_checks = Rulesets::branch([]);
    $old_checks = ['type' => 'required_status_checks', 'parameters' => ['required_status_checks' => [['context' => 'Old']]]];
    yield 'checks kept without new ones' => [
      $no_checks,
      $listed,
      ['rules' => [['type' => 'deletion'], $old_checks]] + $current,
      'updated default-branch',
      [['PUT repos/acme/widgets/rulesets/9', array_replace($no_checks['body'], ['rules' => [...$no_checks['body']['rules'], $old_checks]])]],
    ];
    $codecov = [['context' => 'codecov/project', 'integration_id' => 254], ['context' => 'codecov/patch', 'integration_id' => 254]];
    $with_codecov = $branch['body']['rules'];
    $with_codecov[3]['parameters']['required_status_checks'] = [...$with_codecov[3]['parameters']['required_status_checks'], ...$codecov];
    $stale = $branch['body']['rules'];
    $stale[3]['parameters']['required_status_checks'] = [['context' => 'Old', 'integration_id' => Rulesets::ACTIONS_APP_ID], ...$codecov];
    yield 'checks of other integrations kept' => [
      $branch,
      $listed,
      ['rules' => $stale] + $current,
      'updated default-branch with 2 required checks: Lint; Test, keeping other checks: codecov/project; codecov/patch',
      [['PUT repos/acme/widgets/rulesets/9', array_replace($branch['body'], ['rules' => $with_codecov])]],
    ];
    yield 'checks of other integrations already kept' => [$branch, $listed, ['rules' => $with_codecov] + $current, 'unchanged', []];
    $unbound = $branch['body']['rules'];
    $unbound[3]['parameters']['required_status_checks'] = [['context' => 'Test'], ['context' => 'Deploy preview']];
    $with_unbound = $branch['body']['rules'];
    $with_unbound[3]['parameters']['required_status_checks'][] = ['context' => 'Deploy preview'];
    yield 'unbound check kept unless a workflow check replaces it' => [
      $branch,
      $listed,
      ['rules' => $unbound] + $current,
      'updated default-branch with 2 required checks: Lint; Test, keeping other checks: Deploy preview',
      [['PUT repos/acme/widgets/rulesets/9', array_replace($branch['body'], ['rules' => $with_unbound])]],
    ];

    $scanning = Rulesets::branch(['Lint', 'Test'], TRUE, ['CodeQL']);
    $scanning_current = ['id' => 9, 'source' => 'acme/widgets', 'created_at' => 'x'] + $scanning['body'];
    $scanning_message = 'updated default-branch with 3 required checks: Lint; Test; CodeQL and code scanning results from CodeQL';
    $codeql = ['tool' => 'CodeQL', 'security_alerts_threshold' => 'high_or_higher', 'alerts_threshold' => 'errors'];
    $codeql_lenient = ['tool' => 'CodeQL', 'security_alerts_threshold' => 'critical', 'alerts_threshold' => 'none'];
    $semgrep = ['tool' => 'Semgrep OSS', 'security_alerts_threshold' => 'high', 'alerts_threshold' => 'warnings'];
    $scanning_rule = static fn(array $tools): array => ['type' => 'code_scanning', 'parameters' => ['code_scanning_tools' => $tools]];
    $scanning_rules = static fn(array $tools): array => [...array_slice($scanning['body']['rules'], 0, 4), $scanning_rule($tools)];

    yield 'created with code scanning' => [
      $scanning,
      [],
      NULL,
      'created default-branch with 3 required checks: Lint; Test; CodeQL and code scanning results from CodeQL',
      [['POST repos/acme/widgets/rulesets', $scanning['body']]],
    ];
    yield 'code scanning unchanged' => [$scanning, $listed, $scanning_current, 'unchanged', []];
    yield 'code scanning rule added' => [$scanning, $listed, $current, $scanning_message, [['PUT repos/acme/widgets/rulesets/9', $scanning['body']]]];
    yield 'code scanning thresholds kept' => [$scanning, $listed, ['rules' => $scanning_rules([$codeql_lenient])] + $scanning_current, 'unchanged', []];
    yield 'code scanning tool added to the tools kept' => [
      $scanning,
      $listed,
      ['rules' => $scanning_rules([$semgrep])] + $scanning_current,
      $scanning_message,
      [['PUT repos/acme/widgets/rulesets/9', array_replace($scanning['body'], ['rules' => $scanning_rules([$semgrep, $codeql])])]],
    ];
    yield 'code scanning tools of an invalid rule replaced' => [
      $scanning,
      $listed,
      ['rules' => [...array_slice($scanning['body']['rules'], 0, 4), ['type' => 'code_scanning', 'parameters' => ['code_scanning_tools' => 'invalid']]]] + $scanning_current,
      $scanning_message,
      [['PUT repos/acme/widgets/rulesets/9', $scanning['body']]],
    ];
    yield 'code scanning rule kept without tools' => [$branch, $listed, ['rules' => [...$branch['body']['rules'], $scanning_rule([$codeql])]] + $current, 'unchanged', []];
    $scanning_stale = $scanning_rules([$codeql]);
    $scanning_stale[3]['parameters']['required_status_checks'] = [['context' => 'Old', 'integration_id' => Rulesets::ACTIONS_APP_ID], ...$codecov];
    $scanning_with_codecov = $scanning_rules([$codeql]);
    $scanning_with_codecov[3]['parameters']['required_status_checks'] = [...$scanning_with_codecov[3]['parameters']['required_status_checks'], ...$codecov];
    yield 'code scanning with checks of other integrations kept' => [
      $scanning,
      $listed,
      ['rules' => $scanning_stale] + $scanning_current,
      'updated default-branch with 3 required checks: Lint; Test; CodeQL, keeping other checks: codecov/project; codecov/patch and code scanning results from CodeQL',
      [['PUT repos/acme/widgets/rulesets/9', array_replace($scanning['body'], ['rules' => $scanning_with_codecov])]],
    ];

    $both = Rulesets::branch(['Lint', 'Test'], TRUE, ['CodeQL', 'Semgrep OSS']);
    $both_current = ['id' => 9, 'source' => 'acme/widgets', 'created_at' => 'x'] + $both['body'];
    $both_message = 'updated default-branch with 4 required checks: Lint; Test; CodeQL; Semgrep OSS and code scanning results from CodeQL, Semgrep OSS';
    yield 'code scanning checks already required' => [$both, $listed, $both_current, 'unchanged', []];
    yield 'second code scanning tool added' => [$both, $listed, $scanning_current, $both_message, [['PUT repos/acme/widgets/rulesets/9', $both['body']]]];
    $unbound_tools = $both['body']['rules'];
    unset($unbound_tools[3]['parameters']['required_status_checks'][2]['integration_id'], $unbound_tools[3]['parameters']['required_status_checks'][3]['integration_id']);
    yield 'unbound code scanning checks replaced' => [$both, $listed, ['rules' => $unbound_tools] + $both_current, $both_message, [['PUT repos/acme/widgets/rulesets/9', $both['body']]]];
    $with_zizmor = $both['body']['rules'];
    $with_zizmor[3]['parameters']['required_status_checks'][] = ['context' => 'zizmor', 'integration_id' => Rulesets::CODE_SCANNING_APP_ID];
    yield 'check of another code scanning tool kept' => [$both, $listed, ['rules' => $with_zizmor] + $both_current, 'unchanged', []];
    [$deletion, $non_fast_forward, $pull_request, $status_checks, $code_scanning] = $both['body']['rules'];
    $github_order = [$deletion, $non_fast_forward, $status_checks, $code_scanning, $pull_request];
    yield 'unchanged with the rules in the order of GitHub' => [$both, $listed, ['rules' => $github_order] + $both_current, 'unchanged', []];
    yield 'unchanged with a foreign rule before the others' => [$both, $listed, ['rules' => [$foreign_rule, ...$github_order]] + $both_current, 'unchanged', []];
    $lenient_checks = $status_checks;
    $lenient_checks['parameters']['strict_required_status_checks_policy'] = FALSE;
    yield 'updated with the rules in the order of GitHub' => [
      $both,
      $listed,
      ['rules' => [$deletion, $non_fast_forward, $lenient_checks, $code_scanning, $pull_request]] + $both_current,
      $both_message,
      [['PUT repos/acme/widgets/rulesets/9', $both['body']]],
    ];
  }

  /**
   * @param list<array<string, mixed>> $existing_checks
   * @param list<array<string, mixed>> $expected
   */
  #[DataProvider('dataProviderKeptChecks')]
  public function testKeptChecks(array $existing_checks, array $expected): void {
    $checks = [['context' => 'Lint', 'integration_id' => Rulesets::ACTIONS_APP_ID], ['context' => 'Test', 'integration_id' => Rulesets::ACTIONS_APP_ID], ['context' => 'CodeQL', 'integration_id' => Rulesets::CODE_SCANNING_APP_ID]];

    $this->assertSame($expected, Rulesets::keptChecks($checks, $existing_checks));
  }

  public static function dataProviderKeptChecks(): \Iterator {
    $codecov = ['context' => 'codecov/patch', 'integration_id' => 254];

    yield 'none' => [[], []];
    yield 'workflow checks' => [[['context' => 'Lint', 'integration_id' => Rulesets::ACTIONS_APP_ID], ['context' => 'Old', 'integration_id' => Rulesets::ACTIONS_APP_ID]], []];
    yield 'other integration' => [[$codecov], [$codecov]];
    yield 'other integration with a workflow check context' => [[['context' => 'Lint', 'integration_id' => 254], $codecov], [$codecov]];
    yield 'no integration' => [[['context' => 'Preview']], [['context' => 'Preview']]];
    yield 'no integration with a workflow check context' => [[['context' => 'Test'], ['context' => 'Preview']], [['context' => 'Preview']]];
    yield 'code scanning checks' => [
      [['context' => 'CodeQL', 'integration_id' => Rulesets::CODE_SCANNING_APP_ID], ['context' => 'zizmor', 'integration_id' => Rulesets::CODE_SCANNING_APP_ID]],
      [['context' => 'zizmor', 'integration_id' => Rulesets::CODE_SCANNING_APP_ID]],
    ];
    yield 'order kept' => [[['context' => 'b', 'integration_id' => 1], ['context' => 'a', 'integration_id' => 2]], [['context' => 'b', 'integration_id' => 1], ['context' => 'a', 'integration_id' => 2]]];
  }

  /**
   * @param array<string, mixed> $check
   */
  #[DataProvider('dataProviderKeptChecksOfOtherWorkflows')]
  public function testKeptChecksOfOtherWorkflows(array $check, bool $expected): void {
    $checks = [['context' => 'Lint', 'integration_id' => Rulesets::ACTIONS_APP_ID]];

    $this->assertSame($expected ? [$check] : [], Rulesets::keptChecks($checks, [$check], ['Assign author', 'Lint']));
  }

  public static function dataProviderKeptChecksOfOtherWorkflows(): \Iterator {
    yield 'reported by another workflow' => [['context' => 'Assign author', 'integration_id' => Rulesets::ACTIONS_APP_ID], TRUE];
    yield 'reported by no workflow' => [['context' => 'Old', 'integration_id' => Rulesets::ACTIONS_APP_ID], FALSE];
    yield 'reported by a managed workflow too' => [['context' => 'Lint', 'integration_id' => Rulesets::ACTIONS_APP_ID], FALSE];
    yield 'without a context' => [['integration_id' => Rulesets::ACTIONS_APP_ID], FALSE];
  }

  public function testKeptChecksWithoutActionsChecks(): void {
    $lint = ['context' => 'Lint', 'integration_id' => Rulesets::ACTIONS_APP_ID];
    $codeql = ['context' => 'CodeQL', 'integration_id' => Rulesets::CODE_SCANNING_APP_ID];

    $this->assertSame([$lint], Rulesets::keptChecks([$codeql], [$lint, $codeql]));
  }

  public function testBranchRulesetChecks(): void {
    $ruleset = Rulesets::branch(['Lint']);

    $this->assertSame(['deletion', 'non_fast_forward', 'pull_request', 'required_status_checks'], $ruleset['rule_types']);
    $this->assertSame([['context' => 'Lint', 'integration_id' => 15368]], $ruleset['body']['rules'][3]['parameters']['required_status_checks']);
    $this->assertTrue($ruleset['body']['rules'][3]['parameters']['strict_required_status_checks_policy']);
    $this->assertSame(['required_approving_review_count' => 0, 'dismiss_stale_reviews_on_push' => TRUE, 'require_code_owner_review' => TRUE, 'require_last_push_approval' => FALSE, 'required_review_thread_resolution' => FALSE], $ruleset['body']['rules'][2]['parameters']);
    $this->assertSame(['pull_request' => ['require_code_owner_review']], $ruleset['managed_parameters']);
    $this->assertSame(['code_scanning' => ['code_scanning_tools', 'tool']], $ruleset['merged_lists']);
    $this->assertSame([], Rulesets::tag()['managed_parameters']);
    $this->assertSame([], Rulesets::tag()['merged_lists']);
    $this->assertNotContains('code_scanning', array_column($ruleset['body']['rules'], 'type'));
    $this->assertSame(['~DEFAULT_BRANCH', 'refs/heads/[0-9].x', 'refs/heads/[0-9][0-9].x', 'refs/heads/[0-9][0-9][0-9].x'], $ruleset['body']['conditions']['ref_name']['include']);
    $this->assertSame([5], $ruleset['actor_ids']);
    $this->assertSame([2, 5], Rulesets::tag()['actor_ids']);
  }

  public function testVersionBranchRuleset(): void {
    $ruleset = Rulesets::versionBranch();

    $this->assertSame([['type' => 'creation']], $ruleset['body']['rules'], 'Pushes to an existing branch stay open to every collaborator.');
    $this->assertSame([2, 5], array_column($ruleset['body']['bypass_actors'], 'actor_id'));
    $this->assertSame(['refs/heads/*.[xX]', 'refs/heads/**/*.[xX]'], $ruleset['body']['conditions']['ref_name']['include']);
  }

  public function testBranchRulesetCodeScanning(): void {
    $ruleset = Rulesets::branch(['Lint'], TRUE, ['CodeQL', 'Semgrep OSS']);
    $codeql = ['context' => 'CodeQL', 'integration_id' => 57789];
    $semgrep = ['context' => 'Semgrep OSS', 'integration_id' => 57789];
    $thresholds = ['security_alerts_threshold' => 'high_or_higher', 'alerts_threshold' => 'errors'];

    $this->assertSame(['deletion', 'non_fast_forward', 'pull_request', 'required_status_checks', 'code_scanning'], $ruleset['rule_types']);
    $this->assertSame([['context' => 'Lint', 'integration_id' => 15368], $codeql, $semgrep], $ruleset['body']['rules'][3]['parameters']['required_status_checks']);
    $this->assertSame(['type' => 'code_scanning', 'parameters' => ['code_scanning_tools' => [['tool' => 'CodeQL'] + $thresholds, ['tool' => 'Semgrep OSS'] + $thresholds]]], $ruleset['body']['rules'][4]);

    $without_checks = Rulesets::branch([], TRUE, ['CodeQL']);
    $this->assertSame(['deletion', 'non_fast_forward', 'pull_request', 'required_status_checks', 'code_scanning'], $without_checks['rule_types']);
    $this->assertSame([$codeql], $without_checks['body']['rules'][3]['parameters']['required_status_checks']);
  }

  /**
   * State of a repository that has every setting applied.
   *
   * @return array<string, mixed>
   *   The repository, as GitHub returns it.
   */
  protected static function configuredState(): array {
    return [
      'private' => FALSE,
      'default_branch' => '1.x',
      'allow_merge_commit' => FALSE,
      'allow_squash_merge' => TRUE,
      'allow_rebase_merge' => TRUE,
      'squash_merge_commit_title' => 'PR_TITLE',
      'squash_merge_commit_message' => 'BLANK',
      'allow_auto_merge' => TRUE,
      'allow_update_branch' => TRUE,
      'delete_branch_on_merge' => TRUE,
      'has_issues' => TRUE,
      'has_wiki' => FALSE,
      'has_projects' => FALSE,
      'has_discussions' => FALSE,
      'security_and_analysis' => ['secret_scanning' => ['status' => 'enabled'], 'secret_scanning_push_protection' => ['status' => 'enabled']],
    ];
  }

  /**
   * Responses of a repository that has every setting applied.
   *
   * @return array<string, array{int, mixed}>
   *   The responses.
   */
  protected static function configuredResponses(): array {
    $path = 'repos/acme/widgets';
    $labels = [];

    foreach (RepositorySettings::labels() as $name => [$color, $description]) {
      $labels[] = ['name' => $name, 'color' => $color, 'description' => $description];
    }

    return [
      'GET ' . $path => [200, self::configuredState()],
      'GET ' . $path . '/branches?per_page=1' => [200, [['name' => '1.x']]],
      'GET user' => [200, ['login' => 'jane', 'id' => 42]],
      'GET ' . $path . '/labels?per_page=100&page=1' => [200, $labels],
      'GET ' . $path . '/vulnerability-alerts' => [204, NULL],
      'GET ' . $path . '/private-vulnerability-reporting' => [200, ['enabled' => TRUE]],
      'GET ' . $path . '/actions/permissions/workflow' => [200, ['default_workflow_permissions' => 'read']],
      'GET ' . $path . '/immutable-releases' => [200, ['enabled' => TRUE, 'enforced_by_owner' => FALSE]],
      'GET ' . $path . '/environments/release' => [200, ['deployment_branch_policy' => ['protected_branches' => FALSE, 'custom_branch_policies' => TRUE], 'protection_rules' => [['type' => 'required_reviewers', 'prevent_self_review' => FALSE, 'reviewers' => [['type' => 'User', 'reviewer' => ['id' => 42]]]]], 'can_admins_bypass' => FALSE]],
      'GET ' . $path . '/environments/release/deployment-branch-policies?per_page=100&page=1' => [200, ['branch_policies' => [['name' => '[0-9].x', 'type' => 'branch'], ['name' => '[0-9][0-9].x', 'type' => 'branch'], ['name' => '[0-9][0-9][0-9].x', 'type' => 'branch']]]],
      'GET ' . $path . '/environments/canary' => [200, ['deployment_branch_policy' => ['protected_branches' => FALSE, 'custom_branch_policies' => TRUE], 'protection_rules' => []]],
      'GET ' . $path . '/environments/canary/deployment-branch-policies?per_page=100&page=1' => [200, ['branch_policies' => [['name' => '[0-9].x', 'type' => 'branch'], ['name' => '[0-9][0-9].x', 'type' => 'branch'], ['name' => '[0-9][0-9][0-9].x', 'type' => 'branch']]]],
      'GET ' . $path . '/environments?per_page=100&page=1' => [200, ['total_count' => 2, 'environments' => [['name' => 'release'], ['name' => 'canary']]]],
      'GET ' . $path . '/actions/secrets?per_page=100&page=1' => [200, ['total_count' => 0, 'secrets' => []]],
      'GET ' . $path . '/environments/release/secrets?per_page=100&page=1' => [200, ['total_count' => 4, 'secrets' => array_map(static fn(string $name): array => ['name' => $name], Environments::DEPLOY_SECRETS)]],
      'GET ' . $path . '/environments/canary/secrets?per_page=100&page=1' => [200, ['total_count' => 4, 'secrets' => array_map(static fn(string $name): array => ['name' => $name], Environments::DEPLOY_SECRETS)]],
      'GET ' . $path . '/rulesets?includes_parents=false&per_page=100&page=1' => [200, [['id' => 1, 'name' => 'tags', 'target' => 'tag'], ['id' => 2, 'name' => 'default-branch', 'target' => 'branch'], ['id' => 3, 'name' => 'version-branches', 'target' => 'branch']]],
      'GET ' . $path . '/rulesets/1' => [200, Rulesets::tag()['body']],
      'GET ' . $path . '/rulesets/2' => [200, Rulesets::branch([])['body']],
      'GET ' . $path . '/rulesets/3' => [200, Rulesets::versionBranch()['body']],
    ];
  }

  /**
   * @param array<string, array{int, mixed}> $responses
   * @param list<string> $settings
   * @param array<int, string> $expected
   * @param array<string, string> $files
   */
  #[DataProvider('dataProviderConfigure')]
  public function testConfigure(array $responses, array $settings, array $expected, ?string $expected_exception, array $files = []): void {
    // No git repository, so no 'origin' remote applies. Without workflow files,
    // the branch ruleset requires no checks.
    chdir(self::$sut);

    foreach ($files as $file => $content) {
      File::dump(self::$sut . '/' . $file, $content);
    }

    $request = $this->fakeRequest($responses + self::configuredResponses());

    if ($expected_exception !== NULL) {
      $this->expectException(\Exception::class);
      $this->expectExceptionMessage($expected_exception);
    }

    $this->assertSame($expected, (new GithubSetup(new Client($request)))->configure(['repository' => 'acme/widgets', 'create' => FALSE, 'visibility' => 'public', 'settings' => $settings, 'labels_prune' => FALSE]));
  }

  public static function dataProviderConfigure(): \Iterator {
    $all = array_keys(GithubPrompts::options());

    yield 'every setting unchanged' => [
      [],
      $all,
      [
        'General settings: unchanged',
        'Labels: 0 created, 0 updated, 12 unchanged',
        'Secret scanning: unchanged',
        'Dependabot alerts: unchanged',
        'Private vulnerability reporting: unchanged',
        'Workflow token: unchanged',
        'Immutable releases: unchanged',
        'Release environment: unchanged',
        'Canary environment: unchanged',
        'Deploy secrets: unchanged',
        'Tag ruleset: unchanged',
        'Version branch ruleset: unchanged',
        'Default branch ruleset: unchanged',
      ],
      NULL,
    ];
    yield 'selected settings only' => [[], ['tag_ruleset', 'general'], ['General settings: unchanged', 'Tag ruleset: unchanged'], NULL];

    $gated = [Codecov::WORKFLOW => "      - name: Upload coverage report to Codecov\n        if: \${{ vars.CODECOV_ENABLED == '1' }}\n"];

    yield 'codecov upload enabled' => [
      ['GET repos/acme/widgets/actions/variables/CODECOV_ENABLED' => [200, ['name' => 'CODECOV_ENABLED', 'value' => '1']]],
      ['branch_ruleset'],
      ['Default branch ruleset: unchanged', 'Codecov upload: unchanged'],
      NULL,
      $gated,
    ];
    yield 'codecov token without the variable' => [
      ['GET repos/acme/widgets/actions/secrets?per_page=100&page=1' => [200, ['total_count' => 1, 'secrets' => [['name' => 'CODECOV_TOKEN']]]]],
      ['branch_ruleset'],
      ['Default branch ruleset: unchanged', 'Codecov upload: set the CODECOV_ENABLED repository variable to 1 after you add the repository on Codecov; CI skips the upload until then'],
      NULL,
      $gated,
    ];
    yield 'codecov variable unreadable' => [
      ['GET repos/acme/widgets/actions/variables/CODECOV_ENABLED' => [403, ['message' => 'Resource not accessible by personal access token']]],
      ['branch_ruleset'],
      ['Default branch ruleset: unchanged', 'Codecov upload: skipped (token lacks Variables: read)'],
      NULL,
      $gated,
    ];
    yield 'codecov upload without the ruleset' => [[], ['general'], ['General settings: unchanged'], NULL, $gated];
    yield 'plan without environments' => [
      [
        'GET repos/acme/widgets/environments/release' => [404, ['message' => 'Not Found']],
        'PUT repos/acme/widgets/environments/release' => [422, ['message' => 'Please upgrade to GitHub Pro or make this repository public.']],
        'GET repos/acme/widgets/environments/canary' => [404, ['message' => 'Not Found']],
        'PUT repos/acme/widgets/environments/canary' => [422, ['message' => 'Please upgrade to GitHub Pro or make this repository public.']],
        'GET repos/acme/widgets/environments?per_page=100&page=1' => [200, ['total_count' => 0, 'environments' => []]],
      ],
      ['release_environment'],
      [
        'Release environment: skipped (needs a public repository or a paid plan)',
        'Canary environment: skipped (needs a public repository or a paid plan)',
        'Deploy secrets: stay in the repository, which has no release and canary environments',
      ],
      NULL,
    ];
    yield 'nothing selected' => [[], [], [], NULL];
    yield 'skipped setting' => [
      ['GET repos/acme/widgets/immutable-releases' => [403, ['message' => 'Resource not accessible by personal access token']]],
      ['immutable_releases', 'general'],
      ['General settings: unchanged', 'Immutable releases: skipped (token lacks Administration: read)'],
      NULL,
    ];
    yield 'failed setting' => [
      ['GET repos/acme/widgets/actions/permissions/workflow' => [500, ['message' => 'Server Error']]],
      ['security'],
      [],
      "Secret scanning: unchanged\nDependabot alerts: unchanged\nPrivate vulnerability reporting: unchanged\nWorkflow token: failed (HTTP 500 Server Error)",
    ];
    yield 'missing repository' => [['GET repos/acme/widgets' => [404, ['message' => 'Not Found']]], $all, [], "GitHub repository acme/widgets does not exist, holds no commits, or the token can't access it."];
    yield 'empty repository' => [['GET repos/acme/widgets/branches?per_page=1' => [200, []]], $all, [], 'holds no commits'];
    yield 'branches unreadable' => [['GET repos/acme/widgets/branches?per_page=1' => [500, ['message' => 'Server Error']]], $all, [], 'HTTP 500 Server Error'];
    yield 'rate limited' => [['GET repos/acme/widgets/actions/permissions/workflow' => [403, ['message' => 'API rate limit exceeded']]], ['security'], [], 'Workflow token: failed (rate limited (HTTP 403 API rate limit exceeded), so run the setup again later)'];
    yield 'unreadable repository' => [['GET repos/acme/widgets' => [401, ['message' => 'Bad credentials']]], $all, [], 'HTTP 401 Bad credentials'];
  }

  #[DataProvider('dataProviderConfigureOrigin')]
  public function testConfigureOrigin(string $origin, ?string $git_url, bool $expected_error): void {
    chdir(self::$sut);
    self::gitInit(self::$sut);
    self::gitRun(self::$sut, ['remote', 'add', 'origin', $origin]);
    self::envSet('INSTALL_GITHUB_URL', (string) $git_url);

    if ($expected_error) {
      $this->expectException(\Exception::class);
      $this->expectExceptionMessage(sprintf("GitHub repository acme/widgets does not match the 'origin' remote %s. Change the answer or the remote.", $origin));
    }

    $this->assertSame([], (new GithubSetup(new Client($this->fakeRequest(self::configuredResponses()))))->configure(['repository' => 'acme/widgets', 'create' => FALSE, 'visibility' => 'public', 'settings' => [], 'labels_prune' => FALSE]));
  }

  public static function dataProviderConfigureOrigin(): \Iterator {
    yield 'same repository' => ['git@github.com:Acme/Widgets.git', NULL, FALSE];
    yield 'other repository' => ['git@github.com:acme/other.git', NULL, TRUE];
    yield 'remote off GitHub' => ['https://git.example.com/acme/widgets.git', NULL, TRUE];
    yield 'enterprise server' => ['https://ghe.example.com/acme/widgets.git', 'https://ghe.example.com', FALSE];
  }

  public function testConfigureOriginPushUrl(): void {
    chdir(self::$sut);
    self::gitInit(self::$sut);
    self::gitRun(self::$sut, ['remote', 'add', 'origin', 'git@github.com:acme/widgets.git']);
    self::gitRun(self::$sut, ['remote', 'set-url', '--push', 'origin', 'git@github.com:acme/other.git']);

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage("does not match the 'origin' remote git@github.com:acme/other.git.");

    (new GithubSetup(new Client($this->fakeRequest(self::configuredResponses()))))->configure(['repository' => 'acme/widgets', 'create' => FALSE, 'visibility' => 'public', 'settings' => [], 'labels_prune' => FALSE]);
  }

  public function testConfigureOriginInWorktree(): void {
    File::dump(self::$sut . '/main/README.md', 'Widgets');
    self::gitInit(self::$sut . '/main', ['--initial-branch=main']);
    self::gitRun(self::$sut . '/main', ['add', '--all']);
    self::gitRun(self::$sut . '/main', ['commit', '--quiet', '--message', 'Initial commit.']);
    self::gitRun(self::$sut . '/main', ['remote', 'add', 'origin', 'git@github.com:acme/widgets.git']);
    self::gitRun(self::$sut . '/main', ['worktree', 'add', '--quiet', self::$sut . '/linked']);
    chdir(self::$sut . '/linked');

    $this->assertFileExists(self::$sut . '/linked/.git');
    $this->expectException(\Exception::class);
    $this->expectExceptionMessage("GitHub repository acme/other does not match the 'origin' remote git@github.com:acme/widgets.git.");

    (new GithubSetup(new Client($this->fakeRequest([]))))->configure(['repository' => 'acme/other', 'create' => FALSE, 'visibility' => 'public', 'settings' => [], 'labels_prune' => FALSE]);
  }

  /**
   * @param array<int, string> $expected_rules
   */
  #[DataProvider('dataProviderConfigureCodeScanning')]
  public function testConfigureCodeScanning(bool $private, string $expected, array $expected_rules): void {
    chdir(self::$sut);
    File::dump(self::$sut . '/.github/workflows/audit.yml', "on:\n  pull_request:\njobs:\n  audit:\n    name: Audit code\n    steps:\n      - uses: github/codeql-action/analyze@v4\n      - uses: github/codeql-action/upload-sarif@v4\n        with:\n          category: semgrep\n");
    $request = $this->fakeRequest(['GET repos/acme/widgets' => [200, ['private' => $private] + self::configuredState()], 'PUT repos/acme/widgets/rulesets/2' => [200, []]] + self::configuredResponses());

    $this->assertSame([$expected], (new GithubSetup(new Client($request)))->configure(['repository' => 'acme/widgets', 'create' => FALSE, 'visibility' => NULL, 'settings' => ['branch_ruleset'], 'labels_prune' => FALSE]));
    $this->assertSame($expected_rules, array_column($this->writes()[0][1]['rules'] ?? [], 'type'));
  }

  public static function dataProviderConfigureCodeScanning(): \Iterator {
    yield 'public' => [FALSE, 'Default branch ruleset: updated default-branch with 3 required checks: Audit code; CodeQL; Semgrep OSS and code scanning results from CodeQL, Semgrep OSS', ['deletion', 'non_fast_forward', 'pull_request', 'required_status_checks', 'code_scanning']];
    yield 'private' => [TRUE, 'Default branch ruleset: unchanged', []];
  }

  /**
   * @param array<string, array{int, mixed}> $responses
   */
  #[DataProvider('dataProviderConfigureCreate')]
  public function testConfigureCreate(string $owner, array $responses, string $expected_post, bool $private): void {
    $project = self::$sut . '/project';
    $remote = self::$sut . '/remote';
    File::mkdir($project);
    File::mkdir($remote . '/' . $owner);
    self::gitRun($remote, ['init', '--bare', '--quiet', $owner . '/widgets.git']);
    File::dump($project . '/.github/workflows/test.yml', "name: Test\non:\n  push:\n    branches:\n      - 2.x\n  pull_request:\njobs:\n  lint:\n    name: Lint code\n");
    File::dump($project . '/README.md', 'Widgets');
    chdir($project);

    // A Windows path takes the 'file:///C:/' form.
    $remote_url = 'file://' . (str_starts_with($remote, '/') ? '' : '/') . str_replace('\\', '/', $remote);
    self::envSetMultiple(['INSTALL_GITHUB_URL' => $remote_url, 'GIT_CONFIG_GLOBAL' => self::$sut . '/gitconfig', 'GIT_CONFIG_SYSTEM' => '/dev/null']);
    File::dump(self::$sut . '/gitconfig', "[user]\n  name = Test User\n  email = test@example.com\n");

    $repository = $owner . '/widgets';
    $state = [200, ['private' => $private, 'default_branch' => '2.x']];
    $request = $this->fakeRequest($responses + [
      'GET repos/' . $repository => [[404, ['message' => 'Not Found']], $state],
      'GET user' => [200, ['login' => 'jane', 'id' => 42]],
      'GET repos/' . $repository . '/rulesets?includes_parents=false&per_page=100&page=1' => [200, []],
      'POST repos/' . $repository . '/rulesets' => [201, []],
    ]);

    $lines = (new GithubSetup(new Client($request)))->configure(['repository' => $repository, 'create' => TRUE, 'visibility' => $private ? 'private' : 'public', 'settings' => ['branch_ruleset'], 'labels_prune' => FALSE]);

    $this->assertSame([
      sprintf('Repository: created %s (%s)', $repository, $private ? 'private' : 'public'),
      'Push: pushed 2.x, committed the project',
      'Default branch ruleset: created default-branch with 1 required checks: Lint code',
    ], $lines);
    $this->assertContains([$expected_post, ['name' => 'widgets', 'private' => $private]], $this->requests);
    $this->assertSame('Initial commit.', self::gitRun($remote . '/' . $owner . '/widgets.git', ['log', '-1', '--format=%s', '2.x']));
  }

  public static function dataProviderConfigureCreate(): \Iterator {
    yield 'user repository' => ['jane', ['POST user/repos' => [201, []]], 'POST user/repos', FALSE];
    yield 'organization repository' => ['acme', ['POST orgs/acme/repos' => [201, []]], 'POST orgs/acme/repos', TRUE];
  }

  public function testConfigureCreateFails(): void {
    chdir(self::$sut);
    $request = $this->fakeRequest(['GET user' => [200, ['login' => 'jane', 'id' => 42]], 'POST orgs/acme/repos' => [422, ['message' => 'Validation Failed']]]);

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('Could not create GitHub repository acme/widgets: HTTP 422 Validation Failed.');

    (new GithubSetup(new Client($request)))->configure(['repository' => 'acme/widgets', 'create' => TRUE, 'visibility' => 'public', 'settings' => [], 'labels_prune' => FALSE]);
  }

  public function testConfigureCreateWithoutGitEmail(): void {
    File::dump(self::$sut . '/README.md', 'Widgets');
    chdir(self::$sut);
    self::envSetMultiple(['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_SYSTEM' => '/dev/null']);
    $request = $this->fakeRequest(['GET user' => [200, ['login' => 'jane', 'id' => 42]], 'POST user/repos' => [201, []]]);

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('Set your git email');

    (new GithubSetup(new Client($request)))->configure(['repository' => 'jane/widgets', 'create' => TRUE, 'visibility' => 'public', 'settings' => [], 'labels_prune' => FALSE]);
  }

  #[RunInSeparateProcess]
  public function testConfigurePushesToEmptyRepository(): void {
    $remote = self::$sut . '/remote';
    File::mkdir($remote . '/jane');
    self::gitRun($remote, ['init', '--bare', '--quiet', 'jane/widgets.git']);
    File::dump(self::$sut . '/project/README.md', 'Widgets');
    File::dump(self::$sut . '/project/SHA256SUMS', 'checksums');
    chdir(self::$sut . '/project');

    // A checksum file staged before the setup stays out of the commit too.
    self::gitInit(self::$sut . '/project', ['--initial-branch=main']);
    self::gitRun(self::$sut . '/project', ['add', 'SHA256SUMS']);

    $remote_url = 'file://' . (str_starts_with($remote, '/') ? '' : '/') . str_replace('\\', '/', $remote);
    self::envSetMultiple(['INSTALL_GITHUB_URL' => $remote_url, 'GIT_CONFIG_GLOBAL' => self::$sut . '/gitconfig', 'GIT_CONFIG_SYSTEM' => '/dev/null']);
    File::dump(self::$sut . '/gitconfig', "[user]\n  name = Test User\n  email = test@example.com\n");

    $request = $this->fakeRequest([
      'GET repos/jane/widgets' => [200, ['private' => FALSE, 'default_branch' => 'main']],
      'GET repos/jane/widgets/branches?per_page=1' => [200, []],
    ]);

    $github = new GithubSetup(new Client($request));

    $this->assertFalse($github->isCommitted());

    $lines = $github->configure(['repository' => 'jane/widgets', 'create' => TRUE, 'visibility' => NULL, 'settings' => [], 'labels_prune' => FALSE]);

    $this->assertSame(['Push: pushed main, committed the project'], $lines);
    $this->assertNotContains('POST user/repos', array_column($this->requests, 0), 'An existing repository is not created again.');
    $this->assertSame('README.md', self::gitRun($remote . '/jane/widgets.git', ['ls-tree', '--name-only', 'main']), 'The checksum files stay out of the commit.');
    $this->assertFileExists(self::$sut . '/project/SHA256SUMS', 'The checksum file stays on disk.');
    $this->assertTrue($github->isCommitted());
  }

  public function testConfigureVisibilityChanged(): void {
    chdir(self::$sut);
    $request = $this->fakeRequest([
      'GET repos/jane/widgets' => [200, ['private' => FALSE, 'default_branch' => 'main']],
      'GET repos/jane/widgets/branches?per_page=1' => [200, []],
    ]);

    try {
      (new GithubSetup(new Client($request)))->configure(['repository' => 'jane/widgets', 'create' => TRUE, 'visibility' => 'private', 'settings' => [], 'labels_prune' => FALSE]);
      $this->fail('A repository with another visibility must stop the push.');
    }
    catch (\Exception $exception) {
      $this->assertSame('GitHub repository jane/widgets already exists and is not private. Change its visibility on GitHub or answer the questions again.', $exception->getMessage());
    }

    $this->assertDirectoryDoesNotExist(self::$sut . '/.git', 'Nothing is committed or pushed.');
  }

  #[DataProvider('dataProviderInitialBranch')]
  public function testInitialBranch(?string $workflow, string $expected): void {
    chdir(self::$sut);

    if ($workflow !== NULL) {
      File::dump(self::$sut . '/.github/workflows/test.yml', $workflow);
    }

    $this->assertSame($expected, Repository::initialBranch());
  }

  public static function dataProviderInitialBranch(): \Iterator {
    yield 'no workflow' => [NULL, 'main'];
    yield 'first branch' => ["on:\n  push:\n    branches:\n      - 1.x\n      - 2.x\n", '1.x'];
    yield 'quoted branch' => ["on:\n  push:\n    branches:\n      - '2.x'\n", '2.x'];
    yield 'pattern before a branch' => ["on:\n  push:\n    branches:\n      - 'releases/**'\n      - develop\n", 'develop'];
    yield 'patterns only' => ["on:\n  push:\n    branches:\n      - 'releases/**'\n", 'main'];
    yield 'major branch pattern only' => ["on:\n  push:\n    branches:\n      - '[0-9]+.x'\n", '1.x'];
    yield 'major branch pattern after 1.x' => ["on:\n  push:\n    branches:\n      - '[0-9]+.x'\n      - '!1.x'\n", 'main'];
    yield 'push without a branch filter' => ["on:\n  push:\n    tags:\n      - '*'\n", 'main'];
    yield 'repetition before a branch' => ["on:\n  push:\n    branches:\n      - 'release-1+.x'\n      - main\n", 'main'];
  }

  public function testInitialBranchInRepository(): void {
    chdir(self::$sut);
    self::gitInit(self::$sut, ['--initial-branch=trunk']);

    $this->assertSame('trunk', Repository::initialBranch());
  }

  /**
   * @param array<int, string> $patterns
   */
  #[DataProvider('dataProviderBranchesMatch')]
  public function testBranchesMatch(array $patterns, string $branch, bool $expected): void {
    $this->assertSame($expected, BranchFilter::matches($patterns, $branch));
  }

  public static function dataProviderBranchesMatch(): \Iterator {
    yield 'no filter' => [[], 'main', TRUE];
    yield 'exact' => [['1.x', '2.x'], '2.x', TRUE];
    yield 'other branch' => [['main'], '1.x', FALSE];
    yield 'single star' => [['releases/*'], 'releases/1', TRUE];
    yield 'single star across a slash' => [['releases/*'], 'releases/a/b', FALSE];
    yield 'double star' => [['releases/**'], 'releases/a/b', TRUE];
    yield 'question mark at the start' => [['?.x'], '?.x', TRUE];
    yield 'optional character' => [['release-1?.x'], 'release-.x', TRUE];
    yield 'optional character present' => [['release-1?.x'], 'release-1.x', TRUE];
    yield 'optional character repeated' => [['release-1?.x'], 'release-11.x', FALSE];
    yield 'repeated character' => [['release-1+.x'], 'release-111.x', TRUE];
    yield 'character set' => [['[12].x'], '2.x', TRUE];
    yield 'character outside the set' => [['[12].x'], '3.x', FALSE];
    yield 'character range' => [['[0-9].x'], '7.x', TRUE];
    yield 'major branches with 1 digit' => [['[0-9]+.x'], '1.x', TRUE];
    yield 'major branches with 2 digits' => [['[0-9]+.x'], '10.x', TRUE];
    yield 'major branches without a digit' => [['[0-9]+.x'], 'test.x', FALSE];
    yield 'major branches with letters after digits' => [['[0-9]+.x'], '1a.x', FALSE];
    yield 'major branches in a legacy branch' => [['[0-9]+.x'], '7.x-1.x', FALSE];
    yield 'major branches below a directory' => [['[0-9]+.x'], 'release/3.x', FALSE];
    yield 'unclosed set' => [['[1.x'], '[1.x', TRUE];
    yield 'escaped plus' => [['release\\+.x'], 'release+.x', TRUE];
    yield 'escaped plus is not a quantifier' => [['release\\+.x'], 'releasee.x', FALSE];
    yield 'escaped star' => [['a\\*'], 'a*', TRUE];
    yield 'escaped star is literal' => [['a\\*'], 'ab', FALSE];
    yield 'trailing backslash' => [['a\\'], 'a\\', TRUE];
    yield 'dot is literal' => [['1.x'], '1-x', FALSE];
    yield 'later exclusion' => [['releases/**', '!releases/preview'], 'releases/preview', FALSE];
    yield 'exclusion of another branch' => [['releases/**', '!releases/preview'], 'releases/1', TRUE];
    yield 'inclusion after an exclusion' => [['releases/**', '!releases/*', 'releases/1'], 'releases/1', TRUE];
  }

  /**
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderRequiredChecksBranchFilters')]
  public function testRequiredChecksBranchFilters(string $filter, array $expected): void {
    chdir(self::$sut);
    File::dump(self::$sut . '/.github/workflows/test.yml', "on:\n  pull_request:\n" . $filter . "jobs:\n  lint:\n    name: Lint\n");

    $this->assertSame($expected, RequiredChecks::names(FALSE, 'main'));
  }

  public static function dataProviderRequiredChecksBranchFilters(): \Iterator {
    yield 'no filter' => ['', ['Lint']];
    yield 'included' => ["    branches:\n      - main\n", ['Lint']];
    yield 'excluded by a negation' => ["    branches:\n      - '**'\n      - '!main'\n", []];
    yield 'ignored' => ["    branches-ignore:\n      - main\n", []];
    yield 'other branch ignored' => ["    branches-ignore:\n      - 'releases/**'\n", ['Lint']];
    yield 'path filter' => ["    paths:\n      - 'src/**'\n", []];
    yield 'path exclusion' => ["    paths-ignore:\n      - 'docs/**'\n", []];
    yield 'default activity types' => ["    types:\n      - opened\n      - synchronize\n      - reopened\n", ['Lint']];
    yield 'closed only' => ["    types:\n      - closed\n", []];
    yield 'opened only' => ["    types: [opened]\n", []];
    yield 'flow sequence with a comment' => ["    branches: [main] # Default.\n", ['Lint']];
    yield 'block sequence after a comment' => ["    branches: # Default.\n      - main\n", ['Lint']];
    yield 'aliased branches' => ["    branches: *branches\n", []];
    yield 'aliased ignored branches' => ["    branches-ignore: *branches\n", []];
    yield 'aliased paths' => ["    paths: *source_paths\n", []];
    yield 'aliased ignored paths' => ["    paths-ignore: *source_paths\n", []];
    yield 'anchored paths' => ["    paths: &source_paths\n      - 'src/**'\n", []];
    yield 'scalar type' => ["    types: closed\n", []];
    yield 'flow sequence on 2 lines' => ["    branches: [main,\n      develop]\n", []];
    yield 'aliased paths of another trigger' => ["  push:\n    paths: *source_paths\n", ['Lint']];
  }

  #[DataProvider('dataProviderMajorBranchesChecked')]
  public function testMajorBranchesChecked(string $filter, bool $expected): void {
    chdir(self::$sut);
    File::dump(self::$sut . '/.github/workflows/test.yml', "on:\n  pull_request:\n" . $filter . "jobs:\n  lint:\n    name: Lint\n");

    $this->assertSame($expected, RequiredChecks::coverMajorBranches(FALSE, RequiredChecks::names(FALSE, '1.x')));
  }

  public static function dataProviderMajorBranchesChecked(): \Iterator {
    yield 'no filter' => ['', TRUE];
    yield 'major branches' => ["    branches:\n      - 'main'\n      - '[0-9]+.x'\n", TRUE];
    yield 'default branch only' => ["    branches:\n      - '1.x'\n", FALSE];
    yield 'majors up to 2 digits' => ["    branches:\n      - '[0-9].x'\n      - '[0-9][0-9].x'\n", FALSE];
    yield 'major branch excluded' => ["    branches:\n      - '[0-9]+.x'\n      - '!11.x'\n", FALSE];
  }

  public function testBranchRulesetWithoutMajorBranches(): void {
    $this->assertSame(['~DEFAULT_BRANCH'], Rulesets::branch(['Lint'], FALSE)['body']['conditions']['ref_name']['include']);
  }

  /**
   * @param array<int, string> $expected
   */
  #[DataProvider('dataProviderRequiredChecksTriggerForms')]
  public function testRequiredChecksTriggerForms(string $on, array $expected): void {
    chdir(self::$sut);
    File::dump(self::$sut . '/.github/workflows/test.yml', $on . "jobs:\n  lint:\n    name: Lint\n");

    $this->assertSame($expected, RequiredChecks::names(FALSE, 'main'));
  }

  public static function dataProviderRequiredChecksTriggerForms(): \Iterator {
    yield 'event list' => ["on: [push, pull_request]\n", ['Lint']];
    yield 'empty inline mapping' => ["on:\n  pull_request: {}\n", ['Lint']];
    yield 'inline filters' => ["on:\n  pull_request: {branches: [maintenance]}\n", []];
    yield 'inline on mapping' => ["on: {pull_request: {branches: [maintenance]}}\n", []];
    yield 'block with a comment' => ["on:\n  pull_request: # Every pull request.\n", ['Lint']];
  }

  public function testInstallerPath(): void {
    chdir(dirname(self::installerPath()));
    $this->assertSame(['installer.php'], Repository::installerPath());

    chdir(self::$sut);
    $this->assertSame([], Repository::installerPath());
  }

  public function testConfigureMissingWithoutVisibility(): void {
    chdir(self::$sut);
    $request = $this->fakeRequest(['GET user' => [200, ['login' => 'jane', 'id' => 42]], 'POST user/repos' => [201, []]]);

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('GitHub repository jane/widgets no longer exists. Answer the questions again to choose the visibility of a new one.');

    try {
      (new GithubSetup(new Client($request)))->configure(['repository' => 'jane/widgets', 'create' => TRUE, 'visibility' => NULL, 'settings' => [], 'labels_prune' => FALSE]);
    }
    finally {
      $this->assertNotContains('POST user/repos', array_column($this->requests, 0), 'No repository is created without a visibility.');
    }
  }

  #[DataProvider('dataProviderRedirect')]
  public function testRedirect(array $headers, string $expected_url, ?string $expected): void {
    self::envSet('INSTALL_GITHUB_API_URL', 'https://api.github.com');

    $this->assertSame($expected, Client::redirect($headers, $expected_url));
  }

  public static function dataProviderRedirect(): \Iterator {
    $url = 'https://api.github.com/repos/acme/old';

    yield 'no redirect' => [['HTTP/1.1 200 OK'], $url, NULL];
    yield 'same origin' => [['HTTP/1.1 301 Moved', 'Location: https://api.github.com/repositories/1'], $url, 'https://api.github.com/repositories/1'];
    yield 'relative' => [['HTTP/1.1 307 Temporary', 'location: /repositories/1'], $url, 'https://api.github.com/repositories/1'];
    yield 'other origin' => [['HTTP/1.1 302 Found', 'Location: https://evil.example.com/steal'], $url, NULL];
    yield 'no location' => [['HTTP/1.1 308 Permanent'], $url, NULL];
  }

  public function testRequestFollowsRedirect(): void {
    $url = $this->githubApiStart([
      'GET repos/acme/old' => [301, NULL, ['Location: /repos/acme/new']],
      'GET repos/acme/new' => [200, ['name' => 'new']],
      'GET repos/acme/away' => [302, NULL, ['Location: https://example.com/steal']],
      'GET repos/acme/loop' => [307, NULL, ['Location: /repos/acme/loop']],
    ]);
    self::envSetMultiple(['INSTALL_GITHUB_API_URL' => $url, 'EDDY_GITHUB_TOKEN' => 'secret']);

    $this->assertSame(['name' => 'new'], (new Client())->request('GET', 'repos/acme/old')['body']);
    $this->assertSame(302, (new Client())->request('GET', 'repos/acme/away')['status'], 'A redirect to another origin is not followed.');
    $this->assertSame('too many redirects', (new Client())->request('GET', 'repos/acme/loop')['message']);
    $this->assertSame(['GET repos/acme/old', 'GET repos/acme/new', 'GET repos/acme/away'], array_slice(array_column($this->githubApiRequests(), 'key'), 0, 3));
  }

  public function testInstallStep(): void {
    chdir(self::$sut);
    self::envSet('INSTALL_GITHUB_API_URL', 'http://127.0.0.1:1');

    $lines = (new GithubSetup(new Client()))->installStep(['repository' => 'acme/widgets', 'create' => FALSE, 'visibility' => 'public', 'settings' => [], 'labels_prune' => FALSE]);

    $this->assertTrue(GithubSetup::isFailed($lines));
    $this->assertSame('To retry, run the github command of the installer: https://eddy.drevops.com/installation#configure-an-existing-project', end($lines));
    $this->assertFalse(GithubSetup::isFailed(['General settings: unchanged']));
  }

  public function testList(): void {
    $first = array_map(static fn(int $id): array => ['id' => $id], range(1, 100));
    $request = $this->fakeRequest([
      'GET repos/acme/widgets/labels?per_page=100&page=1' => [200, $first],
      'GET repos/acme/widgets/labels?per_page=100&page=2' => [200, [['id' => 101], 'not a map']],
      'GET repos/acme/widgets/environments/release/deployment-branch-policies?per_page=100&page=1' => [200, ['branch_policies' => [['name' => 'main']]]],
    ]);

    $this->assertCount(101, (new Client($request))->list('repos/acme/widgets/labels', 'Issues: read'));
    $this->assertSame([['name' => 'main']], (new Client($request))->list('repos/acme/widgets/environments/release/deployment-branch-policies', 'Actions: read', 'branch_policies'));
  }

  public function testListPageSize(): void {
    $page = array_fill(0, 30, ['name' => 'OTHER']);
    $responses = [];

    foreach (range(1, 40) as $index) {
      $responses['GET repos/acme/widgets/actions/organization-variables?per_page=30&page=' . $index] = [200, ['variables' => $page]];
    }

    $this->assertCount(1020, (new Client($this->fakeRequest($responses)))->list('repos/acme/widgets/actions/organization-variables', 'Variables: read', 'variables', 30));
    $this->assertCount(34, $this->requests);
  }

  #[DataProvider('dataProviderPlanValue')]
  public function testPlanValue(mixed $value, string $expected): void {
    $this->assertSame($expected, Plan::value($value));
  }

  public static function dataProviderPlanValue(): \Iterator {
    yield 'true' => [TRUE, 'true'];
    yield 'false' => [FALSE, 'false'];
    yield 'null' => [NULL, 'null'];
    yield 'integer' => [5, '5'];
    yield 'word' => ['PR_TITLE', 'PR_TITLE'];
    yield 'pattern' => ['[0-9].x', '[0-9].x'];
    yield 'path' => ['codecov/patch', 'codecov/patch'];
    yield 'space' => ['DO NOT MERGE', '"DO NOT MERGE"'];
    yield 'empty' => ['', '""'];
    yield 'equals sign' => ['a=b', '"a=b"'];
    yield 'quote' => ['say "hi"', '"say \"hi\""'];
    yield 'escape sequence' => ["red\e[31m", '"red\u001b[31m"'];
    yield 'trailing newline' => ["bug\n", '"bug\n"'];
    yield 'delete character' => ["bug\x7f", '"bug\u007f"'];
    yield 'C1 control character' => ["red\u{9b}31m", '"red\u009b31m"'];
    yield 'bidirectional override' => ["bug\u{202e}gub", '"bug\u202egub"'];
    yield 'line separator' => ["bug\u{2028}REMOVE", '"bug\u2028REMOVE"'];
    yield 'letter outside ASCII' => ['größe', '"gr\u00f6\u00dfe"'];
    yield 'delete character in a map' => [['name' => "a\x7f"], '{"name":"a\u007f"}'];
    yield 'map' => [['type' => 'User', 'id' => 42], '{"type":"User","id":42}'];
  }

  /**
   * @param list<string> $lines
   */
  #[DataProvider('dataProviderPlanHoldsChanges')]
  public function testPlanHoldsChanges(array $lines, bool $expected): void {
    $this->assertSame($expected, Plan::holdsChanges($lines));
  }

  public static function dataProviderPlanHoldsChanges(): \Iterator {
    yield 'empty' => [[], FALSE];
    yield 'kept items' => [['LABEL bug KEEP', 'LABEL "DO NOT TOUCH" KEEP', 'RULESET default-branch KEEP required_status_check codecov/patch', 'SECRET DEPLOY_SSH_KEY KEEP repository'], FALSE];
    yield 'unmanaged' => [['UNMANAGED ruleset 2.x target=branch source=Repository'], FALSE];
    yield 'skipped' => [['SKIPPED secret_scanning (needs a public repository)'], FALSE];
    yield 'set' => [['LABEL bug KEEP', 'SETTING allow_merge_commit SET true -> false'], TRUE];
    yield 'unreadable' => [['UNREADABLE immutable_releases (token lacks Administration: read)'], TRUE];
    yield 'move' => [['SECRET DEPLOY_SSH_KEY MOVE repository -> release,canary'], TRUE];
    yield 'name that holds KEEP' => [['LABEL "KEEP it" ADD color=000000 description=""'], TRUE];
    yield 'name KEEP' => [['LABEL KEEP ADD color=000000 description=""'], TRUE];
    yield 'quoted name with KEEP inside' => [['LABEL "a KEEP b" ADD color=000000 description=""'], TRUE];
  }

  public function testReadOnly(): void {
    $client = (new Client($this->fakeRequest(['GET repos/acme/widgets' => [200, ['name' => 'widgets']]])))->readOnly();

    $this->assertSame(['status' => 200, 'body' => ['name' => 'widgets'], 'message' => ''], $client->request('GET', 'repos/acme/widgets'));

    foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
      $this->assertSame(['status' => Client::DRY_RUN, 'body' => NULL, 'message' => ''], $client->request($method, 'repos/acme/widgets', ['name' => 'other']));
    }

    $this->assertSame(['GET repos/acme/widgets'], array_column($this->requests, 0), 'Only the read reaches the request function.');
  }

  /**
   * @param list<list<string>> $expected
   */
  #[DataProvider('dataProviderRulesetChanges')]
  public function testRulesetChanges(array $current, array $body, array $expected): void {
    $this->assertSame($expected, Rulesets::changes($current, $body));
  }

  public static function dataProviderRulesetChanges(): \Iterator {
    $check = static fn(string $context, ?int $integration = Rulesets::ACTIONS_APP_ID): array => array_filter(['context' => $context, 'integration_id' => $integration], static fn(mixed $value): bool => $value !== NULL);
    $scanning = Rulesets::branch(['Lint', 'Test'], TRUE, ['CodeQL'])['body'];
    $with_checks = static function (array $body, array $checks): array {
      foreach ($body['rules'] as $index => $rule) {
        if ($rule['type'] === 'required_status_checks') {
          $body['rules'][$index]['parameters']['required_status_checks'] = $checks;
        }
      }

      return $body;
    };
    $base = Rulesets::branch(['Lint', 'Test'])['body'];

    yield 'same' => [$base, $base, []];
    yield 'checks in another order' => [$with_checks($base, [$check('Test'), $check('Lint')]), $base, []];
    yield 'enforcement' => [['enforcement' => 'evaluate'] + $base, $base, [['SET', 'enforcement', 'evaluate', '->', 'active']]];
    yield 'enforcement of a new ruleset' => [[], ['enforcement' => 'active', 'rules' => []], []];
    yield 'refs' => [
      array_replace($base, ['conditions' => ['ref_name' => ['include' => ['~DEFAULT_BRANCH', 'refs/heads/1.x'], 'exclude' => []]]]),
      $base,
      [
        ['ADD', 'ref_name.include', 'refs/heads/[0-9].x'],
        ['ADD', 'ref_name.include', 'refs/heads/[0-9][0-9].x'],
        ['ADD', 'ref_name.include', 'refs/heads/[0-9][0-9][0-9].x'],
        ['REMOVE', 'ref_name.include', 'refs/heads/1.x'],
      ],
    ];
    yield 'strict policy and checks' => [
      (static function () use ($base, $check, $with_checks): array {
        $body = $with_checks($base, [$check('Lint'), $check('Old'), $check('codecov/patch', 254)]);
        $body['rules'][3]['parameters']['strict_required_status_checks_policy'] = FALSE;

        return $body;
      })(),
      $with_checks($base, [$check('Lint'), $check('Test'), $check('codecov/patch', 254)]),
      [
        ['SET', 'required_status_checks.strict_required_status_checks_policy', 'false', '->', 'true'],
        ['ADD', 'required_status_check', 'Test'],
        ['REMOVE', 'required_status_check', 'Old'],
      ],
    ];
    yield 'check bound to another integration' => [
      $with_checks($base, [$check('Lint', NULL), $check('Test')]),
      $base,
      [['SET', 'required_status_check', 'Lint', 'integration_id', 'null', '->', (string) Rulesets::ACTIONS_APP_ID]],
    ];
    yield 'pull request rule added' => [
      ['rules' => array_values(array_filter($base['rules'], static fn(array $rule): bool => $rule['type'] !== 'pull_request'))] + $base,
      $base,
      [['ADD', 'rule', 'pull_request', 'required_approving_review_count=0', 'dismiss_stale_reviews_on_push=true', 'require_code_owner_review=true', 'require_last_push_approval=false', 'required_review_thread_resolution=false']],
    ];
    yield 'rule removed' => [$scanning, $base, [['REMOVE', 'required_status_check', 'CodeQL'], ['REMOVE', 'rule', 'code_scanning']]];
    yield 'code scanning rule added' => [
      $base,
      $scanning,
      [['ADD', 'required_status_check', 'CodeQL'], ['ADD', 'rule', 'code_scanning'], ['ADD', 'code_scanning_tool', 'CodeQL']],
    ];
    yield 'code scanning threshold' => [
      (static function () use ($scanning): array {
        $body = $scanning;
        $body['rules'][4]['parameters']['code_scanning_tools'][0]['alerts_threshold'] = 'none';

        return $body;
      })(),
      $scanning,
      [['SET', 'code_scanning_tool', 'CodeQL', 'alerts_threshold', 'none', '->', 'errors']],
    ];
    yield 'bypass actors' => [
      ['bypass_actors' => [['actor_id' => 5, 'actor_type' => 'RepositoryRole', 'bypass_mode' => 'pull_request'], ['actor_id' => 9, 'actor_type' => 'Team', 'bypass_mode' => 'always']]] + $base,
      $base,
      [['SET', 'bypass_actor', 'RepositoryRole:5', 'bypass_mode', 'pull_request', '->', 'always'], ['REMOVE', 'bypass_actor', 'Team:9']],
    ];
    yield 'new ruleset' => [
      [],
      Rulesets::tag()['body'],
      [
        ['ADD', 'ref_name.include', '~ALL'],
        ['ADD', 'rule', 'creation'],
        ['ADD', 'rule', 'update'],
        ['ADD', 'rule', 'deletion'],
        ['ADD', 'bypass_actor', 'RepositoryRole:2'],
        ['ADD', 'bypass_actor', 'RepositoryRole:5'],
      ],
    ];
  }

  /**
   * @param array<string, array{int, mixed}> $responses
   * @param list<string> $selected
   * @param list<string> $expected
   * @param array<string, string> $files
   */
  #[DataProvider('dataProviderPlan')]
  public function testPlan(array $responses, array $selected, bool $prune, array $expected, array $files = []): void {
    chdir(self::$sut);

    foreach ($files as $file => $content) {
      File::dump(self::$sut . '/' . $file, $content);
    }

    $request = $this->fakeRequest($responses + self::plannedResponses());

    $lines = (new GithubSetup(new Client($request)))->plan(['repository' => 'acme/widgets', 'create' => FALSE, 'visibility' => NULL, 'settings' => $selected, 'labels_prune' => $prune]);

    $this->assertSame($expected, $lines);
    $this->assertSame([], array_filter(array_column($this->requests, 0), static fn(string $key): bool => !str_starts_with($key, 'GET ')), 'A dry run sends no write.');
  }

  public static function dataProviderPlan(): \Iterator {
    $path = 'repos/acme/widgets';
    $custom = '{"protected_branches":false,"custom_branch_policies":true}';
    $names = static fn(array $names): array => array_map(static fn(string $name): array => ['name' => $name], $names);
    $labels = [];

    foreach (RepositorySettings::labels() as $name => [$color, $description]) {
      $labels[$name] = ['name' => $name, 'color' => $color, 'description' => $description];
    }

    yield 'repository matches' => [[], array_keys(GithubPrompts::options()), FALSE, []];

    yield 'general settings' => [
      ['GET ' . $path => [200, ['allow_merge_commit' => TRUE, 'squash_merge_commit_title' => 'COMMIT_OR_PR_TITLE'] + self::configuredState()]],
      ['general'],
      FALSE,
      ['SETTING allow_merge_commit SET true -> false', 'SETTING squash_merge_commit_title SET COMMIT_OR_PR_TITLE -> PR_TITLE'],
    ];

    $changed = $labels;
    unset($changed['URGENT']);
    $changed['Needs review']['color'] = 'FFFFFF';
    $changed['bug'] = ['name' => 'bug', 'color' => 'd73a4a', 'description' => "Something isn't working"];

    yield 'labels' => [
      ['GET ' . $path . '/labels?per_page=100&page=1' => [200, array_values($changed)]],
      ['labels'],
      FALSE,
      ['LABEL "Needs review" SET color FFFFFF -> 5319E7', 'LABEL URGENT ADD color=D93F0B description="Pull request needs to be urgently reviewed"', 'LABEL bug KEEP'],
    ];
    yield 'labels pruned' => [
      ['GET ' . $path . '/labels?per_page=100&page=1' => [200, [...array_values($labels), ['name' => 'bug', 'color' => 'd73a4a', 'description' => '']]]],
      ['labels'],
      TRUE,
      ['LABEL bug REMOVE'],
    ];

    yield 'security settings' => [
      [
        'GET ' . $path => [200, ['security_and_analysis' => ['secret_scanning' => ['status' => 'disabled']]] + self::configuredState()],
        'GET ' . $path . '/vulnerability-alerts' => [404, ['message' => 'Vulnerability alerts are disabled.']],
        'GET ' . $path . '/private-vulnerability-reporting' => [200, ['enabled' => FALSE]],
        'GET ' . $path . '/actions/permissions/workflow' => [200, ['default_workflow_permissions' => 'write']],
      ],
      ['security'],
      FALSE,
      [
        'SETTING secret_scanning SET disabled -> enabled',
        'SETTING secret_scanning_push_protection SET null -> enabled',
        'SETTING vulnerability_alerts SET false -> true',
        'SETTING private_vulnerability_reporting SET false -> true',
        'SETTING default_workflow_permissions SET write -> read',
      ],
    ];
    yield 'security settings of a private repository' => [
      ['GET ' . $path => [200, ['private' => TRUE] + self::configuredState()]],
      ['security'],
      FALSE,
      ['SKIPPED secret_scanning (needs a public repository)', 'SKIPPED private_vulnerability_reporting (needs a public repository)'],
    ];

    yield 'immutable releases' => [
      ['GET ' . $path . '/immutable-releases' => [200, ['enabled' => FALSE, 'enforced_by_owner' => FALSE]]],
      ['immutable_releases'],
      FALSE,
      ['SETTING immutable_releases SET false -> true'],
    ];
    yield 'unreadable setting' => [
      ['GET ' . $path . '/immutable-releases' => [403, ['message' => 'Resource not accessible by personal access token']]],
      ['immutable_releases', 'general'],
      FALSE,
      ['UNREADABLE immutable_releases (token lacks Administration: read)'],
    ];

    $gated = [Codecov::WORKFLOW => "      - name: Upload coverage report to Codecov\n        if: \${{ vars.CODECOV_ENABLED == '1' }}\n"];

    yield 'codecov token without the variable' => [
      ['GET ' . $path . '/actions/secrets?per_page=100&page=1' => [200, ['total_count' => 1, 'secrets' => $names(['CODECOV_TOKEN'])]]],
      ['branch_ruleset'],
      FALSE,
      ['VARIABLE CODECOV_ENABLED ADD repository'],
      $gated,
    ];
    yield 'codecov organization token without the variable' => [
      [
        'GET ' . $path . '/actions/organization-secrets?per_page=100&page=1' => [200, ['total_count' => 1, 'secrets' => $names(['CODECOV_TOKEN'])]],
        'GET ' . $path . '/actions/organization-variables?per_page=30&page=1' => [200, ['total_count' => 0, 'variables' => []]],
      ],
      ['branch_ruleset'],
      FALSE,
      ['VARIABLE CODECOV_ENABLED ADD repository'],
      $gated,
    ];
    yield 'codecov variable set to another value' => [
      ['GET ' . $path . '/actions/variables/CODECOV_ENABLED' => [200, ['name' => 'CODECOV_ENABLED', 'value' => 'no']]],
      ['branch_ruleset'],
      FALSE,
      ['VARIABLE CODECOV_ENABLED KEEP no'],
      $gated,
    ];
    yield 'codecov variable unreadable' => [
      ['GET ' . $path . '/actions/variables/CODECOV_ENABLED' => [403, ['message' => 'Resource not accessible by personal access token']]],
      ['branch_ruleset'],
      FALSE,
      ['UNREADABLE codecov_upload (token lacks Variables: read)'],
      $gated,
    ];
    yield 'rate limited' => [
      ['GET ' . $path . '/actions/permissions/workflow' => [403, ['message' => 'API rate limit exceeded']]],
      ['security'],
      FALSE,
      ['UNREADABLE workflow_token (rate limited (HTTP 403 API rate limit exceeded), so run the setup again later)'],
    ];

    $branch_policies = [
      'ENVIRONMENT release ADD deployment_branch_policy [0-9].x',
      'ENVIRONMENT release ADD deployment_branch_policy [0-9][0-9].x',
      'ENVIRONMENT release ADD deployment_branch_policy [0-9][0-9][0-9].x',
    ];

    yield 'missing environments' => [
      [
        'GET ' . $path . '/environments/release' => [404, ['message' => 'Not Found']],
        'GET ' . $path . '/environments/canary' => [404, ['message' => 'Not Found']],
        'GET ' . $path . '/environments?per_page=100&page=1' => [200, ['total_count' => 0, 'environments' => []]],
        'GET ' . $path . '/actions/secrets?per_page=100&page=1' => [200, ['secrets' => $names(['DEPLOY_SSH_KEY', 'DEPLOY_PROCEED'])]],
      ],
      ['release_environment'],
      FALSE,
      [
        'ENVIRONMENT release ADD',
        'ENVIRONMENT release SET deployment_branch_policy null -> ' . $custom,
        'ENVIRONMENT release SET prevent_self_review null -> false',
        'ENVIRONMENT release SET reviewers null -> [{"type":"User","id":42}]',
        'ENVIRONMENT release SET can_admins_bypass null -> false',
        ...$branch_policies,
        'ENVIRONMENT canary ADD',
        'ENVIRONMENT canary SET deployment_branch_policy null -> ' . $custom,
        ...str_replace('release', 'canary', $branch_policies),
        'SECRET DEPLOY_PROCEED MOVE secret -> variable',
        'SECRET DEPLOY_SSH_KEY MOVE repository -> release,canary',
        'SECRET DEPLOY_REMOTE ADD release,canary',
        'SECRET DEPLOY_USER_NAME ADD release,canary',
        'SECRET DEPLOY_USER_EMAIL ADD release,canary',
      ],
    ];
    yield 'environments with other branches and secrets' => [
      [
        'GET ' . $path . '/environments/canary' => [200, ['deployment_branch_policy' => ['protected_branches' => TRUE, 'custom_branch_policies' => FALSE], 'protection_rules' => [], 'can_admins_bypass' => TRUE]],
        'GET ' . $path . '/environments/release/deployment-branch-policies?per_page=100&page=1' => [200, ['branch_policies' => [['id' => 7, 'name' => '2.x', 'type' => 'branch'], ['id' => 8, 'name' => 'v*', 'type' => 'tag'], ['name' => '[0-9].x', 'type' => 'branch'], ['name' => '[0-9][0-9].x', 'type' => 'branch'], ['name' => '[0-9][0-9][0-9].x', 'type' => 'branch']]]],
        'GET ' . $path . '/environments?per_page=100&page=1' => [200, ['environments' => $names(['release', 'canary', 'production', 'github-pages'])]],
        'GET ' . $path . '/actions/secrets?per_page=100&page=1' => [200, ['secrets' => $names(['DEPLOY_SSH_KEY', 'CODECOV_TOKEN'])]],
        'GET ' . $path . '/environments/release/secrets?per_page=100&page=1' => [200, ['secrets' => $names(['DEPLOY_REMOTE', 'DEPLOY_USER_NAME', 'DEPLOY_USER_EMAIL'])]],
        'GET ' . $path . '/environments/canary/secrets?per_page=100&page=1' => [200, ['secrets' => $names(['DEPLOY_REMOTE', 'DEPLOY_USER_NAME'])]],
        'GET ' . $path . '/environments/production/secrets?per_page=100&page=1' => [200, ['secrets' => $names(['DEPLOY_SSH_KEY', 'DEPLOY_REMOTE'])]],
        'GET ' . $path . '/environments/github-pages/secrets?per_page=100&page=1' => [200, ['secrets' => []]],
        'GET ' . $path . '/actions/organization-secrets?per_page=100&page=1' => [200, ['secrets' => $names(['DEPLOY_USER_NAME', 'NPM_TOKEN'])]],
      ],
      ['release_environment'],
      FALSE,
      [
        'ENVIRONMENT release REMOVE deployment_branch_policy 2.x',
        'ENVIRONMENT release REMOVE deployment_tag_policy v*',
        'ENVIRONMENT canary SET deployment_branch_policy {"protected_branches":true,"custom_branch_policies":false} -> ' . $custom,
        'SECRET DEPLOY_SSH_KEY MOVE repository -> release,canary',
        'SECRET DEPLOY_USER_EMAIL ADD canary',
        'UNMANAGED environment production secrets=DEPLOY_SSH_KEY,DEPLOY_REMOTE',
        'UNMANAGED secret DEPLOY_USER_NAME source=organization',
      ],
    ];
    yield 'secrets of a personal account' => [
      ['GET ' . $path . '/actions/organization-secrets?per_page=100&page=1' => [422, ['message' => 'Validation Failed']]],
      ['release_environment'],
      FALSE,
      [],
    ];
    yield 'unreadable secrets' => [
      [
        'GET ' . $path . '/actions/secrets?per_page=100&page=1' => [404, ['message' => 'Not Found']],
        'GET ' . $path . '/actions/organization-secrets?per_page=100&page=1' => [403, ['message' => 'Resource not accessible by personal access token']],
      ],
      ['release_environment'],
      FALSE,
      ['UNREADABLE deploy_secrets (HTTP 404 Not Found)', 'UNREADABLE organization_secrets (token lacks Secrets: read)'],
    ];

    $workflow = ['.github/workflows/test.yml' => "on:\n  pull_request:\njobs:\n  lint:\n    name: Lint\n"];
    $default_branch = Rulesets::branch(['Lint'])['body'];
    $default_branch['rules'] = [
      ['type' => 'deletion'],
      ['type' => 'non_fast_forward'],
      ['type' => 'required_status_checks', 'parameters' => ['strict_required_status_checks_policy' => FALSE, 'do_not_enforce_on_create' => FALSE, 'required_status_checks' => [['context' => 'codecov/patch', 'integration_id' => 254]]]],
    ];

    yield 'default branch ruleset of an earlier release' => [
      [
        'GET ' . $path . '/rulesets/2' => [200, $default_branch],
        'GET ' . $path . '/rulesets?includes_parents=true&per_page=100&page=1' => [200, [
          ['id' => 1, 'name' => 'tags', 'target' => 'tag', 'source_type' => 'Repository'],
          ['id' => 2, 'name' => 'default-branch', 'target' => 'branch', 'source_type' => 'Repository'],
          ['id' => 3, 'name' => '2.x', 'target' => 'branch', 'source_type' => 'Repository'],
          ['id' => 4, 'name' => 'tags', 'target' => 'tag', 'source_type' => 'Organization'],
        ]],
        'GET ' . $path . '/branches?protected=true&per_page=100&page=1' => [200, $names(['1.x', '2.x', 'feature/x'])],
        'GET ' . $path . '/branches/1.x/protection' => [404, ['message' => 'Not Found']],
        'GET ' . $path . '/branches/2.x/protection' => [200, ['url' => 'https://api.github.com/repos/acme/widgets/branches/2.x/protection']],
      ],
      ['tag_ruleset', 'branch_ruleset'],
      FALSE,
      [
        'RULESET default-branch KEEP required_status_check codecov/patch',
        'RULESET default-branch ADD rule pull_request required_approving_review_count=0 dismiss_stale_reviews_on_push=true require_code_owner_review=true require_last_push_approval=false required_review_thread_resolution=false',
        'RULESET default-branch SET required_status_checks.strict_required_status_checks_policy false -> true',
        'RULESET default-branch ADD required_status_check Lint',
        'UNMANAGED ruleset 2.x target=branch source=Repository',
        'UNMANAGED ruleset tags target=tag source=Organization',
        'UNREADABLE branch_protection 1.x (HTTP 404 Not Found)',
        'UNMANAGED branch_protection 2.x',
      ],
      $workflow,
    ];

    $approvals = Rulesets::branch([])['body'];
    $approvals['rules'][2]['parameters']['required_approving_review_count'] = 1;
    $approvals['rules'][] = ['type' => 'required_linear_history'];
    $approvals['bypass_actors'][] = ['actor_id' => 9, 'actor_type' => 'Team', 'bypass_mode' => 'always'];

    yield 'kept parts of the default branch ruleset' => [
      [
        'GET ' . $path => [200, ['permissions' => ['admin' => TRUE]] + self::configuredState()],
        'GET ' . $path . '/rulesets/2' => [200, $approvals],
        'GET ' . $path . '/branches?protected=true&per_page=100&page=1' => [200, $names(['1.x'])],
        'GET ' . $path . '/branches/1.x/protection' => [404, ['message' => 'Branch not protected']],
      ],
      ['branch_ruleset'],
      FALSE,
      [
        'RULESET default-branch KEEP pull_request.required_approving_review_count 1',
        'RULESET default-branch KEEP rule required_linear_history',
        'RULESET default-branch KEEP bypass_actor Team:9',
      ],
    ];

    $reordered = Rulesets::branch([])['body'];
    $reordered['rules'] = array_reverse($reordered['rules']);

    yield 'default branch ruleset with rules in another order' => [['GET ' . $path . '/rulesets/2' => [200, $reordered]], ['branch_ruleset'], FALSE, []];

    $reordered_checks = Rulesets::branch(['Lint'])['body'];
    $codecov_check = ['context' => 'codecov/patch', 'integration_id' => 254];
    $reordered_checks['rules'][3]['parameters']['required_status_checks'] = [$codecov_check, ...$reordered_checks['rules'][3]['parameters']['required_status_checks']];

    yield 'default branch ruleset with checks in another order' => [
      ['GET ' . $path . '/rulesets/2' => [200, $reordered_checks]],
      ['branch_ruleset'],
      FALSE,
      ['RULESET default-branch KEEP required_status_check codecov/patch', 'RULESET default-branch SET order'],
      $workflow,
    ];

    $other_checks = Rulesets::branch(['Lint', 'Assign author', 'Old'])['body'];

    yield 'default branch ruleset with a check of another workflow' => [
      ['GET ' . $path . '/rulesets/2' => [200, $other_checks]],
      ['branch_ruleset'],
      FALSE,
      ['RULESET default-branch KEEP required_status_check "Assign author"', 'RULESET default-branch REMOVE required_status_check Old'],
      $workflow + ['.github/workflows/assign-author.yml' => "on:\n  pull_request:\njobs:\n  assign:\n    name: Assign author\n"],
    ];
    yield 'missing tag ruleset' => [
      [
        'GET ' . $path . '/rulesets?includes_parents=false&per_page=100&page=1' => [200, []],
        'GET ' . $path . '/rulesets?includes_parents=true&per_page=100&page=1' => [200, []],
      ],
      ['tag_ruleset'],
      FALSE,
      [
        'RULESET tags ADD target=tag enforcement=active',
        'RULESET tags ADD ref_name.include ~ALL',
        'RULESET tags ADD rule creation',
        'RULESET tags ADD rule update',
        'RULESET tags ADD rule deletion',
        'RULESET tags ADD bypass_actor RepositoryRole:2',
        'RULESET tags ADD bypass_actor RepositoryRole:5',
      ],
    ];
    yield 'missing version branch ruleset' => [
      [
        'GET ' . $path . '/rulesets?includes_parents=false&per_page=100&page=1' => [200, []],
        'GET ' . $path . '/rulesets?includes_parents=true&per_page=100&page=1' => [200, []],
      ],
      ['version_branch_ruleset'],
      FALSE,
      [
        'RULESET version-branches ADD target=branch enforcement=active',
        'RULESET version-branches ADD ref_name.include refs/heads/*.[xX]',
        'RULESET version-branches ADD ref_name.include refs/heads/**/*.[xX]',
        'RULESET version-branches ADD rule creation',
        'RULESET version-branches ADD bypass_actor RepositoryRole:2',
        'RULESET version-branches ADD bypass_actor RepositoryRole:5',
      ],
    ];
    yield 'unreadable rulesets' => [
      [
        'GET ' . $path . '/rulesets?includes_parents=false&per_page=100&page=1' => [403, ['message' => 'Resource not accessible by personal access token']],
        'GET ' . $path . '/rulesets?includes_parents=true&per_page=100&page=1' => [403, ['message' => 'Resource not accessible by personal access token']],
      ],
      ['tag_ruleset'],
      FALSE,
      ['UNREADABLE tag_ruleset (token lacks Administration: read)', 'UNREADABLE rulesets (token lacks Administration: read)'],
    ];
  }

  #[DataProvider('dataProviderPlanUnavailable')]
  public function testPlanUnavailable(array $responses, string $expected): void {
    chdir(self::$sut);

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage($expected);

    (new GithubSetup(new Client($this->fakeRequest($responses + self::plannedResponses()))))->plan(['repository' => 'acme/widgets', 'create' => TRUE, 'visibility' => 'public', 'settings' => ['general'], 'labels_prune' => FALSE]);
  }

  public static function dataProviderPlanUnavailable(): \Iterator {
    yield 'missing' => [['GET repos/acme/widgets' => [404, ['message' => 'Not Found']]], "GitHub repository acme/widgets does not exist, holds no commits, or the token can't access it, so it has no settings to compare."];
    yield 'empty' => [['GET repos/acme/widgets/branches?per_page=1' => [200, []]], 'so it has no settings to compare.'];
    yield 'unreadable' => [['GET repos/acme/widgets' => [401, ['message' => 'Bad credentials']]], 'HTTP 401 Bad credentials'];
  }

  public function testPlanChecksOrigin(): void {
    chdir(self::$sut);
    self::gitInit(self::$sut);
    self::gitRun(self::$sut, ['remote', 'add', 'origin', 'git@github.com:acme/other.git']);

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage("does not match the 'origin' remote git@github.com:acme/other.git.");

    (new GithubSetup(new Client($this->fakeRequest(self::plannedResponses()))))->plan(['repository' => 'acme/widgets', 'create' => FALSE, 'visibility' => NULL, 'settings' => [], 'labels_prune' => FALSE]);
  }

  /**
   * Responses of a repository that has every setting applied, with the reads
   * that only a dry run sends.
   *
   * @return array<string, array{int, mixed}>
   *   The responses.
   */
  protected static function plannedResponses(): array {
    $path = 'repos/acme/widgets';

    return [
      'GET ' . $path . '/rulesets?includes_parents=true&per_page=100&page=1' => [200, [['id' => 1, 'name' => 'tags', 'target' => 'tag', 'source_type' => 'Repository'], ['id' => 2, 'name' => 'default-branch', 'target' => 'branch', 'source_type' => 'Repository'], ['id' => 3, 'name' => 'version-branches', 'target' => 'branch', 'source_type' => 'Repository']]],
      'GET ' . $path . '/branches?protected=true&per_page=100&page=1' => [200, []],
      'GET ' . $path . '/actions/organization-secrets?per_page=100&page=1' => [200, ['total_count' => 0, 'secrets' => []]],
    ] + self::configuredResponses();
  }

}
